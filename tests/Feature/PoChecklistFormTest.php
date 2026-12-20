<?php

use App\Enums\PoDocumentType;
use App\Models\PoChecklistItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PoChecklistService;
use App\Support\PaymentReadinessRule;
use App\Support\PoChecklistForm;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 4.8c: the Procurement checklist (left half of the office form), the form choice, the Remarks box and the
| pre-fill of a payment review through maps_to. Helper names start with "pclist_".
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function pclist_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function pclist_procurement(): User
{
    return pclist_user('Procurement');
}

function pclist_reviewer(): User
{
    return pclist_user('MMS Staff', 'po-reviewer');
}

function pclist_po(?string $mode, ?string $poDate = '2026-08-01', string $status = 'draft'): PurchaseOrder
{
    return PurchaseOrder::factory()->create(['mode_of_procurement' => $mode, 'po_date' => $poDate, 'status' => $status]);
}

function pclist_mark(User $user, PurchaseOrder $po, string $key, string $state = 'ok', ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/checklist", ['items' => [['key' => $key, 'state' => $state]], 'reason' => $reason]);
}

function pclist_choose(User $user, PurchaseOrder $po, ?string $form, ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/checklist/choice", ['form' => $form, 'reason' => $reason]);
}

function pclist_remarks(User $user, PurchaseOrder $po, ?string $text, ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/checklist/remarks", ['remarks' => $text, 'reason' => $reason]);
}

it('picks the form from the mode of procurement and the PO date', function () {
    expect(PoChecklistForm::resolve(pclist_po('Competitive/Public Bidding'))['key'])->toBe('competitive_r3')
        ->and(PoChecklistForm::resolve(pclist_po('Nego. Proc. - Small Value Procurement', '2026-08-01'))['key'])->toBe('small_value_r3')
        ->and(PoChecklistForm::resolve(pclist_po('Nego. Proc. - Small Value Procurement', '2026-07-21'))['key'])->toBe('small_value_r3')
        ->and(PoChecklistForm::resolve(pclist_po('Nego. Proc. - Small Value Procurement', '2026-07-20'))['key'])->toBe('small_value_r2')
        ->and(PoChecklistForm::resolve(pclist_po('Nego. Proc. - Small Value Procurement', '2022-01-01'))['key'])->toBe('small_value_r2')
        // Emergency Cases use the Small Value form (assumed).
        ->and(PoChecklistForm::resolve(pclist_po('Nego. Proc. - Emergency Cases', '2026-08-01'))['key'])->toBe('small_value_r3')
        // Competitive has only Rev 3, used for every date.
        ->and(PoChecklistForm::resolve(pclist_po('Competitive/Public Bidding', '2024-01-01'))['key'])->toBe('competitive_r3')
        // The mode text is compared without case.
        ->and(PoChecklistForm::resolve(pclist_po('nego. proc. - small value procurement', '2026-08-01'))['key'])->toBe('small_value_r3');
});

it('falls back to Competitive without a mode or with an unknown one, and says so', function () {
    $none = PoChecklistForm::resolve(pclist_po(null));
    $unknown = PoChecklistForm::resolve(pclist_po('Direct Contracting'));

    expect($none['key'])->toBe('competitive_r3')->and($none['fallback'])->toBeTrue()
        ->and($unknown['key'])->toBe('competitive_r3')->and($unknown['fallback'])->toBeTrue()
        ->and(PoChecklistForm::resolve(pclist_po('Competitive/Public Bidding'))['fallback'])->toBeFalse();
});

it('uses the newest revision when the PO has no date', function () {
    $po = (new PurchaseOrder)->forceFill(['mode_of_procurement' => 'Nego. Proc. - Small Value Procurement', 'po_date' => null]);

    expect(PoChecklistForm::resolve($po)['key'])->toBe('small_value_r3');
});

it('builds the title with the form name, revision and effectivity date', function () {
    $form = PoChecklistForm::resolve(pclist_po('Nego. Proc. - Small Value Procurement', '2026-03-01'));

    expect($form['title'])->toBe('Checklist for Alternative Procurement: Small Value, Rev 2, effective June 22, 2023')
        ->and($form['form_no'])->toBe('ZCMC-F-ACCTG-06-C')
        ->and($form['items'])->toHaveCount(20);
});

it('has valid lists: unique keys, the three sizes, and every maps_to is a line of the payment checklist', function () {
    $payment = [];

    foreach ((array) config('mms.dv.supplier_checklist.forms') as $form) {
        foreach ($form['items'] as $item) {
            $payment[$item['key']] = true;
        }
    }

    $sizes = [];

    foreach ((array) config('mms.procurement_checklists.forms') as $key => $form) {
        $keys = array_column($form['items'], 'key');
        $sizes[$key] = count($keys);

        expect($keys)->toBe(array_values(array_unique($keys)));

        foreach ($form['items'] as $item) {
            expect(preg_match('/^[a-z0-9_]{1,60}$/', $item['key']))->toBe(1);

            if ($item['maps_to'] !== null) {
                expect($payment)->toHaveKey($item['maps_to']);
            }
        }
    }

    expect($sizes)->toBe(['competitive_r3' => 20, 'small_value_r3' => 25, 'small_value_r2' => 20]);
});

it('keeps the payment checklist on its own list', function () {
    $payment = array_column(PaymentReadinessRule::checklistSnapshot(pclist_po('Competitive/Public Bidding'))['items'], 'key');

    expect($payment)->toContain('po_conformed')->and($payment)->not->toContain('purchase_order');
});

it('shows the Procurement list on the PO page', function () {
    $po = pclist_po('Nego. Proc. - Small Value Procurement', '2026-08-01');

    $this->actingAs(pclist_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.checklist.form.key', 'small_value_r3')
        ->where('purchaseOrder.checklist.form.fallback', false)
        ->where('purchaseOrder.checklist.form.chosen', false)
        ->where('purchaseOrder.checklist.items.0.key', 'purchase_order')
        ->has('purchaseOrder.checklist.items', 25)
        ->has('purchaseOrder.checklist.form.options', 3)
        ->where('purchaseOrder.checklist.required_total', fn ($n) => $n > 0));
});

it('lets Procurement pick another form, keeps it, and goes back to automatic', function () {
    $po = pclist_po('Nego. Proc. - Small Value Procurement', '2026-08-01');
    $user = pclist_procurement();

    pclist_choose($user, $po, 'small_value_r2')->assertSessionHasNoErrors();
    expect($po->fresh()->procurement_form)->toBe('small_value_r2')
        ->and(PoChecklistForm::resolve($po->fresh())['key'])->toBe('small_value_r2')
        ->and(PoChecklistForm::resolve($po->fresh())['chosen'])->toBeTrue()
        ->and(Activity::query()->where('event', 'po_checklist_form_changed')->count())->toBe(1);

    pclist_choose($user, $po, 'auto')->assertSessionHasNoErrors();
    expect($po->fresh()->procurement_form)->toBeNull()
        ->and(PoChecklistForm::resolve($po->fresh())['key'])->toBe('small_value_r3');

    // Choosing what is already in force changes nothing and writes no entry.
    pclist_choose($user, $po, 'auto')->assertSessionHasNoErrors();
    expect(Activity::query()->where('event', 'po_checklist_form_changed')->count())->toBe(2);
});

it('refuses an unknown form, people without the permission and a closed PO', function () {
    $po = pclist_po(null);

    pclist_choose(pclist_procurement(), $po, 'made_up')->assertSessionHasErrors('form');
    pclist_choose(pclist_user('Finance'), $po, 'small_value_r2')->assertForbidden();

    $po->forceFill(['closed_at' => now()])->save();
    pclist_choose(pclist_procurement(), $po, 'small_value_r2')->assertForbidden();
    expect($po->fresh()->procurement_form)->toBeNull();
});

it('needs a reason to change the form after the PO is verified', function () {
    $po = pclist_po('Nego. Proc. - Small Value Procurement', '2026-08-01', 'verified');
    $user = pclist_procurement();

    pclist_choose($user, $po, 'small_value_r2')->assertSessionHasErrors('reason');
    pclist_choose($user, $po, 'small_value_r2', 'The supplier used the older form')->assertSessionHasNoErrors();

    expect($po->fresh()->procurement_form)->toBe('small_value_r2')
        ->and(Activity::query()->where('event', 'po_checklist_form_changed')->first()->properties['reason'])->toBe('The supplier used the older form');
});

it('keeps the marks of papers in both forms and hides, not deletes, the others', function () {
    $po = pclist_po('Nego. Proc. - Small Value Procurement', '2026-08-01');
    $user = pclist_procurement();

    pclist_mark($user, $po, 'purchase_order', 'ok')->assertSessionHasNoErrors();
    // Only in Small Value Rev 3.
    pclist_mark($user, $po, 'pcab_license', 'na')->assertSessionHasNoErrors();

    pclist_choose($user, $po, 'small_value_r2')->assertSessionHasNoErrors();

    $this->actingAs($user)->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->has('purchaseOrder.checklist.items', 20)
        ->where('purchaseOrder.checklist.items.0.state', 'ok')
        ->where('purchaseOrder.checklist.hidden_marks', 1));

    // Nothing was deleted.
    expect(PoChecklistItem::query()->where('purchase_order_id', $po->id)->count())->toBe(2);

    pclist_choose($user, $po, 'auto')->assertSessionHasNoErrors();

    $this->actingAs($user)->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->has('purchaseOrder.checklist.items', 25)
        ->where('purchaseOrder.checklist.hidden_marks', 0));
});

it('refuses a mark on a paper the chosen form does not list', function () {
    $po = pclist_po('Nego. Proc. - Small Value Procurement', '2026-03-01');

    pclist_mark(pclist_procurement(), $po, 'pcab_license')->assertSessionHasErrors('items.0.key');
});

it('saves the Remarks box, audits it and shows it to everyone who opens the PO', function () {
    $po = pclist_po(null);

    pclist_remarks(pclist_procurement(), $po, "  Please correct the stock position.  ")->assertSessionHasNoErrors();

    expect($po->fresh()->checklist_remarks)->toBe('Please correct the stock position.')
        ->and(Activity::query()->where('event', 'po_checklist_remarks_saved')->count())->toBe(1);

    $this->actingAs(pclist_user('MMS Head'))->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.checklist.remarks', 'Please correct the stock position.')
        ->where('purchaseOrder.checklist.can_edit', false));

    // Same text again: no new entry. Empty text clears it (and is audited).
    pclist_remarks(pclist_procurement(), $po, 'Please correct the stock position.')->assertSessionHasNoErrors();
    expect(Activity::query()->where('event', 'po_checklist_remarks_saved')->count())->toBe(1);

    pclist_remarks(pclist_procurement(), $po, '')->assertSessionHasNoErrors();
    expect($po->fresh()->checklist_remarks)->toBeNull();
});

it('refuses Remarks from people without the permission, over 1000 characters, and after verification without a reason', function () {
    $po = pclist_po(null);

    pclist_remarks(pclist_user('Finance'), $po, 'x')->assertForbidden();
    pclist_remarks(pclist_procurement(), $po, str_repeat('a', 1001))->assertSessionHasErrors('remarks');

    $po->forceFill(['status' => 'verified'])->save();
    pclist_remarks(pclist_procurement(), $po, 'Late paper')->assertSessionHasErrors('reason');
    pclist_remarks(pclist_procurement(), $po, 'Late paper', 'It arrived after verification')->assertSessionHasNoErrors();
    expect($po->fresh()->checklist_remarks)->toBe('Late paper');
});

it('pre-fills the payment lines through maps_to and leaves unmapped lines empty', function () {
    $po = pclist_po('Competitive/Public Bidding', '2026-08-01');
    $user = pclist_procurement();

    // Maps to the payment line philgeps_award_posting.
    pclist_mark($user, $po, 'philgeps_posting_award', 'ok')->assertSessionHasNoErrors();
    // "Notice to Proceed (Unsigned)" maps to nothing: the payment line is the SIGNED one.
    pclist_mark($user, $po, 'ntp_unsigned', 'ok')->assertSessionHasNoErrors();
    pclist_mark($user, $po, 'purchase_order', 'missing')->assertSessionHasNoErrors();

    $marks = app(PoChecklistService::class)->finalMarks($po, PaymentReadinessRule::checklistSnapshot($po)['items']);

    expect($marks)->toHaveKeys(['philgeps_award_posting', 'po_conformed'])
        ->and($marks['philgeps_award_posting']['state'])->toBe('ok')
        ->and($marks['po_conformed']['state'])->toBe('missing')
        ->and($marks)->not->toHaveKey('ntp_signed');
});

it('names the file types for the new checklist: few types, the checklist type renamed', function () {
    expect(PoDocumentType::SupplierDocumentChecklist->label())->toBe('Procurement Checklist (scanned form)')
        ->and(PoDocumentType::PoBundle->label())->toBe('PO Bundle')
        ->and(PoDocumentType::SupplierDocumentChecklist->value)->toBe('supplier_document_checklist');
});
