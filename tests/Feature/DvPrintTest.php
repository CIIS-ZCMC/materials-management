<?php

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryItemStatus;
use App\Enums\DvStatus;
use App\Enums\IarSeriesType;
use App\Enums\PropertyBand;
use App\Enums\PurchaseOrderStatus;
use App\Events\DvSentToFinanceProcessing;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DisbursementVoucher;
use App\Models\DvTransmittal;
use App\Models\PaymentReview;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\DvNumberService;
use App\Services\DvPrintService;
use App\Support\PaymentReadinessRule;
use App\Support\Print\Fonts;
use App\Support\Print\Paper;
use App\Support\Print\TransmittalForm;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 7.2b: print the DV and the IAR Transmittal, join the day's transmittal, and "Send to Finance processing". Helper names start
| with "dvp_" (the DV setup of DisbursementVoucherTest is copied so that this file runs alone). The text of the forms is checked in
| the HTML the service builds (a PDF stream is compressed); the PDF itself is checked for its type and page count. Written without
| PHP in the writing session: expect small mistakes in the first run.
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

// ---- helpers (copied from DisbursementVoucherTest, renamed) ----------------------------------------

function dvp_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function dvp_processor(): User
{
    return dvp_user('MMS Staff', 'dv-processor');
}

function dvp_today(): string
{
    return now()->setTimezone('Asia/Manila')->toDateString();
}

/** A ready review: one complete delivery (Amount 1,000.00), a decided quantity, every checklist item marked OK. */
function dvp_ready(): array
{
    static $sequence = 9500;
    $sequence++;

    $po = PurchaseOrder::factory()->create(['po_date' => '2026-01-05']);
    $po->forceFill(['status' => PurchaseOrderStatus::Verified])->save();
    $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);

    $year = (int) now()->setTimezone('Asia/Manila')->format('Y');
    $number = IarSeriesType::Regular->format($year, $sequence);

    test()->actingAs(dvp_user('MMS Staff', 'encoder'))->post('/deliveries', [
        'purchase_order_id' => $po->id,
        'invoice_no' => 'INV-'.$sequence,
        'iar_series' => 'regular',
        'iar_number' => $number,
        'fund_cluster' => '01',
        'amount' => '1000.00',
        'date_received' => dvp_today(),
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

    $processor = dvp_processor();
    test()->actingAs($processor)->post('/payment-reviews', ['purchase_order_id' => $po->id, 'delivery_ids' => [$delivery->id]])->assertSessionHasNoErrors();
    $review = PaymentReview::query()->latest('id')->firstOrFail();

    $keys = array_map(fn (array $i) => ['key' => $i['key'], 'state' => 'ok'], PaymentReadinessRule::checklistFor($review->fresh())['items']);
    test()->actingAs($processor)->put("/payment-reviews/{$review->id}/checklist", ['items' => $keys])->assertSessionHasNoErrors();

    return [$po->fresh(), $delivery->fresh(), $review->fresh(), $processor];
}

/** The payload of "Generate DV" (the next free number unless overridden). */
function dvp_payload(array $override = []): array
{
    return array_merge([
        'tax_type' => 'vat_reg',
        'supply_type' => 'medical_supplies',
        'with_retention' => false,
        'dv_number' => app(DvNumberService::class)->suggest()['number'],
        'dv_date' => dvp_today(),
        'fund_cluster' => '01',
    ], $override);
}

function dvp_generate(User $user, PaymentReview $review, array $override = [])
{
    return test()->actingAs($user)->post("/payment-reviews/{$review->id}/dv", dvp_payload($override));
}

/** A ready review with a generated DV. @return array{0: DisbursementVoucher, 1: PaymentReview, 2: Delivery, 3: User} */
function dvp_made(array $override = []): array
{
    [, $delivery, $review, $processor] = dvp_ready();
    dvp_generate($processor, $review, $override)->assertSessionHasNoErrors();

    return [DisbursementVoucher::query()->latest('id')->firstOrFail(), $review->fresh(), $delivery->fresh(), $processor];
}

/** The payload of an edit, built from the saved DV, with changes. @param  array<string, mixed>  $change */
function dvp_edit_payload(DisbursementVoucher $dv, array $change = []): array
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


/** Another DV on the same day (a new ready review). */
function dvp_another(): array
{
    return dvp_made();
}

function dvp_html(DisbursementVoucher $dv): string
{
    return app(DvPrintService::class)->buildVoucher($dv->fresh())['html'];
}

// ---- the DV ------------------------------------------------------------------------------------------

it('prints a DV as a one page A4 PDF, stamps it as printed, joins the transmittal of the day and audits it', function () {
    [$dv, , , $user] = dvp_made();

    expect($dv->printed_at)->toBeNull();

    $response = $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(str_starts_with($response->getContent(), '%PDF'))->toBeTrue()
        ->and($response->headers->get('Content-Disposition'))->toContain('inline');

    $dv->refresh();
    $transmittal = DvTransmittal::query()->whereDate('transmittal_date', dvp_today())->first();

    expect($dv->printed_at)->not->toBeNull()
        ->and($transmittal)->not->toBeNull()
        ->and($transmittal->vouchers()->pluck('disbursement_vouchers.id')->all())->toBe([$dv->id]);

    $log = Activity::query()->where('log_name', 'dv')->where('event', 'dv_printed')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->subject_id)->toBe($dv->id)
        ->and($log->properties['pages'])->toBe(1)
        ->and($log->properties['paper'])->toBe('a4')
        ->and($log->properties['download'])->toBeFalse()
        ->and($log->properties['joined_transmittal'])->toBeTrue();
});

it('sends the DV as a download with ?download=1', function () {
    [$dv, , , $user] = dvp_made();

    $response = $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print?download=1");

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('.pdf');
});

it('fills the form with what the system holds and leaves the rest empty', function () {
    [$dv, , $delivery] = dvp_made(['with_retention' => true]);
    $html = dvp_html($dv);

    expect($html)->toContain('DISBURSEMENT VOUCHER')
        ->toContain($dv->number())
        ->toContain($dv->po_no)
        ->toContain($delivery->invoice_no)
        ->toContain($delivery->iar_number)
        ->toContain('Cora Enduser')                    // A. the end-user typed on the delivery
        ->toContain('LESS ')                            // a deduction line
        ->toContain('Amount Due')
        ->toContain('ZCMC-F-ACCTG-01')
        ->toContain('Rev. 1')
        ->toContain('Effectivity Date: August 1, 2016')
        ->toContain('Receipt of Payee')
        ->toContain('JEV No.')
        ->toContain('Certificate of Availability of Funds');
});

it('prints the deduction lines of every variant from the DV own rows', function () {
    [$plain] = dvp_made(['with_retention' => false]);
    [$retained] = dvp_made(['with_retention' => true]);

    expect(substr_count(dvp_html($retained), 'LESS '))->toBeGreaterThan(substr_count(dvp_html($plain), 'LESS '));
});

it('refuses a user without dv.prepare and writes no audit entry', function () {
    [$dv] = dvp_made();
    $other = dvp_user('MMS Staff', 'encoder');

    $this->actingAs($other)->get("/dv-finance/vouchers/{$dv->id}/print")->assertForbidden();

    expect(Activity::query()->where('event', 'dv_printed')->count())->toBe(0)
        ->and($dv->fresh()->printed_at)->toBeNull();
});

it('refuses a voided DV', function () {
    [$dv, , , $user] = dvp_made();

    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Wrong amount typed'])->assertSessionHasNoErrors();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertForbidden();

    expect(Activity::query()->where('event', 'dv_printed')->count())->toBe(0);
});

it('refuses to print a draft DV when its payment review no longer passes', function () {
    [$dv, , $delivery, $user] = dvp_made();

    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();
    expect(PaymentReadinessRule::evaluate($dv->paymentReview()->firstOrFail())['state'])->not->toBeIn(['ready', 'ready_with_override']);

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertForbidden();
    expect($dv->fresh()->printed_at)->toBeNull();
});

it('clears the print when the DV is edited, so it must be printed again before it is sent', function () {
    [$dv, , , $user] = dvp_made();

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    expect($dv->fresh()->printed_at)->not->toBeNull();

    $this->actingAs($user)->put("/dv-finance/vouchers/{$dv->id}", dvp_edit_payload($dv, ['remarks' => 'Edited after printing']))->assertSessionHasNoErrors();

    expect($dv->fresh()->printed_at)->toBeNull();
    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertForbidden();
});

// ---- the transmittal -----------------------------------------------------------------------------------

it('puts the DVs printed on one day on ONE transmittal and never lists a DV twice', function () {
    [$first, , , $user] = dvp_made();
    [$second] = dvp_another();

    $this->actingAs($user)->get("/dv-finance/vouchers/{$first->id}/print")->assertOk();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$first->id}/print")->assertOk();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$second->id}/print")->assertOk();

    expect(DvTransmittal::query()->count())->toBe(1);

    $transmittal = DvTransmittal::query()->firstOrFail();
    expect($transmittal->vouchers()->count())->toBe(2);
});

it('prints the transmittal with the columns of the form and the DVs of the day', function () {
    [$dv, , , $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $transmittal = DvTransmittal::query()->firstOrFail();

    $response = $this->actingAs($user)->get("/dv-finance/transmittals/{$transmittal->id}/print");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf');

    $html = app(DvPrintService::class)->buildTransmittal($transmittal)['html'];
    expect($html)->toContain('SUPPLIER')->toContain('ORS/BURS')->toContain('P.O NO.')->toContain('AMOUNT')->toContain('REMARKS')
        ->toContain('Received By')
        ->toContain('ZCMC-F-MM-35')
        ->toContain('Effectivity Date: April 1, 2022')
        ->toContain(\App\Support\Print\Html::e(explode(' ', trim($dv->payee_name))[0]))
        ->toContain($dv->po_no)
        ->toContain(mb_strtoupper(now()->setTimezone('Asia/Manila')->format('F j, Y')));

    $log = Activity::query()->where('event', 'transmittal_printed')->latest('id')->first();
    expect($log)->not->toBeNull()->and($log->properties['rows'])->toBe(1)->and($log->properties['pages'])->toBe(1);
});

it('does not list a voided DV on the printed transmittal', function () {
    [$dv, , , $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Wrong amount typed'])->assertSessionHasNoErrors();

    $built = app(DvPrintService::class)->buildTransmittal(DvTransmittal::query()->firstOrFail());

    expect($built['rows'])->toBe(0);
});

it('refuses the transmittal to a user without dv.prepare', function () {
    [$dv, , , $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $transmittal = DvTransmittal::query()->firstOrFail();

    $this->actingAs(dvp_user('MMS Staff', 'encoder'))->get("/dv-finance/transmittals/{$transmittal->id}/print")->assertForbidden();
});

it('repeats the headings and the "Received By" line on every page and numbers the pages', function () {
    $rows = [];
    for ($i = 1; $i <= 60; $i++) {
        $rows[] = ['supplier' => 'Supplier number '.$i.' Pharmaceutical Trading Corporation', 'ors' => '02-206 443-2026-0'.$i, 'po' => 'PO 26/'.$i, 'amount_cents' => 123456 * $i, 'remarks' => $i % 7 === 0 ? 'RETURN' : ''];
    }

    $built = (new TransmittalForm(new Fonts(resource_path('fonts')), str_replace('\\', '/', public_path('images'))))->build([
        'title' => 'IAR Transmittal',
        'header' => array_values((array) config('mms.print.header_13', [])),
        'form' => (array) config('mms.dv.print.transmittal_form'),
        'date' => 'APRIL 16, 2026',
        'rows' => $rows,
    ], Paper::get('a4'));

    expect($built['pages'])->toBeGreaterThan(1)
        ->and(substr_count($built['html'], 'SUPPLIER'))->toBe($built['pages'])
        ->and(substr_count($built['html'], 'Received By'))->toBe($built['pages'])
        ->and($built['html'])->toContain('Page 1 of '.$built['pages'])
        ->and($built['warnings'])->toBe([]);
});

it('lists a DV that Finance returned and that is printed again with the remark RETURN on the later transmittal', function () {
    [$dv, , , $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();

    // What step 7.3 will do when Finance returns it: back to Draft (the sent time stays).
    $dv->refresh()->forceFill(['status' => DvStatus::Draft, 'printed_at' => null])->save();
    $this->travelTo(now()->addDay());

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();

    expect(DvTransmittal::query()->count())->toBe(2);
    $later = DvTransmittal::query()->orderByDesc('id')->firstOrFail();
    expect($later->vouchers()->firstOrFail()->pivot->remarks)->toBe('RETURN');
    expect(DvTransmittal::query()->orderBy('id')->firstOrFail()->vouchers()->firstOrFail()->pivot->remarks)->toBeNull();
});

// ---- send to Finance processing ---------------------------------------------------------------------------

it('refuses to send a DV that was not printed', function () {
    [$dv, , , $user] = dvp_made();

    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertForbidden();

    expect($dv->fresh()->status)->toBe(DvStatus::Draft);
});

it('sends a printed DV to Finance processing, sets the COA notice, fires the event and audits it', function () {
    Event::fake([DvSentToFinanceProcessing::class]);
    [$dv, , , $user] = dvp_made();

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();

    $dv->refresh();
    expect($dv->status)->toBe(DvStatus::ForFinanceProcessing)
        ->and($dv->sent_to_finance_at)->not->toBeNull()
        ->and($dv->sent_by)->toBe($user->id)
        ->and($dv->coa_email_pending_at)->not->toBeNull();

    Event::assertDispatched(DvSentToFinanceProcessing::class, fn ($e) => $e->voucher->is($dv));
    expect(Activity::query()->where('event', 'dv_sent_to_finance')->where('subject_id', $dv->id)->count())->toBe(1);
});

it('cannot send twice, cannot edit or void a sent DV, and a reprint changes nothing', function () {
    [$dv, , , $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();

    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertForbidden();
    $this->actingAs($user)->put("/dv-finance/vouchers/{$dv->id}", dvp_edit_payload($dv, ['remarks' => 'Too late']))->assertForbidden();
    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/void", ['reason' => 'Too late now'])->assertForbidden();

    $before = $dv->fresh()->printed_at;
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();

    expect($dv->fresh()->printed_at?->toIso8601String())->toBe($before?->toIso8601String())
        ->and(DvTransmittal::query()->firstOrFail()->vouchers()->count())->toBe(1);
});

it('refuses to send when the payment review stopped passing after the print', function () {
    [$dv, , $delivery, $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();

    $delivery->forceFill(['status' => DeliveryStatus::ForUploading])->save();

    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertForbidden();
    expect($dv->fresh()->status)->toBe(DvStatus::Draft);
});

it('refuses to send for a user without dv.prepare', function () {
    [$dv, , , $user] = dvp_made();
    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();

    $this->actingAs(dvp_user('MMS Staff', 'encoder'))->post("/dv-finance/vouchers/{$dv->id}/send")->assertForbidden();
});

it('shows the print and send buttons only when the server allows them', function () {
    [$dv, , , $user] = dvp_made();

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}")->assertInertia(fn ($page) => $page
        ->where('voucher.can.print', true)->where('voucher.can.send', false)->where('voucher.printed_at', null));

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}")->assertInertia(fn ($page) => $page
        ->where('voucher.can.send', true)->whereNot('voucher.printed_at', null));
});

// ---- the "Pending DVs" widget of the dashboard -----------------------------------------------------------

it('counts the pending DVs on the dashboard: not printed, ready to send, waiting for Finance', function () {
    [$dv, , , $user] = dvp_made();

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.pending_dvs', ['draft' => 1, 'ready_to_send' => 0, 'for_finance' => 0]));

    $this->actingAs($user)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.pending_dvs', ['draft' => 0, 'ready_to_send' => 1, 'for_finance' => 0]));

    $this->actingAs($user)->post("/dv-finance/vouchers/{$dv->id}/send")->assertSessionHasNoErrors();
    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('widgets.pending_dvs', ['draft' => 0, 'ready_to_send' => 0, 'for_finance' => 1]));
});

// ---- the signed transmittal (decision 90) -----------------------------------------------------------

function dvp_signed_file(): \Illuminate\Http\UploadedFile
{
    return \Illuminate\Http\UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nsigned");
}

it('keeps every signed copy of a transmittal and names the DVs added after it', function () {
    [$dv, , , $processor] = dvp_made();
    $this->actingAs($processor)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $transmittal = DvTransmittal::query()->sole();

    $this->post("/dv-finance/transmittals/{$transmittal->id}/signed", ['file' => dvp_signed_file()])->assertSessionHasNoErrors();
    $first = $transmittal->files()->sole();
    expect($first->voucher_ids)->toBe([$dv->id]);
    Storage::disk('local')->assertExists($first->path);
    $this->get("/dv-finance/transmittal-files/{$first->id}")->assertOk();

    [$later] = dvp_another();
    $this->actingAs($processor)->get("/dv-finance/vouchers/{$later->id}/print")->assertOk();

    $row = $this->get('/dv-finance/transmittals')->viewData('page')['props']['transmittals']['data'][0];
    expect($row['signed'][0]['missing'])->toBe([$later->number()]);

    $this->post("/dv-finance/transmittals/{$transmittal->id}/signed", ['file' => dvp_signed_file()]);
    expect($transmittal->files()->count())->toBe(2)
        ->and(Activity::query()->where('event', 'transmittal_signed_uploaded')->count())->toBe(2);
});

it('lets the Messenger upload the signed copy, and refuses a wrong file or a person outside DV', function () {
    [$dv, , , $processor] = dvp_made();
    $this->actingAs($processor)->get("/dv-finance/vouchers/{$dv->id}/print")->assertOk();
    $url = '/dv-finance/transmittals/'.DvTransmittal::query()->sole()->id.'/signed';

    $this->actingAs(dvp_user('MMS Staff', 'messenger'))->post($url, ['file' => dvp_signed_file()])->assertSessionHasNoErrors();
    $this->post($url, ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('x.pdf', 'not a pdf')])->assertSessionHasErrors('file');
    $this->actingAs(dvp_user('MMS Staff', 'encoder'))->post($url, ['file' => dvp_signed_file()])->assertForbidden();
});

// ---- payment monitoring (decision 91) ----------------------------------------------------------------

it('lists an unpaid delivery from day 45, marks it late after day 60 and drops it once paid', function () {
    [$dv, , $delivery, $processor] = dvp_made();
    $age = function (int $days) use ($delivery, $processor) {
        $delivery->forceFill(['date_received' => \App\Support\PoTiming::today()->copy()->subDays($days)->toDateString()])->save();

        return $this->actingAs($processor)->get('/dashboard')->viewData('page')['props']['widgets']['payment_age'];
    };

    expect($age(44)['total'])->toBe(0)
        ->and($age(45))->toMatchArray(['total' => 1, 'near' => 1, 'late' => 0])
        ->and($age(60))->toMatchArray(['near' => 1, 'late' => 0])
        ->and($age(61))->toMatchArray(['near' => 0, 'late' => 1])
        ->and($age(61)['rows'][0]['days'])->toBe(61);

    $dv->forceFill(['status' => \App\Enums\DvStatus::PaymentDisbursed])->save();

    expect($age(61)['total'])->toBe(0);
});
