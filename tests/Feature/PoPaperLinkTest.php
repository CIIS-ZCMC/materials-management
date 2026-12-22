<?php

use App\Enums\PoDocumentType;
use App\Models\PoChecklistItem;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PoChecklistService;
use App\Services\PoDocumentService;
use App\Support\PaymentReadinessRule;
use App\Support\PoChecklistForm;
use App\Support\PoDocumentChecklist;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 4.8e, batch 1: the Rev 3 / Emergency Rev 4 lists with the Guarantee Letter, and page marks that mark the checklist
| OK by themselves. Helper names start with "pidnt_".
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function pidnt_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function pidnt_procurement(): User
{
    return pidnt_user('Procurement');
}

function pidnt_reviewer(): User
{
    return pidnt_user('MMS Staff', 'po-reviewer');
}

function pidnt_po(string $status = 'draft'): PurchaseOrder
{
    return PurchaseOrder::factory()->create([
        'mode_of_procurement' => 'Nego. Proc. - Emergency Cases',
        'po_date' => '2026-10-08',
        'status' => $status,
    ]);
}

function pidnt_doc(PurchaseOrder $po, int $order = 1, string $name = 'bundle.pdf'): PoDocument
{
    $stored = "po-documents/{$po->id}/".Str::uuid().'.pdf';
    Storage::disk('local')->put($stored, "%PDF-1.4\n%%EOF\n");

    $document = PoDocument::create([
        'purchase_order_id' => $po->id,
        'type' => PoDocumentType::PoBundle,
        'original_name' => $name,
        'stored_path' => $stored,
        'original_path' => null,
        'mime' => 'application/pdf',
        'size_bytes' => 1000,
        'uploaded_by' => User::factory()->create()->id,
        'sort_order' => $order,
    ]);
    $document->forceFill(['page_count' => 12])->save();

    return $document;
}

/** @param  array<string, string>  $pages */
function pidnt_pages(User $user, PurchaseOrder $po, PoDocument $document, array $pages, ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/documents/{$document->id}/sections", ['pages' => $pages, 'reason' => $reason]);
}

function pidnt_mark(User $user, PurchaseOrder $po, string $key, string $state, ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/checklist", ['items' => [['key' => $key, 'state' => $state]], 'reason' => $reason]);
}

function pidnt_row(PurchaseOrder $po, string $key): ?PoChecklistItem
{
    return PoChecklistItem::query()->where('purchase_order_id', $po->id)->where('item_key', $key)->first();
}

function pidnt_state(PurchaseOrder $po, string $key): ?string
{
    return pidnt_row($po, $key)?->finalState();
}

function pidnt_last(string $event): Activity
{
    return Activity::query()->where('event', $event)->latest('id')->firstOrFail();
}

/* ---------------------------------------------------------------- Part 1: the lists */

it('uses the Emergency Rev 4 list for Emergency Cases', function () {
    $form = PoChecklistForm::resolve(pidnt_po());

    expect($form['key'])->toBe('emergency_r4')
        ->and($form['title'])->toBe('Checklist for Alternative Procurement: Emergency, Rev 4, effective July 21, 2026')
        ->and($form['items'])->toHaveCount(17)
        ->and(array_column($form['items'], 'key'))->toContain('certificate_of_emergency', 'stocking_justification');
});

it('has a required Guarantee Letter on every list and no Rev 2 list', function () {
    $forms = (array) config('mms.procurement_checklists.forms');

    expect(array_keys($forms))->toBe(['competitive_r3', 'small_value_r3', 'emergency_r4']);

    foreach ($forms as $form) {
        $line = collect($form['items'])->firstWhere('key', 'guarantee_letter');

        expect($line)->not->toBeNull()->and($line['required'])->toBeTrue()->and($line['maps_to'])->toBe('guarantee_letter');
    }
});

it('no longer offers Guarantee Letter as an upload type, and still shows an old file of that type', function () {
    $po = pidnt_po();

    expect(PoDocumentChecklist::isSelectable('guarantee_letter'))->toBeFalse()
        ->and(PoDocumentType::GuaranteeLetter->label())->toBe('Guarantee Letter')
        ->and(collect(PoDocumentChecklist::progress($po)['items'])->pluck('key'))->not->toContain('guarantee_letter');

    pidnt_doc($po)->forceFill(['type' => PoDocumentType::GuaranteeLetter])->save();

    $line = collect(PoDocumentChecklist::progress($po)['items'])->firstWhere('key', 'guarantee_letter');

    expect($line['count'])->toBe(1)->and($line['selectable'])->toBeFalse();
});

/* ---------------------------------------------------------------- Part 2: page marks mark OK */

it('marks a paper OK when it gets pages, in one audit entry, and fills the payment line', function () {
    $po = pidnt_po();
    $user = pidnt_procurement();

    pidnt_pages($user, $po, pidnt_doc($po), ['purchase_order' => '1-3', 'other' => '4'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Saved what is inside the file. 1 paper was marked OK on the checklist.');

    $row = pidnt_row($po, 'purchase_order');

    expect($row->state)->toBe('ok')
        ->and($row->state_source)->toBe('pages')
        ->and($row->set_by)->toBe($user->id)
        ->and(PoChecklistItem::query()->count())->toBe(1)
        ->and(Activity::query()->where('event', 'po_checklist_saved')->count())->toBe(0)
        ->and(pidnt_last('po_document_sections_saved')->properties->toJson())->toContain('Purchase Order (PO): OK (from page marks)');

    $marks = app(PoChecklistService::class)->finalMarks($po, PaymentReadinessRule::checklistSnapshot($po)['items']);

    expect($marks['po_conformed']['state'])->toBe('ok');

    $this->actingAs($user)->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.checklist.items.0.from_pages', true)
        ->where('purchaseOrder.documents.sections.would_mark', 0));
});

it('never changes a mark a person saved, when pages are added or removed', function () {
    $po = pidnt_po();
    $user = pidnt_procurement();
    $doc = pidnt_doc($po);
    pidnt_mark($user, $po, 'burs_obr', 'missing')->assertSessionHasNoErrors();

    pidnt_pages($user, $po, $doc, ['burs_obr' => '2', 'noa_signed' => '5'])->assertSessionHasNoErrors();

    expect(pidnt_state($po, 'burs_obr'))->toBe('missing');

    // The person overrides an automatic OK; removing the pages then leaves the person's mark.
    pidnt_mark($user, $po, 'noa_signed', 'missing')->assertSessionHasNoErrors();
    pidnt_pages($user, $po, $doc, ['burs_obr' => '', 'noa_signed' => ''])->assertSessionHasNoErrors();

    expect(pidnt_state($po, 'burs_obr'))->toBe('missing')
        ->and(pidnt_state($po, 'noa_signed'))->toBe('missing')
        ->and(pidnt_row($po, 'noa_signed')->state_source)->toBeNull();
});

it('takes the automatic OK back only when no file has pages of the paper any more', function () {
    $po = pidnt_po();
    $user = pidnt_procurement();
    $first = pidnt_doc($po, 1, 'first.pdf');
    $second = pidnt_doc($po, 2, 'second.pdf');
    pidnt_pages($user, $po, $first, ['purchase_order' => '1'])->assertSessionHasNoErrors();
    pidnt_pages($user, $po, $second, ['purchase_order' => '2'])->assertSessionHasNoErrors();

    pidnt_pages($user, $po, $first, ['purchase_order' => ''])->assertSessionHasNoErrors();
    expect(pidnt_state($po, 'purchase_order'))->toBe('ok');

    pidnt_pages($user, $po, $second, ['purchase_order' => ''])
        ->assertSessionHas('success', 'Saved what is inside the file. 1 OK was taken back from the checklist.');

    expect(pidnt_state($po, 'purchase_order'))->toBeNull()
        ->and(pidnt_row($po, 'purchase_order')->state_source)->toBeNull();
});

it('writes the Reviewer\'s side for the Reviewer, without the "Changed by the Reviewer" label', function () {
    $po = pidnt_po('uploaded');
    $reviewer = pidnt_reviewer();

    pidnt_pages($reviewer, $po, pidnt_doc($po), ['purchase_order' => '1-3'])->assertSessionHasNoErrors();

    expect(pidnt_row($po, 'purchase_order')->review_state)->toBe('ok')
        ->and(pidnt_row($po, 'purchase_order')->state)->toBeNull();

    $this->actingAs($reviewer)->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.checklist.items.0.from_pages', true)
        ->where('purchaseOrder.checklist.items.0.changed_by_reviewer', false));
});

it('asks for the reason after Verified and keeps it on the automatic mark', function () {
    $po = pidnt_po('verified');
    $reviewer = pidnt_reviewer();
    $doc = pidnt_doc($po);

    pidnt_pages($reviewer, $po, $doc, ['purchase_order' => '1'])->assertSessionHasErrors('reason');
    expect(pidnt_row($po, 'purchase_order'))->toBeNull();

    pidnt_pages($reviewer, $po, $doc, ['purchase_order' => '1'], 'Marked for the DV check')->assertSessionHasNoErrors();

    expect(pidnt_row($po, 'purchase_order')->last_reason)->toBe('Marked for the DV check');
});

it('takes the automatic OK back when the file is voided, and says so in that entry', function () {
    $po = pidnt_po('uploaded');
    $user = pidnt_procurement();
    pidnt_doc($po, 1, 'keep.pdf');
    $doc = pidnt_doc($po, 2, 'wrong.pdf');
    pidnt_pages($user, $po, $doc, ['purchase_order' => '1'])->assertSessionHasNoErrors();

    app(PoDocumentService::class)->void($po, $doc, 'Wrong supplier', pidnt_user('Admin'));

    expect(pidnt_state($po, 'purchase_order'))->toBeNull()
        ->and(pidnt_last('document_voided')->properties->toJson())->toContain('Purchase Order (PO): not marked');
});

it('takes the automatic OK back when the file is removed or replaced', function () {
    $user = pidnt_procurement();
    $admin = pidnt_user('Admin');

    $draft = pidnt_po('draft');
    $doc = pidnt_doc($draft);
    pidnt_pages($user, $draft, $doc, ['purchase_order' => '1'])->assertSessionHasNoErrors();

    app(PoDocumentService::class)->remove($draft, $doc, $admin);

    expect(pidnt_state($draft, 'purchase_order'))->toBeNull();

    $sent = pidnt_po('uploaded');
    $old = pidnt_doc($sent);
    pidnt_pages($user, $sent, $old, ['purchase_order' => '1'])->assertSessionHasNoErrors();

    $new = UploadedFile::fake()->createWithContent('new.pdf', "%PDF-1.4\n%%EOF\n");
    app(PoDocumentService::class)->replace($sent, $old, $new, 'Blurred scan', $admin);

    expect(pidnt_state($sent, 'purchase_order'))->toBeNull();
});
