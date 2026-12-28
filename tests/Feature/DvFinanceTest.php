<?php

use App\Enums\DeliveryStatus;
use App\Enums\DvStatus;
use App\Enums\IarSeriesType;
use App\Enums\PropertyBand;
use App\Enums\PurchaseOrderStatus;
use App\Events\DvReturned;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DisbursementVoucher;
use App\Models\DvHandover;
use App\Models\DvTransmittal;
use App\Models\PaymentReview;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\DisbursementVoucherService;
use App\Services\DvNumberService;
use App\Support\DeliveryPaymentState;
use App\Support\PaymentReadinessRule;
use App\Support\PoClosingRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 7.3a: handover, Finance receipt, disbursement, return, reopen, and the PO closing rule (PHASE-7-PLAN D10, D11, D13).
| Step 7.3b (end of this file): the PO "Payments" tab, the progress-bar facts, the next-step banner and the DV dashboard widgets.
| Helper names start with "dvfin_" (the DV setup of DisbursementVoucherTest is copied so this file runs alone).
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

// ---- helpers (copied from DisbursementVoucherTest, renamed) ----

function dvfin_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function dvfin_processor(): User
{
    return dvfin_user('MMS Staff', 'dv-processor');
}

function dvfin_today(): string
{
    return now()->setTimezone('Asia/Manila')->toDateString();
}

/** A ready review: one complete delivery (Amount 1,000.00), a decided quantity, every checklist item marked OK. */
function dvfin_ready(): array
{
    static $sequence = 9700;
    $sequence++;

    $po = PurchaseOrder::factory()->create(['po_date' => '2026-01-05']);
    $po->forceFill(['status' => PurchaseOrderStatus::Verified])->save();
    $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);

    $year = (int) now()->setTimezone('Asia/Manila')->format('Y');
    $number = IarSeriesType::Regular->format($year, $sequence);

    test()->actingAs(dvfin_user('MMS Staff', 'encoder'))->post('/deliveries', [
        'purchase_order_id' => $po->id,
        'invoice_no' => 'INV-'.$sequence,
        'iar_series' => 'regular',
        'iar_number' => $number,
        'fund_cluster' => '01',
        'amount' => '1000.00',
        'date_received' => dvfin_today(),
        'inspectors' => [['name' => 'Ana Inspector', 'position' => 'Pharmacist II']],
        'end_user' => ['name' => 'Cora Enduser', 'position' => 'Nurse IV'],
    ])->assertSessionHasNoErrors();

    $delivery = Delivery::query()->where('iar_number', $number)->firstOrFail();
    $delivery->forceFill(['status' => DeliveryStatus::Complete])->save();

    $item = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => '10.000']);
    PropertyDecision::query()->forceCreate([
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

    $processor = dvfin_processor();
    test()->actingAs($processor)->post('/payment-reviews', ['purchase_order_id' => $po->id, 'delivery_ids' => [$delivery->id]])->assertSessionHasNoErrors();
    $review = PaymentReview::query()->latest('id')->firstOrFail();

    $keys = array_map(fn (array $i) => ['key' => $i['key'], 'state' => 'ok'], PaymentReadinessRule::checklistFor($review->fresh())['items']);
    test()->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => $keys])->assertSessionHasNoErrors();

    return [$po->fresh(), $delivery->fresh(), $review->fresh(), $processor];
}

/** The payload of "Generate DV" (the next free number unless overridden). */
function dvfin_payload(array $override = []): array
{
    return array_merge([
        'tax_type' => 'vat_reg',
        'supply_type' => 'medical_supplies',
        'with_retention' => false,
        'dv_number' => app(DvNumberService::class)->suggest()['number'],
        'dv_date' => dvfin_today(),
        'fund_cluster' => '01',
    ], $override);
}

function dvfin_generate(User $user, PaymentReview $review, array $override = [])
{
    return test()->actingAs($user)->post("/payment-reviews/{$review->id}/dv", dvfin_payload($override));
}

/** A ready review with a generated DV. @return array{0: DisbursementVoucher, 1: PaymentReview, 2: Delivery, 3: User} */
function dvfin_made(array $override = []): array
{
    [, $delivery, $review, $processor] = dvfin_ready();
    dvfin_generate($processor, $review, $override)->assertSessionHasNoErrors();

    return [DisbursementVoucher::query()->latest('id')->firstOrFail(), $review->fresh(), $delivery->fresh(), $processor];
}

/** The payload of an edit, built from the saved DV, with changes. @param  array<string, mixed>  $change */
function dvfin_edit_payload(DisbursementVoucher $dv, array $change = []): array
{
    $dv->load('deductions');

    return array_merge([
        'dv_date' => $dv->dv_date->toDateString(),
        'fund_cluster' => $dv->fund_cluster,
        'mode_of_payment' => $dv->mode_of_payment,
        'mode_other' => $dv->mode_other,
        'payee_name' => $dv->payee_name,
        'payee_address' => $dv->payee_address,
        'payee_tin' => $dv->payee_tin,
        'ors_burs_no' => $dv->ors_burs_no,
        'responsibility_center' => $dv->responsibility_center,
        'mfo_pap' => $dv->mfo_pap,
        'particulars' => $dv->particulars,
        'remarks' => $dv->remarks,
        'tax_type' => $dv->tax_type,
        'supply_type' => $dv->supply_type,
        'gross' => number_format($dv->gross_cents / 100, 2, '.', ''),
        'deductions' => $dv->deductions->map(fn ($d) => ['kind' => $d->kind, 'label' => $d->label, 'amount' => number_format($d->amount_cents / 100, 2, '.', '')])->all(),
    ], $change);
}



/** A DV that was generated, printed and sent: status For Finance Processing. @return array{0: DisbursementVoucher, 1: PurchaseOrder, 2: Delivery, 3: User} */
function dvfin_sent(): array
{
    [$dv, , $delivery, $processor] = dvfin_made();
    test()->actingAs($processor)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    test()->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();

    return [$dv->fresh(), $delivery->purchaseOrder()->firstOrFail(), $delivery, $processor];
}

function dvfin_received(): array
{
    [$dv, $po, $delivery, $processor] = dvfin_sent();
    test()->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/receive")->assertSessionHasNoErrors();

    return [$dv->fresh(), $po, $delivery, $processor];
}

function dvfin_pay(array $override = []): array
{
    return array_merge(['check_ada_no' => 'ADA-2026-0042', 'payment_date' => dvfin_today(), 'bank_name_account' => 'Land Bank 0012-3456-78'], $override);
}

function dvfin_handover(array $override = []): array
{
    return array_merge(['handed_at' => now()->subMinute()->format('Y-m-d\TH:i'), 'received_by_name' => 'Rosa Cashier', 'remarks' => 'Complete set', 'proof_kind' => 'scan'], $override);
}

// ---- handover (D10) -------------------------------------------------------------------------------------

it('lets the Messenger record a handover without changing the DV status', function () {
    [$dv] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');

    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover())->assertSessionHasNoErrors();

    $row = DvHandover::query()->firstOrFail();
    expect($row->received_by_name)->toBe('Rosa Cashier')->and($row->recorded_by)->toBe($messenger->id)->and($row->proof_path)->toBeNull()
        ->and($dv->fresh()->status)->toBe(DvStatus::ForFinanceProcessing)
        ->and(Activity::query()->where('event', 'dv_handover_recorded')->count())->toBe(1);
});

it('stores the signed copy on the private disk and streams it back to people who may see the DV', function () {
    [$dv] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');
    $file = UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover() + ['proof' => $file])->assertSessionHasNoErrors();

    $row = DvHandover::query()->firstOrFail();
    expect($row->proof_kind)->toBe('scan');
    Storage::disk('local')->assertExists($row->proof_path);

    $this->actingAs($messenger)->get("/dv-finance/handovers/{$row->id}/proof")->assertOk();
    $this->actingAs(dvfin_user('MMS Staff', 'encoder'))->get("/dv-finance/handovers/{$row->id}/proof")->assertForbidden();
});

it('refuses a photo while the switch is off and accepts it when the DPU switch is on', function () {
    [$dv] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');
    $photo = fn () => UploadedFile::fake()->createWithContent('proof.jpg', "\xFF\xD8\xFF\xE0".str_repeat('x', 200));
    config(['mms.dv.handover.photo_enabled' => false]); // do not depend on MMS_DV_HANDOVER_PHOTO in .env

    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover(['proof_kind' => 'photo']) + ['proof' => $photo()])->assertSessionHasErrors('proof');
    expect(DvHandover::query()->count())->toBe(0);

    config(['mms.dv.handover.photo_enabled' => true]);
    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover(['proof_kind' => 'photo']) + ['proof' => $photo()])->assertSessionHasNoErrors();
    expect(DvHandover::query()->firstOrFail()->proof_kind)->toBe('photo');
});

it('refuses a proof that is not a PDF, JPG or PNG even when it is named .pdf', function () {
    [$dv] = dvfin_sent();

    $this->actingAs(dvfin_user('MMS Staff', 'messenger'))->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover() + ['proof' => UploadedFile::fake()->createWithContent('fake.pdf', 'just text')])
        ->assertSessionHasErrors('proof');
    expect(DvHandover::query()->count())->toBe(0);
});

it('lets only the Messenger record a handover, and only for a DV that is for Finance processing', function () {
    [$dv, , , $processor] = dvfin_sent();

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover())->assertForbidden();
    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover())->assertForbidden();

    [$draft] = dvfin_made();
    $this->actingAs(dvfin_user('MMS Staff', 'messenger'))->post("/dv-finance/vouchers/{$draft->id}/handover", dvfin_handover())->assertForbidden();
});

it('needs a name for the person at Finance and refuses a handover in the future', function () {
    [$dv] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');

    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover(['received_by_name' => '']))->assertSessionHasErrors('received_by_name');
    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover(['handed_at' => now()->addDay()->format('Y-m-d\TH:i')]))->assertSessionHasErrors('handed_at');
});

// ---- Finance receives, the Cashier disburses (D11) ---------------------------------------------------

it('lets Finance confirm receipt, once', function () {
    [$dv] = dvfin_sent();
    $finance = dvfin_user('Finance');

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/receive")->assertSessionHasNoErrors();

    $dv->refresh();
    expect($dv->status)->toBe(DvStatus::ReceivedByFinance)->and($dv->received_by)->toBe($finance->id)->and($dv->received_by_finance_at)->not->toBeNull();

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/receive")->assertForbidden();
    expect(Activity::query()->where('event', 'dv_received_by_finance')->count())->toBe(1);
});

it('refuses receipt to anyone but Finance, and payment before receipt', function () {
    [$dv, , , $processor] = dvfin_sent();

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/receive")->assertForbidden();
    $this->actingAs(dvfin_user('MMS Staff', 'messenger'))->post("/dv-finance/vouchers/{$dv->id}/receive")->assertForbidden();
    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertForbidden();
});

it('needs the required payment fields before a payment is marked disbursed', function () {
    [$dv] = dvfin_received();
    $finance = dvfin_user('Finance');

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/disburse", [])->assertSessionHasErrors(['check_ada_no', 'payment_date', 'bank_name_account']);
    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay(['check_ada_no' => '']))->assertSessionHasErrors('check_ada_no');

    expect($dv->fresh()->status)->toBe(DvStatus::ReceivedByFinance);
});

it('marks the payment disbursed with its data and closes a fully delivered PO', function () {
    [$dv, $po] = dvfin_received();
    expect($po->fresh()->closed_at)->toBeNull();

    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay(['or_no' => 'OR-77', 'jev_no' => 'JEV-9']))->assertSessionHasNoErrors();

    $dv->refresh();
    expect($dv->status)->toBe(DvStatus::PaymentDisbursed)
        ->and($dv->check_ada_no)->toBe('ADA-2026-0042')
        ->and($dv->or_no)->toBe('OR-77')
        ->and($dv->jev_no)->toBe('JEV-9')
        ->and($dv->disbursed_at)->not->toBeNull()
        ->and($po->fresh()->closed_at)->not->toBeNull()
        ->and(Activity::query()->where('event', 'po_closed')->count())->toBe(1);

    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertForbidden();
});

it('keeps a PO open while it is not fully delivered, even when the delivery is paid', function () {
    [$dv, $po] = dvfin_received();
    PoItem::query()->where('purchase_order_id', $po->id)->update(['quantity_ordered' => 20]);

    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertSessionHasNoErrors();

    expect($po->fresh()->closed_at)->toBeNull();
});

it('keeps a PO open while one delivery with quantities is not on a disbursed DV', function () {
    [$dv, $po, $delivery] = dvfin_received();
    // A second delivery with quantity that has no DV yet.
    $other = Delivery::factory()->create(['purchase_order_id' => $po->id]);
    DeliveryItem::factory()->create(['delivery_id' => $other->id, 'po_item_id' => PoItem::query()->where('purchase_order_id', $po->id)->value('id'), 'quantity' => '1.000']);

    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertSessionHasNoErrors();

    expect($po->fresh()->closed_at)->toBeNull();
});

// ---- return and reopen --------------------------------------------------------------------------------

it('needs remarks to return a DV, and only Finance may return a DV it received', function () {
    Event::fake([DvReturned::class]);
    [$dv, , , $processor] = dvfin_received();
    $finance = dvfin_user('Finance');

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'no'])->assertSessionHasErrors('reason');
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertForbidden();

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();

    $dv->refresh();
    expect($dv->status)->toBe(DvStatus::Returned)->and($dv->return_reason)->toBe('Wrong bank details')->and($dv->returned_by)->toBe($finance->id);
    Event::assertDispatched(DvReturned::class, fn ($e) => $e->voucher->is($dv) && $e->reason === 'Wrong bank details');
});

it('lets the DV Processor reopen a returned DV, print it again, and send it again with the remark RETURN', function () {
    [$dv, , , $processor] = dvfin_received();
    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();

    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/reopen")->assertForbidden();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/reopen")->assertSessionHasNoErrors();

    $dv->refresh();
    expect($dv->status)->toBe(DvStatus::Draft)->and($dv->printed_at)->toBeNull();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/send")->assertForbidden(); // not printed again yet

    $this->travelTo(now()->addDay());
    $this->actingAs($processor)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();

    $dv->refresh();
    expect($dv->status)->toBe(DvStatus::ForFinanceProcessing)->and($dv->return_reason)->toBeNull()->and($dv->received_by_finance_at)->toBeNull();
    $later = DvTransmittal::query()->orderByDesc('id')->firstOrFail();
    expect($later->vouchers()->firstOrFail()->pivot->remarks)->toBe('RETURN');
});

it('does not close the PO for a returned DV', function () {
    [$dv, $po] = dvfin_received();
    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();

    expect($po->fresh()->closed_at)->toBeNull();
});

// ---- syncClosed (D13) -----------------------------------------------------------------------------------

it('closes a cancelled PO with nothing delivered at once, and clears closed_at when the rule stops holding', function () {
    $cancelled = PurchaseOrder::factory()->create();
    $cancelled->forceFill(['status' => PurchaseOrderStatus::Cancelled])->save();

    expect(PoClosingRule::sync($cancelled))->toBeTrue()->and($cancelled->fresh()->closed_at)->not->toBeNull();

    $open = PurchaseOrder::factory()->create();
    $open->forceFill(['status' => PurchaseOrderStatus::Verified, 'closed_at' => now()])->save();

    expect(PoClosingRule::sync($open))->toBeFalse()->and($open->fresh()->closed_at)->toBeNull();
});

it('writes closed_at nowhere else in the application', function () {
    $offenders = collect(File::allFiles(app_path()))
        ->filter(fn ($f) => $f->getExtension() === 'php' && $f->getFilename() !== 'PoClosingRule.php')
        ->filter(fn ($f) => preg_match("/closed_at'\s*=>\s*(now\(|null)/", $f->getContents()) === 1)
        ->map(fn ($f) => $f->getFilename())->values()->all();

    expect($offenders)->toBe([]);
});

// ---- the DV page -----------------------------------------------------------------------------------------

it('lets the Messenger and Finance open the DV with only their own buttons', function () {
    [$dv] = dvfin_sent();

    $this->actingAs(dvfin_user('MMS Staff', 'messenger'))->get("/dv-finance/vouchers/{$dv->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('voucher.can.handover', true)->where('voucher.can.receive', false)->where('voucher.can.edit', false));

    $this->actingAs(dvfin_user('Finance'))->get("/dv-finance/vouchers/{$dv->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('voucher.can.receive', true)->where('voucher.can.handover', false)->where('voucher.can.void', false));
});

it('sends Messenger and Finance from the DV and Finance menu item to the DV list, and keeps the review queue for the DV Processor', function () {
    [$dv] = dvfin_sent();

    $this->actingAs(dvfin_user('Finance'))->get('/dv-finance')->assertRedirect(route('dv-finance.vouchers.index'));
    $this->actingAs(dvfin_user('MMS Staff', 'messenger'))->get('/dv-finance')
        ->assertRedirect(route('dv-finance.vouchers.index', ['status' => 'for_finance_processing']));
    $this->actingAs(dvfin_processor())->get('/dv-finance')->assertOk();

    $this->actingAs(dvfin_user('Finance'))->get('/dv-finance/vouchers')->assertOk()
        ->assertInertia(fn ($page) => $page->where('vouchers.data.0.id', $dv->id));
});

it('hides the Payment reviews tab from Messenger and Finance and shows it to the DV Processor', function () {
    dvfin_sent();

    foreach (['/dv-finance/vouchers', '/dv-finance/transmittals'] as $url) {
        $this->actingAs(dvfin_user('Finance'))->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('can_reviews', false));
        $this->actingAs(dvfin_user('MMS Staff', 'messenger'))->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('can_reviews', false));
        $this->actingAs(dvfin_processor())->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('can_reviews', true));
    }
});

// ---- step 7.3b: the PO "Payments" tab -------------------------------------------------------------------

it('sends the Payments tab data only to people who may read DVs', function () {
    [$dv, $po, , $processor] = dvfin_sent();

    foreach ([$processor, dvfin_user('MMS Staff', 'messenger'), dvfin_user('Finance')] as $user) {
        $this->actingAs($user)->get("/purchase-orders/{$po->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->has('purchaseOrder.dv_payments.vouchers', 1)->where('purchaseOrder.dv_payments.vouchers.0.number', $dv->number()));
    }

    // an Encoder may open the PO but not the DVs: no data, so the page draws no tab
    $this->actingAs(dvfin_user('MMS Staff', 'encoder'))->get("/purchase-orders/{$po->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('purchaseOrder.dv_payments', null));
});

it('follows a DV from "for Finance" to paid on the Payments tab, with a paid mark per delivery', function () {
    [$dv, $po] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');
    $finance = dvfin_user('Finance');

    $this->actingAs($finance)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.dv_payments.vouchers.0.status.value', 'for_finance_processing')
        ->where('purchaseOrder.dv_payments.vouchers.0.finance.received', null)
        ->has('purchaseOrder.dv_payments.deliveries', 1)
        ->where('purchaseOrder.dv_payments.deliveries.0.state', 'on_dv')
        ->where('purchaseOrder.dv_payments.deliveries.0.dv.number', $dv->number()));

    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover())->assertSessionHasNoErrors();
    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/receive")->assertSessionHasNoErrors();

    $this->actingAs($finance)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.dv_payments.vouchers.0.status.value', 'received_by_finance')
        ->has('purchaseOrder.dv_payments.vouchers.0.finance.handovers', 1)
        ->where('purchaseOrder.dv_payments.vouchers.0.finance.handovers.0.received_by_name', 'Rosa Cashier')
        ->where('purchaseOrder.dv_payments.vouchers.0.finance.received.by', $finance->name)
        ->where('purchaseOrder.dv_payments.deliveries.0.state', 'on_dv'));

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertSessionHasNoErrors();

    $this->actingAs($finance)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.dv_payments.vouchers.0.status.value', 'payment_disbursed')
        ->where('purchaseOrder.dv_payments.vouchers.0.finance.payment.check_ada_no', 'ADA-2026-0042')
        ->where('purchaseOrder.dv_payments.deliveries.0.state', 'paid'));
});

it('shows Finance\'s return reason on the tab, and keeps it as history after the reopen', function () {
    [$dv, $po, , $processor] = dvfin_received();
    $finance = dvfin_user('Finance');
    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();

    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.dv_payments.vouchers.0.status.value', 'returned')
        ->where('purchaseOrder.dv_payments.vouchers.0.finance.returned.reason', 'Wrong bank details')
        ->where('purchaseOrder.dv_payments.deliveries.0.state', 'on_dv'));

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/reopen")->assertSessionHasNoErrors();

    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.dv_payments.vouchers.0.status.value', 'draft')
        ->where('purchaseOrder.dv_payments.vouchers.0.finance.returned.reason', 'Wrong bank details'));
});

it('lists a voided DV last and frees its delivery (no DV yet)', function () {
    [$dv, , $delivery, $processor] = dvfin_made();
    $po = $delivery->purchaseOrder()->firstOrFail();

    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page->where('purchaseOrder.dv_payments.deliveries.0.state', 'on_dv'));

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Wrong payee entered'])->assertSessionHasNoErrors();

    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.dv_payments.vouchers.0.status.value', 'voided')
        ->where('purchaseOrder.dv_payments.vouchers.0.void.reason', 'Wrong payee entered')
        ->where('purchaseOrder.dv_payments.deliveries.0.state', 'no_dv')
        ->where('purchaseOrder.dv_payments.deliveries.0.dv', null)
        ->where('purchaseOrder.journey.dv', null));
});

it('marks a delivery as no DV yet while no DV exists', function () {
    [$po, , , $processor] = (function () {
        [$po, $delivery, $review, $processor] = dvfin_ready();

        return [$po, $delivery, $review, $processor];
    })();

    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->has('purchaseOrder.dv_payments.vouchers', 0)
        ->where('purchaseOrder.dv_payments.deliveries.0.state', 'no_dv'));
});

it('never disagrees with the PO closing rule about what is paid', function () {
    [$dv, $po] = dvfin_received();
    $finance = dvfin_user('Finance');
    $allPaid = fn () => collect(DeliveryPaymentState::forPo($po->id))->every(fn (array $row) => $row['state'] === 'paid');

    expect(PoClosingRule::shouldBeClosed($po->id))->toBe($allPaid())->and($allPaid())->toBeFalse();

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertSessionHasNoErrors();

    expect(PoClosingRule::shouldBeClosed($po->id))->toBe($allPaid())->and($allPaid())->toBeTrue();
});

it('reads the Payments tab with a small, fixed number of queries', function () {
    [, $po] = dvfin_received();
    $finance = dvfin_user('Finance');
    $this->actingAs($finance);
    app(DisbursementVoucherService::class)->poPayments($po, $finance); // warm-up (permission cache)

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(DisbursementVoucherService::class)->poPayments($po, $finance);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($count)->toBeLessThanOrEqual(14);
});

// ---- step 7.3b: the progress-bar facts and the next-step banner on the PO page ------------------------------

it('gives Messenger and Finance the DV on the PO page, and the banner for their own step', function () {
    [$dv, $po] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');
    $finance = dvfin_user('Finance');

    $this->actingAs($messenger)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.journey.dv.id', $dv->id)
        ->where('purchaseOrder.journey.dv.number', $dv->number())
        ->where('purchaseOrder.journey.dv.handovers', 0)
        ->where('purchaseOrder.next_step.key', 'record_handover')
        ->where('purchaseOrder.next_step.href', "/dv-finance/vouchers/{$dv->id}"));

    $this->actingAs($finance)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.next_step.key', 'confirm_receipt'));

    // handover recorded: nothing left for the Messenger; the bar knows it
    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover())->assertSessionHasNoErrors();
    $this->actingAs($messenger)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.journey.dv.handovers', 1)
        ->where('purchaseOrder.next_step', null));

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/receive")->assertSessionHasNoErrors();
    $this->actingAs($finance)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.journey.dv.received', true)
        ->where('purchaseOrder.next_step.key', 'mark_disbursed'));
});

it('asks the DV Processor to reopen a returned DV with Finance\'s remark, then to finish it', function () {
    [$dv, $po, , $processor] = dvfin_received();
    $this->actingAs(dvfin_user('Finance'))->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();

    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.journey.dv.status', 'returned')
        ->where('purchaseOrder.journey.dv.return_reason', 'Wrong bank details')
        ->where('purchaseOrder.next_step.key', 'reopen_dv')
        ->where('purchaseOrder.next_step.message', fn ($message) => str_contains($message, 'Wrong bank details')));

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/reopen")->assertSessionHasNoErrors();

    // reopened: the remark and the old receipt are not "now" any more
    $this->actingAs($processor)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.journey.dv.return_reason', null)
        ->where('purchaseOrder.journey.dv.received', false)
        ->where('purchaseOrder.next_step.key', 'finish_dv'));
});

it('counts only the handovers of the current trip to Finance, so a DV sent again asks for a new one', function () {
    [$dv, $po, , $processor] = dvfin_sent();
    $messenger = dvfin_user('MMS Staff', 'messenger');
    $finance = dvfin_user('Finance');

    $this->actingAs($messenger)->post("/dv-finance/vouchers/{$dv->id}/handover", dvfin_handover())->assertSessionHasNoErrors();
    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/receive")->assertSessionHasNoErrors();
    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/reopen")->assertSessionHasNoErrors();

    $this->travelTo(now()->addDay());
    $this->actingAs($processor)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();

    expect(DvHandover::query()->where('disbursement_voucher_id', $dv->id)->count())->toBe(1); // the old row is still on record

    $this->actingAs($messenger)->get("/purchase-orders/{$po->id}")->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.journey.dv.handovers', 0)
        ->where('purchaseOrder.next_step.key', 'record_handover'));
});

it('adds no permission: the new banners use the permissions that already exist', function () {
    foreach (['dv.forward', 'finance.receive', 'finance.mark-disbursed', 'dv.prepare'] as $permission) {
        expect(config('mms_access.permissions'))->toContain($permission);
    }
});

// ---- step 7.3b: the DV dashboard widgets ----------------------------------------------------------------

it('counts DVs per status on the dashboard and lists a returned DV until it is reopened', function () {
    [$dv, , , $processor] = dvfin_received();
    $finance = dvfin_user('Finance');

    // statuses are in the order of the work: draft, for Finance, received, disbursed, returned
    $this->actingAs($finance)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.dv_status.active_total', 1)
        ->where('widgets.dv_status.statuses.2.value', 'received_by_finance')
        ->where('widgets.dv_status.statuses.2.count', 1)
        ->where('widgets.finance_returns.total', 0));

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/return", ['reason' => 'Wrong bank details'])->assertSessionHasNoErrors();

    $this->actingAs($processor)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.dv_status.statuses.2.count', 0)
        ->where('widgets.dv_status.statuses.4.value', 'returned')
        ->where('widgets.dv_status.statuses.4.count', 1)
        ->where('widgets.finance_returns.total', 1)
        ->where('widgets.finance_returns.can_open', true)
        ->where('widgets.finance_returns.rows.0.number', $dv->number())
        ->where('widgets.finance_returns.rows.0.reason', 'Wrong bank details')
        ->where('widgets.finance_returns.rows.0.days_waiting', 0));

    // reopened as a draft: Finance's return is being fixed, so it leaves the list (returned_at stays on the row until it is sent again)
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/reopen")->assertSessionHasNoErrors();

    $this->actingAs($processor)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.finance_returns.total', 0)
        ->where('widgets.finance_returns.rows', [])
        ->where('widgets.dv_status.statuses.0.count', 1));
});

it('counts deliveries that need payment: no DV, on a DV, paid', function () {
    [$po, , , $processor] = dvfin_ready();
    $finance = dvfin_user('Finance');

    $this->actingAs($processor)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.payment_pipeline.no_dv.count', 1)
        ->where('widgets.payment_pipeline.no_dv.amount', fn ($amount) => preg_match('/1,?000/', (string) $amount) === 1)
        ->where('widgets.payment_pipeline.on_dv.count', 0)
        ->where('widgets.payment_pipeline.paid.count', 0));

    [$dv] = dvfin_received();
    $this->actingAs($finance)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.payment_pipeline.no_dv.count', 1)   // the first PO's delivery is still without a DV
        ->where('widgets.payment_pipeline.on_dv.count', 1));

    $this->actingAs($finance)->post("/dv-finance/vouchers/{$dv->id}/disburse", dvfin_pay())->assertSessionHasNoErrors();
    $this->actingAs($finance)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.payment_pipeline.on_dv.count', 0)
        ->where('widgets.payment_pipeline.paid.count', 1));
});

it('refuses a future date of payment or OR date, and takes today', function () {
    [$dv] = dvfin_received();
    $finance = dvfin_user('Finance');
    $url = "/dv-finance/vouchers/{$dv->id}/disburse";
    $tomorrow = now(\App\Support\DisplayTime::timezone())->addDay()->toDateString();

    $this->actingAs($finance)->post($url, dvfin_pay(['payment_date' => $tomorrow]))->assertSessionHasErrors('payment_date');
    $this->actingAs($finance)->post($url, dvfin_pay(['or_date' => $tomorrow]))->assertSessionHasErrors('or_date');
    expect($dv->fresh()->disbursed_at)->toBeNull();

    $this->actingAs($finance)->post($url, dvfin_pay(['or_date' => dvfin_today()]))->assertSessionHasNoErrors();
});
