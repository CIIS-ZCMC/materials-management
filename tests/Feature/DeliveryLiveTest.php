<?php

use App\Enums\DeliveryStatus;
use App\Enums\IarSeriesType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\DeliveryItemService;
use App\Support\DeliveryAmounts;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 6.4: the remark on the amount of a delivery, and one person holding both the Encoder and the PO Reviewer jobs.
|   - "all_lines_entered" ticked + a value that differs from the typed Amount beyond the tolerance => a remark of 5 to 500
|     characters is REQUIRED (the server checks it, whatever the browser did); not ticked, or the value matches => not required;
|   - the remark is stored in deliveries.amount_remark, shown on the delivery page and audited in delivery_items_recorded;
|   - the typed Amount (amount_cents) is never changed.
| The live labels and the live amount check are browser-only (React) and are checked by hand (see "Step 6.4 checks").
| Helper names start with "dlive_" so they cannot clash with the helpers of the other delivery test files.
| Written without running PHP in the writing session: if the first run shows a small error in a test, paste it.
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    config(['mms.delivery.amount_tolerance_cents' => 0]);
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

// ---- helpers ---------------------------------------------------------------------------------------

/** @param  list<string>  $presets  job preset keys (a person may hold several jobs) */
function dlive_user(array $presets): User
{
    $user = User::factory()->create();
    $user->assignRole('MMS Staff');

    foreach ($presets as $preset) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

/** A verified PO with two lines, each 1,000 ordered at 10.00 (so 100 delivered is worth 1,000.00). @return array{0: PurchaseOrder, 1: PoItem, 2: PoItem} */
function dlive_po(): array
{
    $po = PurchaseOrder::factory()->create(['po_date' => '2026-01-05']);
    $po->forceFill(['status' => PurchaseOrderStatus::Verified])->save();

    $a = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 1000, 'unit_price' => '10.00']);
    $b = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 1000, 'unit_price' => '10.00']);

    return [$po->fresh(), $a, $b];
}

/** Records a delivery the normal way (POST /deliveries) as the given user. */
function dlive_record(User $user, PurchaseOrder $po): Delivery
{
    static $sequence = 5500;
    $sequence++;

    $year = (int) now()->setTimezone('Asia/Manila')->format('Y');
    $number = IarSeriesType::Regular->format($year, $sequence);

    test()->actingAs($user)->post('/deliveries', [
        'purchase_order_id' => $po->id,
        'invoice_no' => 'INV-'.$sequence,
        'iar_series' => 'regular',
        'iar_number' => $number,
        'fund_cluster' => '01',
        'amount' => '1000.00',
        'date_received' => now()->setTimezone('Asia/Manila')->toDateString(),
        'inspectors' => [['name' => 'Ana Inspector', 'position' => 'Pharmacist II']],
        'end_user' => ['name' => 'Cora Enduser', 'position' => 'Nurse IV'],
    ])->assertSessionHasNoErrors();

    return Delivery::query()->where('iar_number', $number)->firstOrFail();
}

/** A delivery with the typed Amount given in centavos, set to "Documents complete" (the gate itself is tested in DeliveryDocumentTest). */
function dlive_delivery(PurchaseOrder $po, int $amountCents = 100000): Delivery
{
    $delivery = dlive_record(dlive_user(['encoder']), $po);
    $delivery->forceFill(['status' => DeliveryStatus::Complete, 'amount_cents' => $amountCents])->save();

    return $delivery->fresh();
}

/** @param  array<string, mixed>  $payload */
function dlive_post(User $user, Delivery $delivery, array $payload)
{
    return test()->actingAs($user)->post("/deliveries/{$delivery->id}/items", $payload);
}

function dlive_line(PoItem $line, string|int $quantity): array
{
    return ['po_item_id' => $line->id, 'quantity' => (string) $quantity];
}

function dlive_entry(): Activity
{
    return Activity::query()->where('log_name', 'delivery')->where('event', 'delivery_items_recorded')->latest('id')->firstOrFail();
}

// ---- the remark rule -------------------------------------------------------------------------------

it('dlive_ does not ask for a remark while "all items" is not ticked, even when the value differs', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000); // typed Amount 1,000.00; 500 x 10.00 = 5,000.00

    dlive_post(dlive_user(['po-reviewer']), $delivery, ['lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();

    expect($delivery->fresh()->amount_remark)->toBeNull()
        ->and(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(1);
});

it('dlive_ refuses a missing remark on the server when all items are ticked and the value differs, and saves nothing', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000);

    dlive_post(dlive_user(['po-reviewer']), $delivery, ['all_lines_entered' => true, 'lines' => [dlive_line($a, 500)]])
        ->assertSessionHasErrors(['amount_remark' => DeliveryAmounts::remarkRequiredMessage(100000, 500000)]);

    expect(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(0)
        ->and($delivery->fresh()->amount_remark)->toBeNull();
});

it('dlive_ refuses the missing remark in the service itself, not only in the form', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    expect(fn () => app(DeliveryItemService::class)->record($delivery, [dlive_line($a, 500)], $reviewer, true, null))
        ->toThrow(ValidationException::class);

    expect(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(0);
});

it('dlive_ refuses a remark that is too short or too long', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'abcd', 'lines' => [dlive_line($a, 500)]])
        ->assertSessionHasErrors('amount_remark');

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => str_repeat('x', 501), 'lines' => [dlive_line($a, 500)]])
        ->assertSessionHasErrors('amount_remark');

    expect(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(0);
});

it('dlive_ saves with a valid remark, stores it, and never changes the typed Amount', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000);

    dlive_post(dlive_user(['po-reviewer']), $delivery, [
        'all_lines_entered' => true,
        'amount_remark' => '  Invoice shows only the first batch  ',
        'lines' => [dlive_line($a, 500)],
    ])->assertSessionHasNoErrors();

    $fresh = $delivery->fresh();

    expect($fresh->amount_remark)->toBe('Invoice shows only the first batch')
        ->and($fresh->amount_cents)->toBe(100000)
        ->and(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(1);
});

it('dlive_ does not ask for a remark when the value matches the typed Amount, and an unneeded remark is ignored', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 500000); // 500 x 10.00 = 5,000.00 exactly

    dlive_post(dlive_user(['po-reviewer']), $delivery, [
        'all_lines_entered' => true,
        'amount_remark' => 'Not needed here',
        'lines' => [dlive_line($a, 500)],
    ])->assertSessionHasNoErrors();

    expect($delivery->fresh()->amount_remark)->toBeNull();
});

it('dlive_ follows the tolerance: inside it no remark, beyond it a remark (tolerance 0 and a positive tolerance)', function () {
    [$po, $a] = dlive_po();
    $reviewer = dlive_user(['po-reviewer']);

    // Tolerance 0: a difference of 50 centavos already needs a remark.
    $exact = dlive_delivery($po, 500050);
    dlive_post($reviewer, $exact, ['all_lines_entered' => true, 'lines' => [dlive_line($a, 500)]])->assertSessionHasErrors('amount_remark');

    // Tolerance 100 centavos: 50 is inside, 150 is beyond.
    config(['mms.delivery.amount_tolerance_cents' => 100]);

    dlive_post($reviewer, $exact, ['all_lines_entered' => true, 'lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();
    expect($exact->fresh()->amount_remark)->toBeNull();

    [$po2, $a2] = dlive_po();
    $beyond = dlive_delivery($po2, 500150);
    dlive_post($reviewer, $beyond, ['all_lines_entered' => true, 'lines' => [dlive_line($a2, 500)]])->assertSessionHasErrors('amount_remark');
});

it('dlive_ counts the rows already entered on the IAR together with the new lines', function () {
    [$po, $a, $b] = dlive_po();
    $delivery = dlive_delivery($po, 600000); // 500 + 100 at 10.00 = 6,000.00
    $reviewer = dlive_user(['po-reviewer']);

    // First save, not ticked: 5,000.00 against 6,000.00 is only a difference, nothing is asked.
    dlive_post($reviewer, $delivery, ['lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();

    // Second save, ticked: 5,000.00 + 1,000.00 = 6,000.00 matches, so no remark is needed.
    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'lines' => [dlive_line($b, 100)]])->assertSessionHasNoErrors();

    expect($delivery->fresh()->amount_remark)->toBeNull();
});

// ---- replace, keep, clear, remark alone ------------------------------------------------------------

it('dlive_ replaces the remark on a later save and keeps the old one in the audit entry', function () {
    [$po, $a, $b] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'First remark', 'lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();
    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'Second remark', 'lines' => [dlive_line($b, 100)]])->assertSessionHasNoErrors();

    $entry = dlive_entry();

    expect($delivery->fresh()->amount_remark)->toBe('Second remark')
        ->and($entry->properties['new']['amount_remark'])->toBe('Second remark')
        ->and($entry->properties['old']['amount_remark'])->toBe('First remark');
});

it('dlive_ leaves the stored remark alone when "all items" is not ticked', function () {
    [$po, $a, $b] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'First remark', 'lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();
    dlive_post($reviewer, $delivery, ['amount_remark' => 'Ignored remark', 'lines' => [dlive_line($b, 100)]])->assertSessionHasNoErrors();

    expect($delivery->fresh()->amount_remark)->toBe('First remark');
});

it('dlive_ clears the remark when a ticked save makes the value match, and the audit entry keeps the old text', function () {
    [$po, $a, $b] = dlive_po();
    $delivery = dlive_delivery($po, 600000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'Second line still to come', 'lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();
    expect($delivery->fresh()->amount_remark)->toBe('Second line still to come');

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'lines' => [dlive_line($b, 100)]])->assertSessionHasNoErrors();

    expect($delivery->fresh()->amount_remark)->toBeNull()
        ->and(dlive_entry()->properties['old']['amount_remark'])->toBe('Second line still to come');
});

it('dlive_ saves a remark alone for lines entered earlier, and refuses a save with nothing in it', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();

    // Not ticked and no lines: the old rule still holds.
    dlive_post($reviewer, $delivery, ['lines' => []])->assertSessionHasErrors('lines');

    // Ticked, no lines, no remark: the remark is required (the value still differs).
    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'lines' => []])->assertSessionHasErrors('amount_remark');

    // Ticked, no lines, with a remark: only the remark is saved.
    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'Invoice includes the freight charge', 'lines' => []])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Amount remark saved.');

    expect($delivery->fresh()->amount_remark)->toBe('Invoice includes the freight charge')
        ->and(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(1);

    // Ticked, no lines, and the value matches: nothing to save.
    [$po2, $a2] = dlive_po();
    $matching = dlive_delivery($po2, 500000);
    dlive_post($reviewer, $matching, ['lines' => [dlive_line($a2, 500)]])->assertSessionHasNoErrors();
    dlive_post($reviewer, $matching, ['all_lines_entered' => true, 'lines' => []])->assertSessionHasErrors('lines');
});

// ---- where it shows --------------------------------------------------------------------------------

it('dlive_ shows the remark on the delivery page and writes it into the audit entry of the save', function () {
    [$po, $a] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['all_lines_entered' => true, 'amount_remark' => 'Supplier billed the first batch only', 'lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();

    $this->actingAs($reviewer)->get("/deliveries/{$delivery->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('deliveries/show')
            ->where('items.amount_check.state', 'differs')
            ->where('items.amount_check.remark', 'Supplier billed the first batch only'));

    $entry = dlive_entry();

    expect($entry->properties['new']['amount_remark'])->toBe('Supplier billed the first batch only')
        ->and($entry->properties['new']['delivered_items'])->toContain($a->description)
        ->and($entry->properties['amount_difference'])->toContain('lower')
        ->and(Activity::query()->where('log_name', 'delivery')->where('event', 'delivery_items_recorded')->count())->toBe(1);
});

it('dlive_ gives the quantity page what it needs for the live check', function () {
    [$po, $a, $b] = dlive_po();
    $delivery = dlive_delivery($po, 100000);
    $reviewer = dlive_user(['po-reviewer']);

    dlive_post($reviewer, $delivery, ['lines' => [dlive_line($a, 500)]])->assertSessionHasNoErrors();

    $this->actingAs($reviewer)->get("/deliveries/{$delivery->id}/items/create")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('deliveries/items/create')
            ->where('sheet.amount.typed_cents', 100000)
            ->where('sheet.amount.entered_value_cents', 500000)
            ->where('sheet.amount.tolerance_cents', 0)
            ->where('sheet.amount.remark', null)
            ->where('sheet.lines.0.unit_price_cents', 1000)
            ->where('sheet.lines.1.unit_price_cents', 1000));
});

// ---- one person, two jobs --------------------------------------------------------------------------

it('dlive_ lets one account holding both jobs record a delivery and then enter its quantities, once the documents are complete', function () {
    [$po, $a] = dlive_po();
    $both = dlive_user(['encoder', 'po-reviewer']);

    expect($both->can('delivery.encode'))->toBeTrue()->and($both->can('delivery.update-items'))->toBeTrue();

    $delivery = dlive_record($both, $po);

    // The order of the work does not change: no quantities before "Documents complete".
    dlive_post($both, $delivery, ['lines' => [dlive_line($a, 10)]])->assertForbidden();

    $delivery->forceFill(['status' => DeliveryStatus::Complete])->save();

    dlive_post($both, $delivery, ['lines' => [dlive_line($a, 10)]])->assertSessionHasNoErrors();

    expect(DeliveryItem::query()->where('delivery_id', $delivery->id)->count())->toBe(1);
});
