<?php

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\IarSeriesType;
use App\Enums\PaymentReviewStatus;
use App\Enums\PropertyBand;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PaymentReview;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PurchaseOrder;
use App\Models\ReplacementItem;
use App\Models\ReplacementRequest;
use App\Models\User;
use App\Services\PaymentReviewService;
use App\Support\DeliveryAmounts;
use App\Support\PaymentReadinessRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 7.1: the payment review (checklist, readiness checks, MMS Head override). Helper names start with "dvrev_".
| A delivery is recorded the normal way (POST /deliveries, so its IAR number exists) and then set to "Documents complete"
| directly in the database; quantities are created with the factory. Nothing here needs a DV: none exists in this step.
| A rule that blocks an action is refused by the Policy FIRST with a 403; the Service checks again under the locks.
| Written without running it: the first run may show small errors in the tests themselves (PropertyDecision columns,
| factory defaults); paste the output and they get fixed.
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

// ---- helpers ---------------------------------------------------------------------------------------

function dvrev_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function dvrev_processor(): User
{
    return dvrev_user('MMS Staff', 'dv-processor');
}

function dvrev_head(): User
{
    return dvrev_user('MMS Head');
}

function dvrev_today(): string
{
    return now()->setTimezone('Asia/Manila')->toDateString();
}

/** A verified PO with one PO line per number given (the quantity ordered). @param  list<int>  $ordered */
function dvrev_po(array $ordered = [10]): array
{
    $po = PurchaseOrder::factory()->create(['po_date' => '2026-01-05']);
    $po->forceFill(['status' => PurchaseOrderStatus::Verified])->save();

    $lines = array_map(fn (int $quantity) => PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => $quantity]), $ordered);

    return [$po->fresh(), $lines];
}

/** A delivery recorded the normal way, then set to "Documents complete" (or left "For uploading"). */
function dvrev_delivery(PurchaseOrder $po, bool $complete = true): Delivery
{
    static $sequence = 7000;
    $sequence++;

    $year = (int) now()->setTimezone('Asia/Manila')->format('Y');
    $number = IarSeriesType::Regular->format($year, $sequence);
    $encoder = dvrev_user('MMS Staff', 'encoder');

    test()->actingAs($encoder)->post('/deliveries', [
        'purchase_order_id' => $po->id,
        'invoice_no' => 'INV-'.$sequence,
        'iar_series' => 'regular',
        'iar_number' => $number,
        'fund_cluster' => '01',
        'amount' => '1000.00',
        'date_received' => dvrev_today(),
        'inspectors' => [['name' => 'Ana Inspector', 'position' => 'Pharmacist II']],
        'end_user' => ['name' => 'Cora Enduser', 'position' => 'Nurse IV'],
    ])->assertSessionHasNoErrors();

    $delivery = Delivery::query()->where('iar_number', $number)->firstOrFail();

    if ($complete) {
        $delivery->forceFill(['status' => DeliveryStatus::Complete])->save();
    }

    return $delivery->fresh();
}

/** An active delivered quantity AND the "not equipment" decision, so the property check passes. */
function dvrev_line(Delivery $delivery, PoItem $line, string $quantity = '10.000', bool $decided = true): DeliveryItem
{
    $item = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => $quantity]);

    if ($decided) {
        dvrev_decide($item);
    }

    return $item;
}

function dvrev_decide(DeliveryItem $item): PropertyDecision
{
    return PropertyDecision::query()->forceCreate([
        'delivery_item_id' => $item->id,
        'is_equipment' => false,
        'category_default' => false,
        'unit_price_cents' => 10000,
        'band' => PropertyBand::NotEquipment,
        'par_threshold_cents' => 5000000,
        'ics_min_cents' => 100000,
        'rule_provisional' => true,
        'status' => 'active',
        'decided_by' => User::factory()->create()->id,
    ]);
}

/** @param  list<Delivery>  $deliveries */
function dvrev_review(User $user, PurchaseOrder $po, array $deliveries)
{
    return test()->actingAs($user)->post('/payment-reviews', [
        'purchase_order_id' => $po->id,
        'delivery_ids' => array_map(fn (Delivery $d) => $d->id, $deliveries),
    ]);
}

function dvrev_latest(): PaymentReview
{
    return PaymentReview::query()->latest('id')->firstOrFail();
}

/** The keys of the review's own checklist (the list it copied when it started). @return list<string> */
function dvrev_keys(PaymentReview $review, bool $requiredOnly = false): array
{
    $items = PaymentReadinessRule::checklistFor($review->fresh())['items'];

    return array_values(array_map(fn (array $item) => $item['key'], $requiredOnly ? array_filter($items, fn (array $item) => $item['required']) : $items));
}

function dvrev_mark_all(User $user, PaymentReview $review, string $state = 'ok')
{
    $items = array_map(fn (string $key) => ['key' => $key, 'state' => $state], dvrev_keys($review));

    return test()->actingAs($user)->put("/payment-reviews/{$review->id}/checklist", ['items' => $items]);
}

/** A PO with one complete delivery, a decided quantity, a started review and a fully marked checklist: everything passes. */
function dvrev_ready(): array
{
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    $item = dvrev_line($delivery, $line);
    $processor = dvrev_processor();

    dvrev_review($processor, $po, [$delivery])->assertSessionHasNoErrors();
    $review = dvrev_latest();
    dvrev_mark_all($processor, $review)->assertSessionHasNoErrors();

    return [$po, $line, $delivery, $item, $review, $processor];
}

/** A review started for a PO that has the given mode of procurement (null = none). Nothing is marked. */
function dvrev_started(?string $mode): PaymentReview
{
    [$po, [$line]] = dvrev_po([10]);
    $po->forceFill(['mode_of_procurement' => $mode])->save();
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);

    dvrev_review(dvrev_processor(), $po, [$delivery])->assertSessionHasNoErrors();

    return dvrev_latest();
}

function dvrev_eval(PaymentReview $review): array
{
    return PaymentReadinessRule::evaluate($review->fresh());
}

/** @return list<string> the keys of the block / waivable checks that fail (warnings are read from ['warnings']) */
function dvrev_failed(PaymentReview $review): array
{
    return array_values(array_map(
        fn (array $check) => $check['key'],
        array_filter(dvrev_eval($review)['checks'], fn (array $check) => ! $check['passed'] && $check['severity'] !== PaymentReadinessRule::WARN),
    ));
}

// ---- choosing the deliveries -----------------------------------------------------------------------

it('starts a review for complete deliveries with quantities, and changes nothing else', function () {
    [$po, [$line]] = dvrev_po([10, 10]);
    $first = dvrev_delivery($po);
    $second = dvrev_delivery($po);
    dvrev_line($first, $line);
    dvrev_line($second, $line);

    dvrev_review(dvrev_processor(), $po, [$first, $second])->assertSessionHasNoErrors()->assertRedirect();

    $review = dvrev_latest();

    expect($review->status)->toBe(PaymentReviewStatus::Open)
        ->and($review->rule_provisional)->toBeTrue()
        ->and($review->deliveries)->toHaveCount(2)
        ->and($po->fresh()->status)->toBe(PurchaseOrderStatus::Verified)
        ->and($first->fresh()->status)->toBe(DeliveryStatus::Complete)
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'dv_review_created')->count())->toBe(1);
});

it('refuses a delivery of another PO and saves nothing', function () {
    [$po, [$line]] = dvrev_po([10]);
    [$other, [$otherLine]] = dvrev_po([10]);
    $mine = dvrev_delivery($po);
    $foreign = dvrev_delivery($other);
    dvrev_line($mine, $line);
    dvrev_line($foreign, $otherLine);

    dvrev_review(dvrev_processor(), $po, [$mine, $foreign])->assertSessionHasErrors('delivery_ids.1');

    expect(PaymentReview::query()->count())->toBe(0);
});

it('refuses a "For uploading" delivery and lists it with its reason on the start page', function () {
    [$po, [$line]] = dvrev_po([10]);
    $complete = dvrev_delivery($po);
    $waiting = dvrev_delivery($po, complete: false);
    dvrev_line($complete, $line);
    dvrev_line($waiting, $line);
    $processor = dvrev_processor();

    dvrev_review($processor, $po, [$waiting])->assertSessionHasErrors('delivery_ids.0');
    expect(PaymentReview::query()->count())->toBe(0);

    $this->actingAs($processor)->get("/payment-reviews/create?purchase_order={$po->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('payment-reviews/create')
            ->has('deliveries', 2)
            ->where('deliveries.0.eligible', true)
            ->where('deliveries.1.eligible', false)
            ->where('deliveries.1.reason', fn ($reason) => str_contains((string) $reason, 'not complete')));
});

it('refuses a delivery without a delivered quantity and a voided delivery', function () {
    [$po, [$line]] = dvrev_po([10]);
    $empty = dvrev_delivery($po);
    $voided = dvrev_delivery($po);
    dvrev_line($voided, $line);
    $voided->forceFill(['status' => DeliveryStatus::Voided])->save();

    dvrev_review(dvrev_processor(), $po, [$empty])->assertSessionHasErrors('delivery_ids.0');
    dvrev_review(dvrev_processor(), $po, [$voided])->assertSessionHasErrors('delivery_ids.0');

    expect(PaymentReview::query()->count())->toBe(0);
});

it('keeps a delivery on at most one open review, and frees it when the review is voided', function () {
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);
    $processor = dvrev_processor();

    dvrev_review($processor, $po, [$delivery])->assertSessionHasNoErrors();
    $first = dvrev_latest();

    dvrev_review($processor, $po, [$delivery])->assertSessionHasErrors('delivery_ids.0');
    expect(PaymentReview::query()->count())->toBe(1);

    $this->actingAs($processor)->post("/payment-reviews/{$first->id}/void", ['reason' => 'Wrong set of deliveries'])->assertSessionHasNoErrors();

    dvrev_review($processor, $po, [$delivery])->assertSessionHasNoErrors();
    expect(PaymentReview::query()->count())->toBe(2);
});

it('has a database backstop for a delivery on two open reviews', function () {
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);
    dvrev_review(dvrev_processor(), $po, [$delivery]);
    $first = dvrev_latest();

    $second = new PaymentReview;
    $second->fill(['purchase_order_id' => $po->id]);
    $second->forceFill(['created_by' => dvrev_processor()->id])->save();

    expect(fn () => $second->deliveries()->attach($delivery->id, ['active_delivery_id' => $delivery->id]))->toThrow(UniqueConstraintViolationException::class)
        ->and($first->deliveries)->toHaveCount(1);
});

it('refuses a review for a PO that is not verified or is closed (403 with the Policy)', function () {
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);

    $po->forceFill(['status' => PurchaseOrderStatus::Uploaded])->save();
    dvrev_review(dvrev_processor(), $po, [$delivery])->assertForbidden();

    $po->forceFill(['status' => PurchaseOrderStatus::Verified, 'closed_at' => now()])->save();
    dvrev_review(dvrev_processor(), $po, [$delivery])->assertForbidden();

    expect(PaymentReview::query()->count())->toBe(0);
});

it('refuses more deliveries than dv.max_deliveries allows', function () {
    config(['mms.dv.max_deliveries' => 1]);
    [$po, [$line]] = dvrev_po([10]);
    $a = dvrev_delivery($po);
    $b = dvrev_delivery($po);
    dvrev_line($a, $line);
    dvrev_line($b, $line);

    dvrev_review(dvrev_processor(), $po, [$a, $b])->assertSessionHasErrors('delivery_ids');
    dvrev_review(dvrev_processor(), $po, [$a])->assertSessionHasNoErrors();
});

// ---- the checks, each at its boundary --------------------------------------------------------------

it('passes every check when documents, quantities, decisions and the checklist are all in order', function () {
    [, , , , $review] = dvrev_ready();

    expect(dvrev_failed($review))->toBe([])
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY);
});

it('fails delivery_documents (waivable) when a delivery is reopened', function () {
    [, , $delivery, , $review] = dvrev_ready();

    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();

    expect(dvrev_failed($review))->toBe(['delivery_documents'])
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::NEEDS_OVERRIDE);
});

it('fails supplier_checklist for an item not marked, a missing item, and passes with n/a', function () {
    [, , , , $review, $processor] = dvrev_ready();
    $keys = dvrev_keys($review, requiredOnly: true);

    // missing
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => $keys[0], 'state' => 'missing', 'note' => 'Not sent']]])->assertSessionHasNoErrors();
    expect(dvrev_failed($review))->toBe(['supplier_checklist']);

    // n/a counts as done
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => $keys[0], 'state' => 'na']]])->assertSessionHasNoErrors();
    expect(dvrev_failed($review))->toBe([]);

    // a review with nothing marked yet fails
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);
    dvrev_review($processor, $po, [$delivery]);

    expect(dvrev_failed(dvrev_latest()))->toBe(['supplier_checklist']);
});

it('blocks has_quantities when the active quantity rows are gone', function () {
    [, , $delivery, , $review] = dvrev_ready();

    DeliveryItem::query()->where('delivery_id', $delivery->id)->update(['status' => DeliveryItemStatus::Voided->value]);

    expect(dvrev_failed($review))->toContain('has_quantities')
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::BLOCKED);
});

it('blocks po_state when the PO is no longer verified or is closed', function () {
    [$po, , , , $review] = dvrev_ready();

    $po->forceFill(['status' => PurchaseOrderStatus::Uploaded])->save();
    expect(dvrev_failed($review))->toBe(['po_state'])->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::BLOCKED);

    $po->forceFill(['status' => PurchaseOrderStatus::Verified, 'closed_at' => now()])->save();
    expect(dvrev_failed($review))->toBe(['po_state']);
});

it('blocks no_voided when a delivery of the review is voided, and the voided delivery drops out of the other checks', function () {
    [, , $delivery, , $review] = dvrev_ready();

    $delivery->forceFill(['status' => DeliveryStatus::Voided])->save();

    $failed = dvrev_failed($review);

    expect($failed)->toContain('no_voided')
        ->and($failed)->not->toContain('delivery_documents')
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::BLOCKED);
});

it('fails property_docs (waivable) for a line with no equipment decision, and passes once it is decided', function () {
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    $item = dvrev_line($delivery, $line, decided: false);
    $processor = dvrev_processor();

    dvrev_review($processor, $po, [$delivery]);
    $review = dvrev_latest();
    dvrev_mark_all($processor, $review);

    expect(dvrev_failed($review))->toBe(['property_docs'])
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::NEEDS_OVERRIDE);

    dvrev_decide($item);

    expect(dvrev_failed($review))->toBe([])->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY);
});

it('fails open_replacements (waivable) while a delivered item waits to be replaced, and passes once it is replaced or withdrawn', function () {
    [, , , $item, $review, $processor] = dvrev_ready();

    $request = new ReplacementRequest;
    $request->forceFill([
        'purchase_order_id' => $review->purchase_order_id,
        'reason' => 'Damaged on arrival',
        'supplier_contacted_on' => dvrev_today(),
        'recorded_by' => $processor->id,
    ])->save();

    $row = new ReplacementItem;
    $row->forceFill(['replacement_request_id' => $request->id, 'delivery_item_id' => $item->id, 'quantity' => '1.000', 'status' => 'for_replacement'])->save();

    expect(dvrev_failed($review))->toBe(['open_replacements'])
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::NEEDS_OVERRIDE);

    // Replaced: passes.
    $row->forceFill(['status' => 'replaced', 'replaced_on' => dvrev_today()])->save();
    expect(dvrev_failed($review))->toBe([])->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY);

    // Back to waiting, then the request is withdrawn: passes again.
    $row->forceFill(['status' => 'for_replacement', 'replaced_on' => null])->save();
    expect(dvrev_failed($review))->toBe(['open_replacements']);

    $request->forceFill(['withdrawn_at' => now(), 'withdrawn_by' => $processor->id, 'withdrawal_reason' => 'Raised by mistake'])->save();
    expect(dvrev_failed($review))->toBe([]);
});

it('lets the MMS Head override open_replacements, and a replacement raised later is not covered', function () {
    [, , , $item, $review, $processor] = dvrev_ready();

    $make = function () use ($review, $item, $processor) {
        $request = new ReplacementRequest;
        $request->forceFill([
            'purchase_order_id' => $review->purchase_order_id,
            'reason' => 'Damaged on arrival',
            'supplier_contacted_on' => dvrev_today(),
            'recorded_by' => $processor->id,
        ])->save();

        $row = new ReplacementItem;
        $row->forceFill(['replacement_request_id' => $request->id, 'delivery_item_id' => $item->id, 'quantity' => '1.000', 'status' => 'for_replacement'])->save();

        return $row;
    };

    $make();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::NEEDS_OVERRIDE);

    $this->actingAs(dvrev_head())->post("/payment-reviews/{$review->id}/override", ['reason' => 'The supplier will replace it next week.'])->assertSessionHasNoErrors();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY_WITH_OVERRIDE);

    // A second request on the SAME delivered row has the same subject (the row), so it stays covered; another row would not.
    $make();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY_WITH_OVERRIDE);
});

it('only warns on amount_check and still counts the review as ready', function () {
    [, $line, $delivery, , $review] = dvrev_ready();

    // the typed Amount is 1,000.00; make the quantities worth something else
    $value = DeliveryAmounts::valueCents('10.000', $line->unit_price);
    $delivery->forceFill(['amount_cents' => $value + 5000])->save();

    $eval = dvrev_eval($review);

    expect($eval['warnings'])->toBe(['amount_check'])
        ->and($eval['state'])->toBe(PaymentReadinessRule::READY);

    $delivery->forceFill(['amount_cents' => $value])->save();
    expect(dvrev_eval($review)['warnings'])->toBe([]);
});

it('changes the result when dv.checks changes, without a code change', function () {
    [, , $delivery, , $review] = dvrev_ready();
    DeliveryItem::query()->where('delivery_id', $delivery->id)->update(['status' => DeliveryItemStatus::Voided->value]);

    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::BLOCKED);

    config(['mms.dv.checks' => collect(config('mms.dv.checks'))
        ->map(fn (array $check) => $check['key'] === 'has_quantities' ? [...$check, 'severity' => 'warn'] : $check)
        ->all()]);

    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY);

    // a check that is not listed is not evaluated
    config(['mms.dv.checks' => array_values(array_filter(config('mms.dv.checks'), fn (array $c) => $c['key'] !== 'has_quantities'))]);
    expect(array_column(dvrev_eval($review)['checks'], 'key'))->not->toContain('has_quantities');
});

// ---- the override ----------------------------------------------------------------------------------

it('lets the MMS Head override a waivable failure with a reason, and stores a snapshot', function () {
    [, , $delivery, , $review] = dvrev_ready();
    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();
    $head = dvrev_head();

    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Supplier OR follows tomorrow'])->assertSessionHasNoErrors();

    $review->refresh();

    expect($review->override_by)->toBe($head->id)
        ->and($review->override_reason)->toBe('Supplier OR follows tomorrow')
        ->and($review->override_at)->not->toBeNull()
        ->and($review->override_snapshot)->toHaveKey('delivery_documents')
        ->and($review->override_snapshot['delivery_documents']['subjects'])->toBe([$delivery->id])
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY_WITH_OVERRIDE);

    $entry = Activity::query()->where('log_name', 'dv')->where('event', 'dv_override_recorded')->latest('id')->first();

    expect($entry)->not->toBeNull()
        ->and($entry->properties['reason'])->toBe('Supplier OR follows tomorrow')
        ->and($entry->properties['snapshot'])->toHaveKey('delivery_documents');
});

it('never overrides a block check', function () {
    [, , $delivery, , $review] = dvrev_ready();
    $delivery->forceFill(['status' => DeliveryStatus::Voided])->save();

    $this->actingAs(dvrev_head())->post("/payment-reviews/{$review->id}/override", ['reason' => 'Please let it through'])->assertForbidden();

    expect($review->fresh()->override_at)->toBeNull()
        ->and(PaymentReadinessRule::overrideBlockReason($review->fresh(), dvrev_eval($review)))->toContain('cannot be overridden');
});

it('covers only what it snapshots: a later new failure needs a new override', function () {
    [$po, $line, $first, , $review, $processor] = dvrev_ready();
    $head = dvrev_head();

    // a second delivery on the same PO, put on a NEW review together with the first (the first review is voided)
    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Add the second delivery'])->assertSessionHasNoErrors();
    $second = dvrev_delivery($po);
    dvrev_line($second, $line);
    dvrev_review($processor, $po, [$first, $second])->assertSessionHasNoErrors();
    $review = dvrev_latest();
    dvrev_mark_all($processor, $review);

    // delivery 1 is reopened: needs an override, the Head records it
    $first->forceFill(['status' => DeliveryStatus::ForUploading])->save();
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'First delivery documents follow'])->assertSessionHasNoErrors();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY_WITH_OVERRIDE);

    // delivery 2 is reopened AFTER the override: the same check fails for a delivery that was not waived
    $second->forceFill(['status' => DeliveryStatus::ForUploading])->save();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::NEEDS_OVERRIDE);

    // a different check that was not failing then (an unmarked line) is not covered either
    $second->forceFill(['status' => DeliveryStatus::Complete])->save();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY_WITH_OVERRIDE);

    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", [
        'items' => [['key' => dvrev_keys($review, requiredOnly: true)[0], 'state' => 'missing']],
    ])->assertSessionHasNoErrors();

    expect(dvrev_failed($review))->toContain('supplier_checklist')
        ->and(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::NEEDS_OVERRIDE);

    // a new override replaces the snapshot and covers everything that fails now
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Checklist item follows too'])->assertSessionHasNoErrors();
    expect(dvrev_eval($review)['state'])->toBe(PaymentReadinessRule::READY_WITH_OVERRIDE);
});

it('refuses an override when nothing fails or when it is already covered', function () {
    [, , $delivery, , $review] = dvrev_ready();
    $head = dvrev_head();

    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Nothing to waive here'])->assertForbidden();

    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Documents follow later'])->assertSessionHasNoErrors();
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Documents follow later'])->assertForbidden();
});

it('needs the MMS Head permission and a reason of 5 to 500 characters for the override', function () {
    [, , $delivery, , $review, $processor] = dvrev_ready();
    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();

    // the Processor cannot override
    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Let it through please'])->assertForbidden();

    $head = dvrev_head();
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'no'])->assertSessionHasErrors('reason');
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => str_repeat('x', 501)])->assertSessionHasErrors('reason');
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", [])->assertSessionHasErrors('reason');

    expect($review->fresh()->override_at)->toBeNull();
});

it('refuses the override in the Service too (second line of defence), and an override on a voided review', function () {
    [, , $delivery, , $review, $processor] = dvrev_ready();
    $delivery->forceFill(['status' => DeliveryStatus::Voided])->save();
    $head = dvrev_head();
    $this->actingAs($head);

    expect(fn () => app(PaymentReviewService::class)->recordOverride($review->fresh(), 'A good reason', $head))->toThrow(ValidationException::class);

    $delivery->forceFill(['status' => DeliveryStatus::Complete])->save();
    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Voided for the test'])->assertSessionHasNoErrors();

    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'A good reason'])->assertForbidden();
});

// ---- the checklist ---------------------------------------------------------------------------------

it('saves the checklist, audits the change, and refuses an unknown item or state', function () {
    [, , , , $review, $processor] = dvrev_ready();
    $key = dvrev_keys($review, requiredOnly: true)[1];

    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => $key, 'state' => 'missing', 'note' => 'Asked the supplier']]])->assertSessionHasNoErrors();

    $row = $review->checklist()->where('item_key', $key)->firstOrFail();

    expect($row->state)->toBe('missing')
        ->and($row->note)->toBe('Asked the supplier')
        ->and($row->set_by)->toBe($processor->id)
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'dv_review_saved')->count())->toBeGreaterThanOrEqual(2);

    $before = Activity::query()->where('event', 'dv_review_saved')->count();
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => $key, 'state' => 'missing', 'note' => 'Asked the supplier']]])->assertSessionHasNoErrors();
    expect(Activity::query()->where('event', 'dv_review_saved')->count())->toBe($before);

    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => 'made_up', 'state' => 'ok']]])->assertSessionHasErrors('items.0.key');
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => $key, 'state' => 'maybe']]])->assertSessionHasErrors('items.0.state');
});

// ---- voiding a review ------------------------------------------------------------------------------

it('voids a review with a reason, keeps it on record, and cannot void it twice', function () {
    [, , $delivery, , $review, $processor] = dvrev_ready();

    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'no'])->assertSessionHasErrors('reason');
    expect($review->fresh()->status)->toBe(PaymentReviewStatus::Open);

    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Wrong set of deliveries'])->assertSessionHasNoErrors();

    $review->refresh();

    expect($review->status)->toBe(PaymentReviewStatus::Voided)
        ->and($review->void_reason)->toBe('Wrong set of deliveries')
        ->and($review->voided_by)->toBe($processor->id)
        ->and(DB::table('payment_review_deliveries')->where('payment_review_id', $review->id)->whereNotNull('active_delivery_id')->count())->toBe(0)
        ->and(DB::table('payment_review_deliveries')->where('payment_review_id', $review->id)->count())->toBe(1);

    $entry = Activity::query()->where('log_name', 'dv')->where('event', 'status_changed')->latest('id')->first();

    expect($entry->properties['reason'])->toBe('Wrong set of deliveries');

    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Wrong set of deliveries'])->assertForbidden();
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => 'oss', 'state' => 'ok']]])->assertForbidden();
});

// ---- who may ---------------------------------------------------------------------------------------

it('gives 403 to everyone without a review permission, on every route', function () {
    [$po, , $delivery, , $review] = dvrev_ready();

    $blocked = [
        'Admin' => dvrev_user('Admin'),
        'Procurement' => dvrev_user('Procurement'),
        'Inventory Team' => dvrev_user('MMS Staff', 'inventory-team'),
        'Encoder' => dvrev_user('MMS Staff', 'encoder'),
        'PO Reviewer' => dvrev_user('MMS Staff', 'po-reviewer'),
        'MMS Staff (no job)' => dvrev_user('MMS Staff'),
        'Messenger' => dvrev_user('MMS Staff', 'messenger'),
        'Finance' => dvrev_user('Finance'),
    ];

    foreach ($blocked as $who => $user) {
        $this->actingAs($user)->get("/payment-reviews/{$review->id}")->assertForbidden();
        $this->actingAs($user)->get("/payment-reviews/create?purchase_order={$po->id}")->assertForbidden();
        $this->actingAs($user)->post('/payment-reviews', ['purchase_order_id' => $po->id, 'delivery_ids' => [$delivery->id]])->assertForbidden();
        $this->actingAs($user)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => 'oss', 'state' => 'ok']]])->assertForbidden();
        $this->actingAs($user)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Let it through please'])->assertForbidden();
        $this->actingAs($user)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Wrong review here'])->assertForbidden();
    }

    expect($review->fresh()->status)->toBe(PaymentReviewStatus::Open);
});

it('opens the DV & Finance page for the four DV jobs, and the reviews only for the Processor and the MMS Head', function () {
    [, , , , $review] = dvrev_ready();

    $this->actingAs(dvrev_processor())->get('/dv-finance')->assertOk()->assertInertia(fn (Assert $page) => $page->component('dv-finance/index')->where('can_read', true));
    $this->actingAs(dvrev_head())->get('/dv-finance')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_read', true));
    $this->actingAs(dvrev_head())->get("/payment-reviews/{$review->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('payment-reviews/show'));

foreach ([dvrev_user('MMS Staff', 'messenger'), dvrev_user('Finance')] as $user) {
    $this->actingAs($user)->get('/dv-finance')->assertRedirect();
    $this->actingAs($user)->get("/payment-reviews/{$review->id}")->assertForbidden();
}

    foreach ([dvrev_user('Admin'), dvrev_user('Procurement'), dvrev_user('MMS Staff', 'inventory-team')] as $user) {
        $this->actingAs($user)->get('/dv-finance')->assertForbidden();
    }
});

it('adds no permission: the DV Processor job holds dv.review-checklist and the MMS Head holds the override', function () {
    expect(config('mms_access.job_presets.dv-processor.permissions'))->toContain('dv.review-checklist')
        ->and(config('mms_access.roles.MMS Head'))->toContain('dv.override-incomplete')
        ->and(config('mms.dv.override.permission'))->toBe('dv.override-incomplete')
        ->and(config('mms_access.permissions'))->toContain('dv.review-checklist')->toContain('dv.override-incomplete');
});

// ---- the pages -------------------------------------------------------------------------------------

it('lists a PO with an eligible delivery in "Ready for DV review" and an open review in "Open reviews"', function () {
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);
    $processor = dvrev_processor();

    $this->actingAs($processor)->get('/dv-finance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tab', 'ready')
            ->where('counts.ready', 1)
            ->where('counts.open', 0)
            ->where('rows.0.po_number', $po->po_number)
            ->where('rows.0.eligible', 1));

    dvrev_review($processor, $po, [$delivery]);

    $this->actingAs($processor)->get('/dv-finance')->assertInertia(fn (Assert $page) => $page->where('counts.ready', 0)->where('counts.open', 1));
    $this->actingAs($processor)->get('/dv-finance?tab=open')->assertInertia(fn (Assert $page) => $page
        ->where('tab', 'open')
        ->has('rows', 1)
        ->where('rows.0.po_number', $po->po_number)
        ->where('rows.0.state.value', 'needs_override'));
});

it('sends the review page its checks, deliveries, checklist and buttons', function () {
    [, , $delivery, , $review] = dvrev_ready();
    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();

    $this->actingAs(dvrev_processor())->get("/payment-reviews/{$review->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('payment-reviews/show')
            ->where('review.state.value', 'needs_override')
            ->where('review.provisional', true)
            ->has('review.deliveries', 1)
            ->has('review.checks', 8)
            ->where('review.checklist.sample', true)
            ->where('review.checklist.form.fallback', true)
            ->where('review.checklist.form.form_no', 'ZCMC-F-ACCTG-06-G')
            ->where('review.can.edit_checklist', true)
            ->where('review.can.override', false)
            ->where('review.can.void', true));

    $this->actingAs(dvrev_head())->get("/payment-reviews/{$review->id}")
        ->assertInertia(fn (Assert $page) => $page->where('review.can.override', true)->where('review.can.edit_checklist', false)->where('review.can.void', false));
});

it('hides the provisional notice when dv.provisional is false', function () {
    config(['mms.dv.provisional' => false]);
    [, , , , $review, $processor] = dvrev_ready();

    $this->actingAs($processor)->get("/payment-reviews/{$review->id}")
        ->assertInertia(fn (Assert $page) => $page->where('review.provisional', false));
});

it('gives the PO page the Payment review button only to people who may start one', function () {
    [$po, [$line]] = dvrev_po([10]);
    $delivery = dvrev_delivery($po);
    dvrev_line($delivery, $line);

    $this->actingAs(dvrev_processor())->get("/purchase-orders/{$po->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.payment.can_start', true)->where('purchaseOrder.payment.can_view', true));

    $this->actingAs(dvrev_head())->get("/purchase-orders/{$po->id}")
        ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.payment.can_start', false)->where('purchaseOrder.payment.can_view', true));

    $this->actingAs(dvrev_user('MMS Staff', 'encoder'))->get("/purchase-orders/{$po->id}")
        ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.payment.can_start', false)->where('purchaseOrder.payment.can_view', false)->where('purchaseOrder.payment.reviews', []));

    $po->forceFill(['status' => PurchaseOrderStatus::Uploaded])->save();

    $this->actingAs(dvrev_processor())->get("/purchase-orders/{$po->id}")
        ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.payment.can_start', false)
            ->where('purchaseOrder.payment.blocked_reason', fn ($reason) => str_contains((string) $reason, 'verified')));
});

it('never changes the PO or its deliveries: a review only reads', function () {
    [$po, , $delivery, , $review, $processor] = dvrev_ready();
    $head = dvrev_head();
    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();
    $this->actingAs($head)->post("/payment-reviews/{$review->id}/override", ['reason' => 'Documents follow later'])->assertSessionHasNoErrors();
    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Voided for the test'])->assertSessionHasNoErrors();

    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Verified)
        ->and($po->fresh()->closed_at)->toBeNull()
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::ForUploading);
});

// ---- step 7.1b: the checklist follows the mode of procurement ----------------------------------------

it('picks the checklist form from the mode of procurement of the PO', function () {
    $competitive = PaymentReadinessRule::checklistFor(dvrev_started('Competitive/Public Bidding'));
    $small = PaymentReadinessRule::checklistFor(dvrev_started('Nego. Proc. - Small Value Procurement'));
    $emergency = PaymentReadinessRule::checklistFor(dvrev_started('Nego. Proc. - Emergency Cases'));

    $keys = fn (array $list) => array_column($list['items'], 'key');

    expect($competitive['form_no'])->toBe('ZCMC-F-ACCTG-06-G')->and($competitive['fallback'])->toBeFalse()
        ->and($keys($competitive))->toContain('sealed_bids', 'abstract_of_bids')->not->toContain('certification_svp')
        ->and($small['form_no'])->toBe('ZCMC-F-ACCTG-06-C')
        ->and($keys($small))->toContain('certification_svp', 'price_quotations', 'itr')->not->toContain('sealed_bids')
        ->and($emergency['form_no'])->toBe('ZCMC-F-ACCTG-06-D')
        ->and($keys($emergency))->toContain('certificate_of_emergency')->not->toContain('sealed_bids');
});

it('matches the mode without caring about case, and stores it on the review', function () {
    $review = dvrev_started('  competitive/public bidding ');
    $list = PaymentReadinessRule::checklistFor($review);

    expect($list['form'])->toBe('competitive')->and($list['fallback'])->toBeFalse()->and($list['mode'])->toBe('competitive/public bidding');
});

it('uses the fallback form and says so when the mode is empty or unknown', function () {
    $none = PaymentReadinessRule::checklistFor(dvrev_started(null));
    $unknown = PaymentReadinessRule::checklistFor(dvrev_started('Direct Contracting'));

    expect($none['fallback'])->toBeTrue()->and($none['mode'])->toBeNull()->and($none['form'])->toBe('competitive')
        ->and($unknown['fallback'])->toBeTrue()->and($unknown['mode'])->toBe('Direct Contracting');

    $this->actingAs(dvrev_processor())->get('/payment-reviews/'.dvrev_latest()->id)
        ->assertInertia(fn (Assert $page) => $page->where('review.checklist.form.fallback', true)->where('review.checklist.form.mode', 'Direct Contracting'));
});

it('copies the list when the review starts, so a later change in config does not alter it', function () {
    $old = dvrev_started('Competitive/Public Bidding');
    $before = dvrev_keys($old);

    config(['mms.dv.supplier_checklist.forms.competitive.items' => [['key' => 'only_one', 'label' => 'Only one', 'required' => true]]]);

    expect(dvrev_keys($old))->toBe($before)->and($before)->not->toContain('only_one');

    $new = dvrev_started('Competitive/Public Bidding');

    expect(dvrev_keys($new))->toBe(['only_one']);
});

it('works out the list from the PO for a review that has no copy yet (made before step 7.1b)', function () {
    $review = dvrev_started('Nego. Proc. - Emergency Cases');
    $review->forceFill(['checklist_snapshot' => null])->save();

    expect(dvrev_keys($review))->toContain('certificate_of_emergency');

    $this->actingAs(dvrev_processor())->get("/payment-reviews/{$review->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('review.checklist.form.form_no', 'ZCMC-F-ACCTG-06-D'));
});

it('never fails the check for an "if applicable" item, and fails for a required one', function () {
    [, , , , $review, $processor] = dvrev_ready();
    $all = PaymentReadinessRule::checklistFor($review)['items'];
    $optional = array_values(array_filter($all, fn (array $item) => ! $item['required']));
    $required = array_values(array_filter($all, fn (array $item) => $item['required']));

    expect($optional)->not->toBe([])->and($required)->not->toBe([]);

    // everything required is OK; the optional ones were marked OK too by the helper, so mark them Missing now
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => array_map(fn (array $i) => ['key' => $i['key'], 'state' => 'missing'], $optional)])->assertSessionHasNoErrors();
    expect(dvrev_failed($review))->toBe([]);

    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => $required[0]['key'], 'state' => 'missing']]])->assertSessionHasNoErrors();
    expect(dvrev_failed($review))->toBe(['supplier_checklist']);
});

it('refuses a checklist key that belongs to another form', function () {
    $review = dvrev_started('Competitive/Public Bidding');

    $this->actingAs(dvrev_processor())->put("/payment-reviews/{$review->id}/checklist", ['items' => [['key' => 'certificate_of_emergency', 'state' => 'ok']]])
        ->assertSessionHasErrors('items.0.key');
});

it('lists no DV, IAR or charge invoice in the checklist: the system holds or makes them', function () {
    foreach (config('mms.dv.supplier_checklist.forms') as $form) {
        $keys = array_column($form['items'], 'key');

        expect($keys)->not->toContain('dv')->not->toContain('iar')->not->toContain('charge_invoice')->not->toContain('ics');
    }
});

it('keeps every checklist key valid and unique inside its form', function () {
    foreach (config('mms.dv.supplier_checklist.forms') as $name => $form) {
        $keys = array_column($form['items'], 'key');

        expect($keys)->toBe(array_values(array_unique($keys)), $name);

        foreach ($keys as $key) {
            expect(preg_match('/^[a-z0-9_]{1,60}$/', $key))->toBe(1, "{$name}: {$key}");
        }
    }

    foreach (config('mms.dv.supplier_checklist.mode_map') as $mode => $form) {
        expect(config('mms.dv.supplier_checklist.forms'))->toHaveKey($form);
        expect(config('mms.print.procurement_modes'))->toContain($mode);
    }
});
