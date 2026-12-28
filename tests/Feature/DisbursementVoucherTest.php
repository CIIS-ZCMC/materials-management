<?php

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DvNumberStatus;
use App\Enums\DvStatus;
use App\Enums\IarSeriesType;
use App\Enums\PropertyBand;
use App\Enums\PurchaseOrderStatus;
use App\Exceptions\InvalidStatusTransition;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DisbursementVoucher;
use App\Models\DvNumber;
use App\Models\PaymentReview;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\DvNumberService;
use App\Support\DvAmountRule;
use App\Support\DvNumberFormat;
use App\Support\DvRule;
use App\Support\DvSignatoryRule;
use App\Support\PaymentReadinessRule;
use App\Support\StatusTransition;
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
| Step 7.2: the Disbursement Voucher (generate, numbering, edit, void, the rules around it). Helper names start with "dv_".
| A ready review is built the same way as in PaymentReviewTest (a delivery recorded through POST /deliveries, set to "Documents
| complete", a decided quantity, a fully marked checklist). A rule that blocks an action is refused by the Policy FIRST (403); the
| Service checks again under the locks. Written without running it: the first run may show small errors in the tests themselves.
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

// ---- helpers ---------------------------------------------------------------------------------------

function dv_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function dv_processor(): User
{
    return dv_user('MMS Staff', 'dv-processor');
}

function dv_today(): string
{
    return now()->setTimezone('Asia/Manila')->toDateString();
}

/** A ready review: one complete delivery (Amount 1,000.00), a decided quantity, every checklist item marked OK. */
function dv_ready(): array
{
    static $sequence = 9000;
    $sequence++;

    $po = PurchaseOrder::factory()->create(['po_date' => '2026-01-05']);
    $po->forceFill(['status' => PurchaseOrderStatus::Verified])->save();
    $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);

    $year = (int) now()->setTimezone('Asia/Manila')->format('Y');
    $number = IarSeriesType::Regular->format($year, $sequence);

    test()->actingAs(dv_user('MMS Staff', 'encoder'))->post('/deliveries', [
        'purchase_order_id' => $po->id,
        'invoice_no' => 'INV-'.$sequence,
        'iar_series' => 'regular',
        'iar_number' => $number,
        'fund_cluster' => '01',
        'amount' => '1000.00',
        'date_received' => dv_today(),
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

    $processor = dv_processor();
    test()->actingAs($processor)->post('/payment-reviews', ['purchase_order_id' => $po->id, 'delivery_ids' => [$delivery->id]])->assertSessionHasNoErrors();
    $review = PaymentReview::query()->latest('id')->firstOrFail();

    $keys = array_map(fn (array $i) => ['key' => $i['key'], 'state' => 'ok'], PaymentReadinessRule::checklistFor($review->fresh())['items']);
    test()->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => $keys])->assertSessionHasNoErrors();

    return [$po->fresh(), $delivery->fresh(), $review->fresh(), $processor];
}

/** The payload of "Generate DV" (the next free number unless overridden). */
function dv_payload(array $override = []): array
{
    return array_merge([
        'tax_type' => 'vat_reg',
        'supply_type' => 'medical_supplies',
        'with_retention' => false,
        'dv_number' => app(DvNumberService::class)->suggest()['number'],
        'dv_date' => dv_today(),
        'fund_cluster' => '01',
    ], $override);
}

function dv_generate(User $user, PaymentReview $review, array $override = [])
{
    return test()->actingAs($user)->post("/payment-reviews/{$review->id}/dv", dv_payload($override));
}

/** A ready review with a generated DV. @return array{0: DisbursementVoucher, 1: PaymentReview, 2: Delivery, 3: User} */
function dv_made(array $override = []): array
{
    [, $delivery, $review, $processor] = dv_ready();
    dv_generate($processor, $review, $override)->assertSessionHasNoErrors();

    return [DisbursementVoucher::query()->latest('id')->firstOrFail(), $review->fresh(), $delivery->fresh(), $processor];
}

/** The payload of an edit, built from the saved DV, with changes. @param  array<string, mixed>  $change */
function dv_edit_payload(DisbursementVoucher $dv, array $change = []): array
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

// ---- the money rules (no database) -----------------------------------------------------------------

it('works out the sample voucher of the workbook: tax on gross / 1.12 and 5% retention on the gross', function () {
    // PHP 720,000.00, VAT-registered, medical equipment, with retention => due 645,428.57.
    $rows = DvAmountRule::suggest(72000000, 'vat_reg', 'medical_equipment', true);

    expect(array_column($rows, 'kind'))->toBe(['retention', 'withholding_tax', 'vat'])
        ->and(array_column($rows, 'amount_cents'))->toBe([3600000, 642857, 3214286])
        ->and(DvAmountRule::dueCents(72000000, DvAmountRule::deductionsCents($rows)))->toBe(64542857);

    $plain = DvAmountRule::suggest(72000000, 'vat_reg', 'medical_equipment', false);

    expect(DvAmountRule::dueCents(72000000, DvAmountRule::deductionsCents($plain)))->toBe(68142857);
});

it('takes the withholding tax of a non-VAT supplier on the gross, with 10% for services', function () {
    $goods = DvAmountRule::suggest(10000000, 'non_vat', 'drugs_meds', false);
    $services = DvAmountRule::suggest(10000000, 'non_vat', 'other_services', false);

    expect($goods[0]['kind'])->toBe('withholding_tax')->and($goods[0]['amount_cents'])->toBe(100000)
        ->and($services[0]['amount_cents'])->toBe(1000000);
});

it('suggests no tax rows for a tax-exempt supplier, and nothing for a zero gross or an unknown type', function () {
    expect(DvAmountRule::suggest(5000000, 'tax_exempt', 'drugs_meds', false))->toBe([])
        ->and(DvAmountRule::suggest(5000000, 'tax_exempt', 'drugs_meds', true))->toHaveCount(1)
        ->and(DvAmountRule::suggest(0, 'vat_reg', 'drugs_meds', false))->toBe([])
        ->and(DvAmountRule::suggest(5000000, 'nope', 'drugs_meds', false))->toBe([]);
});

it('rounds every row half up to the centavo', function () {
    expect(DvAmountRule::percent(50, 100))->toBe(1)    // 0.50 centavo rounds up
        ->and(DvAmountRule::percent(49, 100))->toBe(0)
        ->and(DvAmountRule::rateText(100))->toBe('1')
        ->and(DvAmountRule::rateText(250))->toBe('2.5');
});

it('picks the accountant by the amount due: above 500,000.00 one, otherwise the other', function () {
    $low = DvSignatoryRule::accountant(60000000, 50000000);
    $high = DvSignatoryRule::accountant(60000000, 50000001);

    expect($low['name'])->toBe(config('mms.dv.accountant_rules.at_or_below.name'))
        ->and($high['name'])->toBe(config('mms.dv.accountant_rules.above.name'))
        ->and(DvSignatoryRule::approver()['name'])->toBe(config('mms.print.signatories.0.name'));

    config(['mms.dv.accountant_rules.basis' => 'gross']);

    expect(DvSignatoryRule::accountant(60000000, 100)['name'])->toBe(config('mms.dv.accountant_rules.above.name'));
});

it('writes and reads a DV number in one spelling only', function () {
    expect(DvNumberFormat::format(2026, 1))->toBe('V-26-0001')
        ->and(DvNumberFormat::parse(2026, 'V-26-0001'))->toBe(1)
        ->and(DvNumberFormat::parse(2026, 'V-26-0123'))->toBe(123)
        ->and(DvNumberFormat::parse(2026, 'V-25-0001'))->toBeNull()
        ->and(DvNumberFormat::parse(2026, 'V-26-1'))->toBeNull()
        ->and(DvNumberFormat::parse(2026, 'v-26-0001'))->toBeNull()
        ->and(DvNumberFormat::parse(2026, 'V-26-0000'))->toBeNull();
});

it('has a Voided status that is final, needs a reason, and is reached only from Draft or Returned', function () {
    expect(StatusTransition::can(DvStatus::Draft, DvStatus::Voided))->toBeTrue()
        ->and(StatusTransition::can(DvStatus::Returned, DvStatus::Voided))->toBeTrue()
        ->and(StatusTransition::can(DvStatus::ForFinanceProcessing, DvStatus::Voided))->toBeFalse()
        ->and(StatusTransition::can(DvStatus::PaymentDisbursed, DvStatus::Voided))->toBeFalse()
        ->and(DvStatus::Voided->allowedNext())->toBe([])
        ->and(DvStatus::Draft->requiresReasonFor(DvStatus::Voided))->toBeTrue()
        ->and(DvStatus::Voided->label())->toBe('Voided');
});

// ---- numbering -------------------------------------------------------------------------------------

it('suggests the next number without using it up, and moves on once it is reserved', function () {
    $numbers = app(DvNumberService::class);
    $year = $numbers->currentYear();

    expect($numbers->suggest()['number'])->toBe(DvNumberFormat::format($year, 1))
        ->and($numbers->suggest()['number'])->toBe(DvNumberFormat::format($year, 1));

    $numbers->reserve($year, DvNumberFormat::format($year, 1));

    expect($numbers->suggest()['number'])->toBe(DvNumberFormat::format($year, 2));
});

it('refuses a used number, a voided number and a badly written number', function () {
    $numbers = app(DvNumberService::class);
    $year = $numbers->currentYear();
    $first = $numbers->reserve($year, DvNumberFormat::format($year, 1));

    expect(fn () => $numbers->reserve($year, DvNumberFormat::format($year, 1)))->toThrow(ValidationException::class);

    $this->actingAs(dv_processor());
    $numbers->void($first, 'Wrong DV, cancelled');

    expect($first->fresh()->status)->toBe(DvNumberStatus::Void)
        ->and(fn () => $numbers->reserve($year, DvNumberFormat::format($year, 1)))->toThrow(ValidationException::class)
        ->and(fn () => $numbers->reserve($year, 'V-1'))->toThrow(ValidationException::class)
        ->and($numbers->suggest()['number'])->toBe(DvNumberFormat::format($year, 2));
});

it('moves the counter past a number typed above it', function () {
    $numbers = app(DvNumberService::class);
    $year = $numbers->currentYear();

    $numbers->reserve($year, DvNumberFormat::format($year, 25));

    expect($numbers->suggest()['number'])->toBe(DvNumberFormat::format($year, 26));
});

it('sets the counter only above the highest recorded number, and logs it', function () {
    $numbers = app(DvNumberService::class);
    $year = $numbers->currentYear();
    $numbers->reserve($year, DvNumberFormat::format($year, 5));

    expect(fn () => $numbers->setCounter($year, 5))->toThrow(ValidationException::class);

    $this->actingAs(dv_user('Admin'));

    expect($numbers->setCounter($year, 40))->toBeTrue()
        ->and($numbers->suggest()['number'])->toBe(DvNumberFormat::format($year, 40))
        ->and($numbers->setCounter($year, 40))->toBeFalse()
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'dv_counter_set')->count())->toBe(1);
});

// ---- generate --------------------------------------------------------------------------------------

it('generates a DV from a ready review: number, snapshots, suggested rows, deliveries and audit', function () {
    [$po, $delivery, $review, $processor] = dv_ready();

    $this->actingAs($processor)->get("/payment-reviews/{$review->id}/dv/create")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dv-finance/vouchers/create')->where('gross', '1000.00'));

    dv_generate($processor, $review)->assertSessionHasNoErrors()->assertRedirect();

    $dv = DisbursementVoucher::query()->firstOrFail()->load(['deductions', 'dvNumber', 'deliveries']);

    expect($dv->status)->toBe(DvStatus::Draft)
        ->and($dv->gross_cents)->toBe(100000)
        ->and($dv->payee_name)->toBe($po->supplier->name)
        ->and($dv->po_no)->toBe($po->po_number)
        ->and($dv->fund_cluster)->toBe('01')
        ->and($dv->dvNumber->number)->toBe(DvNumberFormat::format(app(DvNumberService::class)->currentYear(), 1))
        ->and($dv->dvNumber->disbursement_voucher_id)->toBe($dv->id)
        ->and($dv->active_review_id)->toBe($review->id)
        ->and($dv->deliveries->pluck('id')->all())->toBe([$delivery->id])
        ->and(DB::table('dv_deliveries')->where('delivery_id', $delivery->id)->value('active_delivery_id'))->toBe($delivery->id)
        ->and($dv->deductions->pluck('amount_cents')->all())->toBe([893, 4464])
        ->and($dv->deductions->pluck('source')->unique()->all())->toBe(['suggested'])
        ->and($dv->accountant_name)->toBe(config('mms.dv.accountant_rules.at_or_below.name'))
        ->and($dv->approver_name)->toBe(config('mms.print.signatories.0.name'))
        ->and($dv->rule_provisional)->toBeTrue()
        ->and($po->fresh()->status)->toBe(PurchaseOrderStatus::Verified)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Complete)
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'dv_generated')->count())->toBe(1)
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'dv_number_reserved')->count())->toBe(1);
});

it('adds the retention row when asked for', function () {
    [, , $review, $processor] = dv_ready();

    dv_generate($processor, $review, ['supply_type' => 'medical_equipment', 'with_retention' => true])->assertSessionHasNoErrors();

    $kinds = DisbursementVoucher::query()->firstOrFail()->deductions->pluck('kind')->all();

    expect($kinds)->toBe(['retention', 'withholding_tax', 'vat']);
});

it('refuses a bad tax type, an empty choice and a bad number, and saves nothing', function () {
    [, , $review, $processor] = dv_ready();

    dv_generate($processor, $review, ['tax_type' => 'nope'])->assertSessionHasErrors('tax_type');
    dv_generate($processor, $review, ['supply_type' => 'nope'])->assertSessionHasErrors('supply_type');
    dv_generate($processor, $review, ['dv_number' => 'V-1'])->assertSessionHasErrors('dv_number');
    dv_generate($processor, $review, ['dv_number' => ''])->assertSessionHasErrors('dv_number');

    expect(DisbursementVoucher::query()->count())->toBe(0)->and(DvNumber::query()->count())->toBe(0);
});

it('lets the Processor type another number, but not a used one', function () {
    [, , $review, $processor] = dv_ready();
    $year = app(DvNumberService::class)->currentYear();

    dv_generate($processor, $review, ['dv_number' => DvNumberFormat::format($year, 77)])->assertSessionHasNoErrors();
    expect(DisbursementVoucher::query()->firstOrFail()->number())->toBe(DvNumberFormat::format($year, 77));

    [, , $second, $processor2] = dv_ready();
    dv_generate($processor2, $second, ['dv_number' => DvNumberFormat::format($year, 77)])->assertSessionHasErrors('dv_number');

    expect(DisbursementVoucher::query()->count())->toBe(1);
});

it('refuses to generate when the review is not ready, with the reason', function () {
    [, $delivery, $review, $processor] = dv_ready();
    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();

    expect(PaymentReadinessRule::evaluate($review->fresh())['state'])->not->toBe('ready')
        ->and(DvRule::generateBlockReason($review->fresh()))->not->toBeNull();

    $this->actingAs($processor)->get("/payment-reviews/{$review->id}/dv/create")->assertForbidden();
    dv_generate($processor, $review)->assertForbidden();

    expect(DisbursementVoucher::query()->count())->toBe(0);
});

it('refuses a second DV for the same review, and the database backstops it', function () {
    [$dv, $review, , $processor] = dv_made();

    dv_generate($processor, $review)->assertForbidden();

    expect(DvRule::generateBlockReason($review))->toContain($dv->number());

    $second = new DisbursementVoucher;

    expect(fn () => $second->forceFill($dv->only([
        'payment_review_id', 'purchase_order_id', 'dv_date', 'payee_name', 'po_no', 'tax_type', 'supply_type', 'gross_cents', 'created_by',
    ]) + ['active_review_id' => $review->id, 'dv_number_id' => DvNumber::query()->forceCreate(['number' => 'X-1', 'dv_series_id' => $dv->dvNumber->dv_series_id, 'sequence' => 999, 'status' => 'used'])->id])->save())
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses people who may not prepare a DV', function () {
    [, , $review] = dv_ready();

    foreach ([dv_user('MMS Staff', 'messenger'), dv_user('Finance'), dv_user('MMS Staff', 'encoder')] as $user) {
        $this->actingAs($user)->get("/payment-reviews/{$review->id}/dv/create")->assertForbidden();
        $this->actingAs($user)->post("/payment-reviews/{$review->id}/dv", dv_payload())->assertForbidden();
    }

    expect(DisbursementVoucher::query()->count())->toBe(0);
});

it('can generate a DV after the MMS Head overrode a waivable check', function () {
    [, $delivery, $review, $processor] = dv_ready();
    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();

    // "Documents complete" is waivable; an unfinished delivery is, so the Head overrides it.
    expect(dv_generate($processor, $review)->status())->toBe(403);

    $this->actingAs(dv_user('MMS Head'))->post("/payment-reviews/{$review->id}/override", ['reason' => 'Supplier papers are complete on paper'])->assertSessionHasNoErrors();

    expect(PaymentReadinessRule::evaluate($review->fresh())['state'])->toBe('ready_with_override');

    dv_generate($processor, $review)->assertSessionHasNoErrors();

    expect(DisbursementVoucher::query()->count())->toBe(1);
});

// ---- what a DV does to the rest ---------------------------------------------------------------------

it('freezes the payment review while its DV exists', function () {
    [$dv, $review, , $processor] = dv_made();

    $this->actingAs($processor)->post("/payment-reviews/{$review->id}/void", ['reason' => 'Trying to void it'])->assertForbidden();
    $this->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => []])->assertForbidden();

    expect($review->fresh()->status->value)->toBe('open')
        ->and(PaymentReadinessRule::voidBlockReason($review->fresh()))->toContain($dv->number());

    $this->actingAs($processor)->get("/payment-reviews/{$review->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('voucher.number', $dv->number())->where('dv.can_generate', false));
});

it('does not let a delivery on a DV be voided or reopened', function () {
    [$dv, , $delivery, $processor] = dv_made();
    $encoder = dv_user('MMS Staff', 'encoder');

    // Refused (a 403 from the Policy, or an error from the Service): either way nothing changes.
    $this->actingAs($encoder)->post("/deliveries/{$delivery->id}/void", ['reason' => 'Wrong delivery recorded']);
    $this->actingAs($encoder)->post("/deliveries/{$delivery->id}/documents/reopen", ['reason' => 'More papers needed']);

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Complete)
        ->and(\App\Support\DeliveryRule::voidBlockReason($delivery->fresh()->load('purchaseOrder')))->toContain($dv->number())
        ->and(\App\Support\DeliveryDocumentRule::reopenBlockReason($delivery->fresh()))->toContain($dv->number());
});

// ---- edit ------------------------------------------------------------------------------------------

it('edits a draft DV, keeps "suggested" only for rows that still match, and audits old and new', function () {
    [$dv, , , $processor] = dv_made();

    $payload = dv_edit_payload($dv, [
        'mode_of_payment' => 'ada',
        'ors_burs_no' => 'ORS-26-001',
        'remarks' => 'Rush',
    ]);
    $payload['deductions'][0]['amount'] = '10.00'; // changed: becomes "typed"
    $payload['deductions'][] = ['kind' => 'penalty', 'label' => 'Liquidated damages', 'amount' => '5.00'];

    $this->actingAs($processor)->put("/dv-finance/vouchers/{$dv->id}", $payload)->assertSessionHasNoErrors();

    $dv->refresh()->load('deductions');

    expect($dv->mode_of_payment)->toBe('ada')
        ->and($dv->ors_burs_no)->toBe('ORS-26-001')
        ->and($dv->updated_by)->not->toBeNull()
        ->and($dv->deductions->pluck('source')->all())->toBe(['typed', 'suggested', 'typed'])
        ->and($dv->deductions->sum('amount_cents'))->toBe(1000 + 4464 + 500);

    $log = Activity::query()->where('log_name', 'dv')->where('event', 'dv_updated')->latest('id')->firstOrFail();

    expect($log->properties['new']['mode_of_payment'] ?? $log->properties['new']['Mode of payment'] ?? null)->not->toBeNull()
        ->and($log->properties['new']['amount_due'])->toBe('PHP 940.36');
});

it('says "nothing changed" and logs nothing when the form is saved unchanged', function () {
    [$dv, , , $processor] = dv_made();
    $before = Activity::query()->where('event', 'dv_updated')->count();

    $this->actingAs($processor)->put("/dv-finance/vouchers/{$dv->id}", dv_edit_payload($dv))->assertSessionHasNoErrors();

    expect(Activity::query()->where('event', 'dv_updated')->count())->toBe($before);
});

it('re-suggests every row for a changed gross amount', function () {
    [$dv, , , $processor] = dv_made();

    $this->actingAs($processor)->put("/dv-finance/vouchers/{$dv->id}", dv_edit_payload($dv, ['gross' => '2000.00', 'resuggest' => true, 'with_retention' => false]))
        ->assertSessionHasNoErrors();

    $dv->refresh()->load('deductions');

    expect($dv->gross_cents)->toBe(200000)->and($dv->deductions->pluck('amount_cents')->all())->toBe([1786, 8929]);
});

it('checks the edit: negative rows, rows above the gross, an empty payee and a date in another year', function () {
    [$dv, , , $processor] = dv_made();
    $put = fn (array $change) => $this->actingAs($processor)->put("/dv-finance/vouchers/{$dv->id}", dv_edit_payload($dv, $change));

    $put(['deductions' => [['kind' => 'other', 'label' => 'x', 'amount' => '-5.00']]])->assertSessionHasErrors('deductions.0.amount');
    $put(['deductions' => [['kind' => 'other', 'label' => 'Too much', 'amount' => '5000.00']]])->assertSessionHasErrors('deductions');
    $put(['deductions' => [['kind' => 'other', 'label' => '', 'amount' => '5.00']]])->assertSessionHasErrors('deductions.0.label');
    $put(['payee_name' => ''])->assertSessionHasErrors('payee_name');
    $put(['dv_date' => '2019-01-01'])->assertSessionHasErrors('dv_date');
    $put(['mode_of_payment' => 'others'])->assertSessionHasErrors('mode_other');
    $put(['tax_type' => 'nope'])->assertSessionHasErrors('tax_type');
    $put(['gross' => '12abc'])->assertSessionHasErrors('gross');
});

it('refuses to edit a DV that is not a draft', function () {
    [$dv, , , $processor] = dv_made();
    $dv->forceFill(['status' => DvStatus::ForFinanceProcessing])->save();

    $this->actingAs($processor)->put("/dv-finance/vouchers/{$dv->id}", dv_edit_payload($dv, ['remarks' => 'late change']))->assertForbidden();

    expect(DvRule::editBlockReason($dv->fresh()))->toContain('draft')->and($dv->fresh()->remarks)->toBeNull();
});

// ---- void ------------------------------------------------------------------------------------------

it('voids a draft DV: number voided for good, deliveries and review free, a new DV possible', function () {
    [$dv, $review, $delivery, $processor] = dv_made();
    $oldNumber = $dv->number();

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Wrong tax type chosen'])->assertSessionHasNoErrors();

    $dv->refresh();

    expect($dv->status)->toBe(DvStatus::Voided)
        ->and($dv->active_review_id)->toBeNull()
        ->and($dv->void_reason)->toBe('Wrong tax type chosen')
        ->and($dv->voided_by)->not->toBeNull()
        ->and($dv->dvNumber->status)->toBe(DvNumberStatus::Void)
        ->and(DB::table('dv_deliveries')->where('delivery_id', $delivery->id)->value('active_delivery_id'))->toBeNull()
        ->and(DvRule::activeNumberForReview($review->id))->toBeNull()
        ->and(DvRule::activeNumberForDelivery($delivery->id))->toBeNull()
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'dv_voided')->count())->toBe(1)
        ->and(Activity::query()->where('log_name', 'dv')->where('event', 'status_changed')->count())->toBe(1);

    // The old number can never be used again; the next one is free; the review works again.
    dv_generate($processor, $review, ['dv_number' => $oldNumber])->assertSessionHasErrors('dv_number');
    dv_generate($processor, $review)->assertSessionHasNoErrors();

    expect(DisbursementVoucher::query()->where('status', '!=', 'voided')->count())->toBe(1)
        ->and(DisbursementVoucher::query()->latest('id')->firstOrFail()->number())->not->toBe($oldNumber);
});

it('needs a reason to void, and refuses a DV that already left Draft', function () {
    [$dv, , , $processor] = dv_made();

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'no'])->assertSessionHasErrors('reason');

    $dv->forceFill(['status' => DvStatus::ForFinanceProcessing])->save();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Should not be possible'])->assertForbidden();

    expect($dv->fresh()->status)->toBe(DvStatus::ForFinanceProcessing);
});

it('lets a Returned DV be voided and refuses the status move without a reason', function () {
    [$dv, , , $processor] = dv_made();
    $dv->forceFill(['status' => DvStatus::Returned])->save();

    expect(fn () => StatusTransition::apply($dv->fresh(), 'status', DvStatus::Voided, log: 'dv'))->toThrow(InvalidStatusTransition::class);

    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Finance returned it, wrong payee'])->assertSessionHasNoErrors();

    expect($dv->fresh()->status)->toBe(DvStatus::Voided);
});

// ---- screens and access ----------------------------------------------------------------------------

it('shows the DV list, the DV and the transmittals to people who may read them', function () {
    [$dv, , , $processor] = dv_made();

    $this->actingAs($processor)->get('/dv-finance/vouchers')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dv-finance/vouchers/index')->where('vouchers.total', 1)->where('vouchers.data.0.number', $dv->number()));

    $this->actingAs($processor)->get('/dv-finance/vouchers?search='.$dv->number())->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('vouchers.total', 1));
    $this->actingAs($processor)->get('/dv-finance/vouchers?search=NO-SUCH-THING')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('vouchers.total', 0));
    $this->actingAs($processor)->get('/dv-finance/vouchers?status=voided')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('vouchers.total', 0));

    $this->actingAs($processor)->get("/dv-finance/vouchers/{$dv->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dv-finance/vouchers/show')
            ->where('voucher.number', $dv->number())
            ->where('voucher.gross', '1000.00')
            ->where('voucher.amount_due', '946.43')
            ->where('voucher.can.edit', true)
            ->where('voucher.can.void', true));

    $this->actingAs(dv_user('MMS Head'))->get("/dv-finance/vouchers/{$dv->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('voucher.can.edit', false)->where('voucher.can.void', false));

    $this->actingAs($processor)->get('/dv-finance/transmittals')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dv-finance/vouchers/transmittals')->where('transmittals.total', 0));
});

it('keeps the DV screens from people without a DV permission', function () {
    [$dv] = dv_made();

    // Step 7.3a: the Messenger and Finance may now OPEN a DV (read only, with their own buttons: see DvFinanceTest).
    foreach ([dv_user('MMS Staff', 'encoder'), dv_user('Procurement')] as $user) {
        $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}")->assertForbidden();
        $this->actingAs($user)->get('/dv-finance/transmittals')->assertForbidden();
    }

    // The last actingAs() user stays logged in for the rest of the test; forget it to be a guest.
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $this->flushSession();

    $this->get("/dv-finance/vouchers/{$dv->id}")->assertRedirect('/login');
});

it('gives the suggested rows and the next number as JSON', function () {
    $processor = dv_processor();

    $this->actingAs($processor)->getJson('/dv-finance/preview?gross=720000.00&tax_type=vat_reg&supply_type=medical_equipment&with_retention=1')
        ->assertOk()->assertJsonPath('amount_due', '645428.57')->assertJsonCount(3, 'deductions');

    $this->actingAs($processor)->getJson('/dv-finance/preview?gross=10&tax_type=nope&supply_type=medical_equipment')->assertStatus(422);

    $this->actingAs($processor)->getJson('/dv-finance/number-suggestion')->assertOk()
        ->assertJsonPath('number', DvNumberFormat::format(app(DvNumberService::class)->currentYear(), 1));
});

it('shows the DV on the payment review page and the PO page', function () {
    [$dv, $review, , $processor] = dv_made();

    $this->actingAs($processor)->get("/purchase-orders/{$dv->purchase_order_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.payment.vouchers.0.number', $dv->number()));
});

it('lets only Admin open the DV numbers screen and set a counter', function () {
    $admin = dv_user('Admin');
    $year = app(DvNumberService::class)->currentYear();

    expect($admin->can('dv.manage-numbers'))->toBeTrue();

    $this->actingAs($admin)->get('/admin/dv-numbers')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/dv-numbers/index')->where('currentYear', $year)->has('series'));

    $this->actingAs($admin)->put('/admin/dv-numbers/counter', ['year' => $year, 'next_number' => 30])->assertSessionHasNoErrors();
    expect(app(DvNumberService::class)->suggest()['number'])->toBe(DvNumberFormat::format($year, 30));

    $this->actingAs($admin)->put('/admin/dv-numbers/counter', ['year' => $year, 'next_number' => 'abc'])->assertSessionHasErrors('next_number');

    foreach ([dv_processor(), dv_user('MMS Head'), dv_user('Finance')] as $user) {
        $this->actingAs($user)->get('/admin/dv-numbers')->assertForbidden();
        $this->actingAs($user)->put('/admin/dv-numbers/counter', ['year' => $year, 'next_number' => 99])->assertForbidden();
    }
});

it('lists a voided number on the Admin screen', function () {
    [$dv, , , $processor] = dv_made();
    $this->actingAs($processor)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Wrong tax type chosen'])->assertSessionHasNoErrors();

    $this->actingAs(dv_user('Admin'))->get('/admin/dv-numbers')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('voided.total', 1)->where('voided.data.0.number', $dv->number()));
});

it('refuses a future DV date when generating and when editing', function () {
    $tomorrow = now(\App\Support\DisplayTime::timezone())->addDay()->toDateString();

    [, , $review, $processor] = dv_ready();
    dv_generate($processor, $review, ['dv_date' => $tomorrow])->assertSessionHasErrors('dv_date');
    expect(DisbursementVoucher::query()->count())->toBe(0);

    dv_generate($processor, $review)->assertSessionHasNoErrors();
    $dv = DisbursementVoucher::query()->latest('id')->firstOrFail();
    $this->actingAs($processor)->put("/dv-finance/vouchers/{$dv->id}", dv_edit_payload($dv, ['dv_date' => $tomorrow]))
        ->assertSessionHasErrors('dv_date');
});
