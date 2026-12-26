<?php

use App\Models\PaymentReview;
use App\Models\PoChecklistItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ProcurementCheckService;
use App\Support\PaymentReadinessRule;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;

/* Step 4.8f: the Procurement checklist on the payment review. Helper names start with "dvchk_". */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function dvchk_processor(): User
{
    $user = User::factory()->create();
    $user->assignRole('MMS Staff');
    $user->givePermissionTo(config('mms_access.job_presets.dv-processor.permissions'));

    return $user;
}

function dvchk_po(): PurchaseOrder
{
    return PurchaseOrder::factory()->create(['mode_of_procurement' => 'Nego. Proc. - Emergency Cases', 'po_date' => '2026-10-08', 'status' => 'verified']);
}

function dvchk_mark(PurchaseOrder $po, string $key, string $state, ?string $note = null): void
{
    PoChecklistItem::query()->where('purchase_order_id', $po->id)->where('item_key', $key)->delete();
    (new PoChecklistItem)->forceFill([
        'purchase_order_id' => $po->id, 'item_key' => $key, 'label' => $key, 'state' => $state, 'note' => $note, 'set_by' => User::factory()->create()->id,
    ])->save();
}

/** A review with the copy a new review keeps (the delivery side is covered by PaymentReviewTest). */
function dvchk_review(PurchaseOrder $po): PaymentReview
{
    $review = new PaymentReview;
    $review->fill(['purchase_order_id' => $po->id, 'rule_provisional' => true]);
    $review->forceFill([
        'created_by' => User::factory()->create()->id,
        'checklist_snapshot' => PaymentReadinessRule::checklistSnapshot($po) + ['procurement' => app(ProcurementCheckService::class)->snapshot($po)],
    ])->save();

    return $review->fresh();
}

it('warns about required papers that are not OK, but not for a PO with no checklist', function () {
    $po = dvchk_po();

    expect(ProcurementCheckService::openPapers($po))->toBe([]);

    dvchk_mark($po, 'purchase_order', 'ok');
    dvchk_mark($po, 'caf', 'missing', 'Not signed');

    expect(ProcurementCheckService::openPapers($po))->toContain('caf')->not->toContain('purchase_order', 'stock_position');

    $check = collect(PaymentReadinessRule::evaluate(dvchk_review($po))['checks'])->firstWhere('key', 'procurement_checklist');

    expect($check['severity'])->toBe('warn')->and($check['passed'])->toBeFalse();
});

it('keeps what the checklist said when the review started', function () {
    $po = dvchk_po();
    dvchk_mark($po, 'caf', 'missing', 'Not signed');
    $review = dvchk_review($po);

    dvchk_mark($po, 'caf', 'ok');
    $view = app(ProcurementCheckService::class)->view($review, dvchk_processor());
    $caf = collect($view['items'])->firstWhere('key', 'caf');

    expect($caf['state'])->toBe('missing')
        ->and($caf['state_label'])->toBe('With Comments')
        ->and($view['changed'])->toBeTrue();
});

it('saves All papers match, then exceptions with their notes', function () {
    $po = dvchk_po();
    dvchk_mark($po, 'caf', 'ok');
    $review = dvchk_review($po);
    $url = "/payment-reviews/{$review->id}/checklist";
    $user = dvchk_processor();

    $this->actingAs($user)->put($url, ['procurement' => ['exceptions' => []]])->assertSessionHasNoErrors();
    expect($review->fresh()->procurement_match['matched'])->toBeTrue();

    $this->actingAs($user)->put($url, ['procurement' => ['exceptions' => ['caf' => 'Amount differs']]])->assertSessionHasNoErrors();
    expect($review->fresh()->procurement_match['exceptions'])->toBe(['caf' => 'Amount differs']);

    $this->actingAs($user)->put($url, ['procurement' => ['exceptions' => ['not_a_paper' => 'x']]])->assertSessionHasErrors('form');
});

it('has no block for a review started before this step, and refuses a match there', function () {
    $po = dvchk_po();
    $review = dvchk_review($po);
    $review->forceFill(['checklist_snapshot' => PaymentReadinessRule::checklistSnapshot($po)])->save();

    expect(app(ProcurementCheckService::class)->view($review->fresh(), dvchk_processor()))->toBeNull();

    $this->actingAs(dvchk_processor())->put("/payment-reviews/{$review->id}/checklist", ['procurement' => ['exceptions' => []]])->assertSessionHasErrors('form');
});

it('refuses people who may not work on the review', function () {
    $po = dvchk_po();
    dvchk_mark($po, 'caf', 'ok');
    $finance = User::factory()->create();
    $finance->assignRole('Finance');

    $this->actingAs($finance)->put('/payment-reviews/'.dvchk_review($po)->id.'/checklist', ['procurement' => ['exceptions' => []]])->assertForbidden();
});
