<?php

use App\Enums\DeliveryStatus;
use App\Enums\IarSeriesType;
use App\Enums\PropertyBand;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PaymentReview;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PurchaseOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use App\Models\PoChecklistItem;
use App\Support\NextStepRule;

/*
| Step 4.8b: the supplier papers checklist of a PO. Helper names start with "pochk_".
| Step 4.8c: the PO list is now the Procurement checklist, so the first paper is "purchase_order"; the payment review
| line it fills (through maps_to) is still "po_conformed".
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function pochk_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function pochk_processor(): User
{
    return pochk_user('MMS Staff', 'dv-processor');
}

function pochk_head(): User
{
    return pochk_user('MMS Head');
}

function pochk_today(): string
{
    return now()->setTimezone('Asia/Manila')->toDateString();
}

/** A verified PO with one PO line per number given (the quantity ordered). @param  list<int>  $ordered */
function pochk_po(array $ordered = [10]): array
{
    $po = PurchaseOrder::factory()->create(['po_date' => '2026-01-05']);
    $po->forceFill(['status' => PurchaseOrderStatus::Verified])->save();

    $lines = array_map(fn (int $quantity) => PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => $quantity]), $ordered);

    return [$po->fresh(), $lines];
}

/** A delivery recorded the normal way, then set to "Documents complete" (or left "For uploading"). */
function pochk_delivery(PurchaseOrder $po, bool $complete = true): Delivery
{
    static $sequence = 7000;
    $sequence++;

    $year = (int) now()->setTimezone('Asia/Manila')->format('Y');
    $number = IarSeriesType::Regular->format($year, $sequence);
    $encoder = pochk_user('MMS Staff', 'encoder');

    test()->actingAs($encoder)->post('/deliveries', [
        'purchase_order_id' => $po->id,
        'invoice_no' => 'INV-'.$sequence,
        'iar_series' => 'regular',
        'iar_number' => $number,
        'fund_cluster' => '01',
        'amount' => '1000.00',
        'date_received' => pochk_today(),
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
function pochk_line(Delivery $delivery, PoItem $line, string $quantity = '10.000', bool $decided = true): DeliveryItem
{
    $item = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => $quantity]);

    if ($decided) {
        pochk_decide($item);
    }

    return $item;
}

function pochk_decide(DeliveryItem $item): PropertyDecision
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
function pochk_procurement(): User
{
    return pochk_user('Procurement');
}

function pochk_reviewer(): User
{
    return pochk_user('MMS Staff', 'po-reviewer');
}

function pochk_status(string $status): PurchaseOrder
{
    return PurchaseOrder::factory()->create(['status' => $status]);
}

function pochk_save(User $user, PurchaseOrder $po, string $state, string $key = 'purchase_order', ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/checklist", ['items' => [['key' => $key, 'state' => $state, 'note' => $state === 'missing' ? 'See comment' : null]], 'reason' => $reason]);
}

function pochk_row(PurchaseOrder $po): PoChecklistItem
{
    return PoChecklistItem::query()->where('purchase_order_id', $po->id)->where('item_key', 'purchase_order')->firstOrFail();
}

it('lets Procurement mark a draft and the Reviewer correct it, keeping both', function () {
    $po = pochk_status('draft');
    pochk_save(pochk_procurement(), $po, 'ok')->assertSessionHasNoErrors();

    $po->forceFill(['status' => PurchaseOrderStatus::Uploaded])->save();
    pochk_save(pochk_reviewer(), $po, 'missing')->assertSessionHasNoErrors();

    $row = pochk_row($po);
    expect($row->state)->toBe('ok')->and($row->review_state)->toBe('missing')->and($row->finalState())->toBe('missing');
});

it('counts the latest change: a new mark by Procurement clears the correction of the Reviewer', function () {
    $po = pochk_status('uploaded');
    pochk_save(pochk_reviewer(), $po, 'missing')->assertSessionHasNoErrors();
    $po->forceFill(['status' => PurchaseOrderStatus::Escalated])->save();
    pochk_save(pochk_procurement(), $po, 'ok')->assertSessionHasNoErrors();

    $row = pochk_row($po);
    expect($row->finalState())->toBe('ok')->and($row->review_state)->toBeNull()->and($row->reviewed_by)->not->toBeNull();
});

it('needs a reason after the PO is verified', function () {
    $po = pochk_status('verified');
    pochk_save(pochk_procurement(), $po, 'ok')->assertSessionHasErrors('reason');
    pochk_save(pochk_procurement(), $po, 'ok', reason: 'The paper arrived late')->assertSessionHasNoErrors();

    expect(Activity::query()->where('event', 'po_checklist_saved')->count())->toBe(1);
});

it('refuses people without the permission, a closed PO and an unknown item', function () {
    $po = pochk_status('uploaded');
    pochk_save(pochk_user('Finance'), $po, 'ok')->assertForbidden();
    pochk_save(pochk_reviewer(), $po, 'ok', 'not_an_item')->assertSessionHasErrors('items.0.key');

    $po->forceFill(['closed_at' => now()])->save();
    pochk_save(pochk_reviewer(), $po, 'ok')->assertForbidden();
    expect(PoChecklistItem::query()->count())->toBe(0);
});

it('sends the panel to the PO page', function () {
    $po = pochk_status('draft');

    $this->actingAs(pochk_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.checklist.side', 'procurement')
        ->where('purchaseOrder.checklist.required_marked', 0)
        ->where('purchaseOrder.checklist.form.fallback', true));
});

it('only mentions an unfinished checklist in the next step', function () {
    $facts = ['can_submit' => true, 'is_uploader' => true, 'has_documents' => true];

    expect(NextStepRule::resolve('draft', $facts)['key'])->toBe('submit')
        ->and(NextStepRule::resolve('draft', $facts + ['checklist_left' => 3])['message'])->toContain('3 required not marked')
        ->and(NextStepRule::resolve('uploaded', ['can_verify' => true, 'checklist_updated' => 1])['message'])->toContain('checklist changed');
});

it('starts a payment review from the PO checklist and needs a reason to change it', function () {
    [$po, [$line]] = pochk_po([10]);
    pochk_save(pochk_procurement(), $po, 'ok', reason: 'Recorded after verification')->assertSessionHasNoErrors();
    $delivery = pochk_delivery($po);
    pochk_line($delivery, $line);

    $processor = pochk_user('MMS Staff', 'dv-processor');
    $this->actingAs($processor)->post('/payment-reviews', ['purchase_order_id' => $po->id, 'delivery_ids' => [$delivery->id]])->assertSessionHasNoErrors();
    $review = PaymentReview::query()->latest('id')->firstOrFail();

    expect($review->checklist()->where('item_key', 'po_conformed')->value('state'))->toBe('ok');

    $url = "/payment-reviews/{$review->id}/checklist";
    $items = [['key' => 'po_conformed', 'state' => 'missing']];
    $this->actingAs($processor)->put($url, ['items' => $items])->assertSessionHasErrors('reason');
    $this->actingAs($processor)->put($url, ['items' => $items, 'reason' => 'The copy is unsigned'])->assertSessionHasNoErrors();

    // The PO keeps its own mark.
    expect(pochk_row($po)->finalState())->toBe('ok');
});

it('keeps the reason of a change made after Verified and sends it with the panel', function () {
    $po = pochk_status('verified');
    pochk_save(pochk_procurement(), $po, 'ok', reason: 'The supplier sent it late')->assertSessionHasNoErrors();

    expect(pochk_row($po)->last_reason)->toBe('The supplier sent it late');

    $this->actingAs(pochk_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.checklist.items.0.reason', 'The supplier sent it late'));
});

it('keeps no reason for a change made before Verified', function () {
    $po = pochk_status('draft');
    pochk_save(pochk_procurement(), $po, 'ok')->assertSessionHasNoErrors();

    expect(pochk_row($po)->last_reason)->toBeNull();
});
