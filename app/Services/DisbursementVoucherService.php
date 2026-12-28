<?php

namespace App\Services;

use App\Enums\DvStatus;
use App\Events\DvReturned;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use App\Support\PoClosingRule;
use App\Models\DvHandover;
use App\Events\DvSentToFinanceProcessing;
use App\Enums\PaymentReviewStatus;
use App\Exceptions\InvalidStatusTransition;
use App\Models\Delivery;
use App\Models\DisbursementVoucher;
use App\Models\DvDeduction;
use App\Models\DvTransmittal;
use App\Models\DvTransmittalFile;
use App\Models\PaymentReview;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\DisplayTime;
use App\Support\DeliveryPaymentState;
use App\Support\DvAmountRule;
use App\Support\DvNumberFormat;
use App\Support\DvPrintRule;
use App\Support\DvRule;
use App\Support\DvSignatoryRule;
use App\Support\Money;
use App\Support\PaymentReadinessRule;
use App\Support\StatusTransition;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step 7.2 (Part 4 step 2): generate, show, edit and void a Disbursement Voucher; list DVs and transmittals.
 *
 * Lock order (decision 64, after the PO row first of decision 59): PO, payment review, DV, the deliveries (lowest id first).
 * The DV number is reserved INSIDE the DV save (DvNumberService locks the series row after those). The rules are in
 * App\Support\DvRule and are asked again under the locks. Nothing here sends email or touches a PO or delivery status:
 * a DV only reads the deliveries and marks them as "on a DV" through dv_deliveries.
 */
class DisbursementVoucherService
{
    private const PER_PAGE = 15;

    public function __construct(private readonly DvNumberService $numbers) {}

    // ---- generate ---------------------------------------------------------------------------------

    /**
     * The "Generate DV" page: what the DV will pay, the suggested number and the choices.
     *
     * @return array<string, mixed>
     */
    public function generateForm(PaymentReview $review): array
    {
        $review->loadMissing(['purchaseOrder.supplier', 'deliveries']);
        $po = $review->purchaseOrder;
        $deliveries = $review->deliveries->sortBy('id')->values();
        $clusters = $deliveries->pluck('fund_cluster')->filter()->unique()->values();
        $suggestion = $this->numbers->suggest();

        return [
            'review' => ['id' => $review->id, 'state' => $this->stateOf($review)],
            'purchase_order' => ['id' => $po->id, 'po_number' => $po->po_number, 'supplier' => $po->supplier?->name],
            'deliveries' => $deliveries->map(fn (Delivery $d) => $this->deliveryRow($d))->all(),
            'gross' => Money::format((int) $deliveries->sum('amount_cents')),
            'defaults' => [
                'dv_date' => $this->today(),
                'dv_number' => $suggestion['number'],
                'fund_cluster' => $clusters->count() === 1 ? $clusters->first() : '',
            ],
            'options' => $this->options(),
            'provisional' => PaymentReadinessRule::provisional(),
        ];
    }

    /**
     * @param  array{tax_type: string, supply_type: string, with_retention?: bool, dv_number: string, dv_date: string, fund_cluster?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function generate(PaymentReview $review, array $data, User $actor): DisbursementVoucher
    {
        $this->checkChoices($data['tax_type'], $data['supply_type']);
        $withRetention = (bool) ($data['with_retention'] ?? false);
        $date = (string) $data['dv_date'];
        $year = (int) substr($date, 0, 4);

        try {
            return DB::transaction(function () use ($review, $data, $actor, $withRetention, $date, $year): DisbursementVoucher {
                [$po, $row, $deliveries] = $this->lockReview($review);

                if ($message = DvRule::generateBlockReason($row)) {
                    throw ValidationException::withMessages(['form' => $message]);
                }

                $gross = (int) $deliveries->sum('amount_cents');

                if ($gross <= 0) {
                    throw ValidationException::withMessages(['form' => 'The deliveries on this review have no Amount typed, so there is nothing to pay. Correct the Amount of the delivery first.']);
                }

                $rows = DvAmountRule::suggest($gross, $data['tax_type'], $data['supply_type'], $withRetention);
                $due = DvAmountRule::dueCents($gross, DvAmountRule::deductionsCents($rows));
                $accountant = DvSignatoryRule::accountant($gross, $due);
                $approver = DvSignatoryRule::approver();
                $clusters = $deliveries->pluck('fund_cluster')->filter()->unique()->values();
                $supplier = $po->supplier;
                $supply = DvAmountRule::supplyTypes()[$data['supply_type']];

                $number = $this->numbers->reserve($year, (string) $data['dv_number']);

                $dv = new DisbursementVoucher;
                $dv->forceFill([
                    'payment_review_id' => $row->id,
                    'active_review_id' => $row->id,
                    'purchase_order_id' => $po->id,
                    'dv_number_id' => $number->id,
                    'dv_date' => $date,
                    'fund_cluster' => $this->clean($data['fund_cluster'] ?? null, 50) ?? ($clusters->count() === 1 ? $clusters->first() : null),
                    'payee_name' => (string) ($supplier?->name ?? ''),
                    'payee_address' => $supplier?->address,
                    'payee_tin' => $supplier?->tin,
                    'pr_no' => $po->pr_no,
                    'po_no' => $po->po_number,
                    'particulars' => 'For payment of '.mb_strtoupper($supply['label']).' furnished by ZAMBOANGA CITY MEDICAL CENTER, as per supporting papers hereto attached.',
                    'tax_type' => $data['tax_type'],
                    'supply_type' => $data['supply_type'],
                    'gross_cents' => $gross,
                    'tax_snapshot' => DvAmountRule::snapshot($data['tax_type'], $data['supply_type'], $withRetention),
                    'accountant_name' => $accountant['name'],
                    'accountant_position' => $accountant['position'],
                    'approver_name' => $approver['name'],
                    'approver_position' => $approver['position'],
                    'rule_provisional' => PaymentReadinessRule::provisional() || (bool) config('mms.dv.provisional', true),
                    'created_by' => $actor->getKey(),
                ])->save();

                $number->forceFill(['disbursement_voucher_id' => $dv->id])->save();

                foreach ($deliveries as $delivery) {
                    $dv->deliveries()->attach($delivery->id, ['active_delivery_id' => $delivery->id]);
                }

                foreach ($rows as $i => $r) {
                    $this->newDeduction($dv, $r['kind'], $r['label'], $r['amount_cents'], 'suggested', $r['rate_bp'], $i + 1);
                }

                $dv->setRelation('dvNumber', $number);

                Audit::log(
                    event: 'dv_generated',
                    subject: $dv,
                    description: "Generated DV {$number->number} for PO {$po->po_number} from payment review #{$row->id}",
                    new: [
                        'dv_number' => $number->number,
                        'purchase_order' => $po->po_number,
                        'deliveries' => $deliveries->map(fn (Delivery $d) => "IAR {$d->iar_number}")->implode(', '),
                        'gross' => Money::php($gross),
                        'deductions' => $this->deductionText($rows),
                        'amount_due' => Money::php($due),
                    ],
                    extra: ['purchase_order_id' => $po->id, 'payment_review_id' => $row->id, 'rule_provisional' => $dv->rule_provisional],
                    causer: $actor,
                    log: 'dv',
                );

                return $dv;
            });
        } catch (UniqueConstraintViolationException) {
            // The database backstop: another request made a DV for this review or delivery a moment ago.
            throw ValidationException::withMessages(['form' => 'A DV was just generated for this review. Reload the page.']);
        }
    }

    // ---- show -------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function detail(DisbursementVoucher $dv, User $user): array
    {
        $dv->load(['dvNumber.series', 'purchaseOrder.supplier', 'deliveries', 'deductions', 'creator:id,name', 'voider:id,name', 'transmittals']);

        $deductions = $dv->deductions;
        $due = DvAmountRule::dueCents($dv->gross_cents, DvAmountRule::deductionsCents($deductions));
        $deliveriesTotal = (int) $dv->deliveries->sum('amount_cents');
        $editReason = DvRule::editBlockReason($dv);
        $voidReason = DvRule::voidBlockReason($dv);
        $can = $user->can('dv.prepare');

        // Step 7.2b: the readiness result is worked out once, and only for a Draft (nothing else needs it).
        $dv->loadMissing('paymentReview');
        $evaluation = $dv->status === DvStatus::Draft && $dv->paymentReview !== null ? PaymentReadinessRule::evaluate($dv->paymentReview) : null;
        $printReason = DvPrintRule::blockReason($dv, $evaluation);
        $sendReason = DvRule::sendBlockReason($dv, $evaluation);

        // Step 7.3a: the Finance steps
        $reasons7 = [
            'handover' => DvRule::handoverBlockReason($dv),
            'receive' => DvRule::receiveBlockReason($dv),
            'disburse' => DvRule::disburseBlockReason($dv),
            'return' => DvRule::returnBlockReason($dv),
            'reopen' => DvRule::reopenBlockReason($dv),
        ];
        $perm7 = ['handover' => 'dv.forward', 'receive' => 'finance.receive', 'disburse' => 'finance.mark-disbursed', 'return' => 'finance.return', 'reopen' => 'dv.prepare'];
        $can7 = [];
        foreach ($perm7 as $key => $permission) {
            $can7[$key] = $user->can($permission) && $reasons7[$key] === null;
        }
        $dv->loadMissing('handovers.recorder:id,name');
        $names = User::query()->whereIn('id', array_filter([$dv->received_by, $dv->disbursed_by, $dv->returned_by]))->pluck('name', 'id');

        return [
            'id' => $dv->id,
            'number' => $dv->number(),
            'number_year' => $dv->dvNumber?->series?->year,
            'status' => ['value' => $dv->status->value, 'label' => $dv->status->label()],
            'dv_date' => $dv->dv_date->toDateString(),
            'fund_cluster' => $dv->fund_cluster,
            'mode_of_payment' => $dv->mode_of_payment,
            'mode_other' => $dv->mode_other,
            'payee' => ['name' => $dv->payee_name, 'address' => $dv->payee_address, 'tin' => $dv->payee_tin],
            'pr_no' => $dv->pr_no,
            'po_no' => $dv->po_no,
            'ors_burs_no' => $dv->ors_burs_no,
            'responsibility_center' => $dv->responsibility_center,
            'mfo_pap' => $dv->mfo_pap,
            'particulars' => $dv->particulars,
            'remarks' => $dv->remarks,
            'tax_type' => $dv->tax_type,
            'supply_type' => $dv->supply_type,
            'gross' => Money::format($dv->gross_cents),
            'deductions' => $deductions->map(fn (DvDeduction $d) => [
                'kind' => $d->kind, 'label' => $d->label, 'amount' => Money::format($d->amount_cents), 'source' => $d->source, 'rate_bp' => $d->rate_bp,
            ])->values()->all(),
            'deductions_total' => Money::format(DvAmountRule::deductionsCents($deductions)),
            'amount_due' => Money::format($due),
            'accountant' => ['name' => $dv->accountant_name, 'position' => $dv->accountant_position],
            'approver' => ['name' => $dv->approver_name, 'position' => $dv->approver_position],
            'deliveries' => $dv->deliveries->map(fn (Delivery $d) => $this->deliveryRow($d))->values()->all(),
            'invoice_numbers' => $dv->deliveries->pluck('invoice_no')->filter()->unique()->values()->all(),
            'iar_numbers' => $dv->deliveries->pluck('iar_number')->filter()->values()->all(),
            'deliveries_total' => Money::format($deliveriesTotal),
            'gross_matches_deliveries' => $deliveriesTotal === $dv->gross_cents,
            'purchase_order' => ['id' => $dv->purchase_order_id, 'po_number' => $dv->po_no, 'supplier' => $dv->purchaseOrder?->supplier?->name],
            'review_id' => $dv->payment_review_id,
            'created_by' => $dv->creator?->name,
            'created_at' => DisplayTime::format($dv->created_at),
            'void' => $dv->status === DvStatus::Voided ? [
                'reason' => $dv->void_reason, 'by' => $dv->voider?->name, 'at' => $dv->voided_at ? DisplayTime::format($dv->voided_at) : null,
            ] : null,
            'transmittals' => $dv->transmittals->map(fn (DvTransmittal $t) => [
                'id' => $t->id, 'date' => $t->transmittal_date->toDateString(), 'remarks' => $t->pivot->remarks,
            ])->values()->all(),
            'provisional' => (bool) $dv->rule_provisional,
            'printed_at' => $dv->printed_at ? DisplayTime::format($dv->printed_at) : null,
            'sent_to_finance_at' => $dv->sent_to_finance_at ? DisplayTime::format($dv->sent_to_finance_at) : null,
            'coa_email_pending' => $dv->coa_email_pending_at !== null,
            'can' => ['edit' => $can && $editReason === null, 'void' => $can && $voidReason === null, 'print' => $can && $printReason === null, 'send' => $can && $sendReason === null] + $can7,
            'reasons' => ['edit' => $editReason, 'void' => $voidReason, 'print' => $printReason, 'send' => $sendReason] + $reasons7,
            'finance' => $this->financeBlock($dv, $names),
            'options' => $this->options(),
        ];
    }

    /** The DV of a review that is not voided, for the review page (a link and a number). @return array{id: int, number: string, status: array<string, string>}|null */
    public function activeForReview(PaymentReview $review): ?array
    {
        $dv = DisbursementVoucher::query()->with('dvNumber')->where('payment_review_id', $review->id)->where('status', '!=', DvStatus::Voided->value)->first();

        return $dv === null ? null : ['id' => $dv->id, 'number' => $dv->number(), 'status' => ['value' => $dv->status->value, 'label' => $dv->status->label()], 'printed' => $dv->printed_at !== null];
    }

    /** @return list<array{id: int, number: string, status: array<string, string>}> every DV of a PO, newest first (for the PO page) */
    public function forPo(PurchaseOrder $po): array
    {
        return DisbursementVoucher::query()->with('dvNumber')->where('purchase_order_id', $po->id)->orderByDesc('id')->get()
            ->map(fn (DisbursementVoucher $dv) => ['id' => $dv->id, 'number' => $dv->number(), 'status' => ['value' => $dv->status->value, 'label' => $dv->status->label()], 'printed' => $dv->printed_at !== null])
            ->all();
    }

    /**
     * The Finance part of a DV (step 7.3a): handovers, receipt, payment, return. ONE builder for the DV page and the PO "Payments" tab
     * (7.3b), so they cannot disagree. Needs `handovers.recorder` loaded; the names come from the caller (one query for many DVs).
     *
     * @param  \Illuminate\Support\Collection<int, string>  $names  user id => name for received_by, disbursed_by and returned_by
     * @return array<string, mixed>
     */
    private function financeBlock(DisbursementVoucher $dv, \Illuminate\Support\Collection $names): array
    {
        return [
            'handovers' => $dv->handovers->map(fn (DvHandover $h) => [
                'id' => $h->id,
                'handed_at' => DisplayTime::format($h->handed_at),
                'received_by_name' => $h->received_by_name,
                'remarks' => $h->remarks,
                'recorded_by' => $h->recorder?->name,
                'proof' => $h->proof_path ? ['kind' => $h->proof_kind, 'name' => $h->proof_name, 'url' => "/dv-finance/handovers/{$h->id}/proof"] : null,
            ])->values()->all(),
            'received' => $dv->received_by_finance_at ? ['at' => DisplayTime::format($dv->received_by_finance_at), 'by' => $names[$dv->received_by] ?? null] : null,
            'payment' => $dv->disbursed_at ? [
                'at' => DisplayTime::format($dv->disbursed_at),
                'by' => $names[$dv->disbursed_by] ?? null,
                'check_ada_no' => $dv->check_ada_no,
                'payment_date' => $dv->payment_date?->toDateString(),
                'bank_name_account' => $dv->bank_name_account,
                'or_no' => $dv->or_no,
                'or_date' => $dv->or_date?->toDateString(),
                'jev_no' => $dv->jev_no,
            ] : null,
            'returned' => $dv->returned_at ? ['at' => DisplayTime::format($dv->returned_at), 'by' => $names[$dv->returned_by] ?? null, 'reason' => $dv->return_reason] : null,
            'required' => array_values((array) config('mms.dv.finance.required', [])),
            'photo_enabled' => (bool) config('mms.dv.handover.photo_enabled'),
        ];
    }

    /**
     * Step 7.3b: the PO page "Payments" tab. Every DV of the PO (voided ones last), and a paid / unpaid mark per delivery. All DERIVED
     * on each request, nothing stored. Returns null when the person may not read DVs (the tab is then not drawn); the server decides,
     * React only draws. A constant number of queries however many DVs the PO has.
     *
     * @return array<string, mixed>|null
     */
    public function poPayments(PurchaseOrder $po, User $user): ?array
    {
        if (! $user->can('viewAny', DisbursementVoucher::class)) {
            return null;
        }

        $vouchers = DisbursementVoucher::query()
            ->with(['dvNumber', 'deliveries', 'deductions', 'handovers.recorder:id,name', 'voider:id,name'])
            ->where('purchase_order_id', $po->id)
            ->get()
            // newest first, but a voided DV (history) after the live ones
            ->sortBy([[fn (DisbursementVoucher $dv) => $dv->status === DvStatus::Voided ? 1 : 0, 'asc'], ['id', 'desc']])
            ->values();

        $names = User::query()
            ->whereIn('id', $vouchers->flatMap(fn (DisbursementVoucher $dv) => [$dv->received_by, $dv->disbursed_by, $dv->returned_by])->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        return [
            'vouchers' => $vouchers->map(function (DisbursementVoucher $dv) use ($names): array {
                $due = DvAmountRule::dueCents($dv->gross_cents, DvAmountRule::deductionsCents($dv->deductions));

                return [
                    'id' => $dv->id,
                    'number' => $dv->number(),
                    'status' => ['value' => $dv->status->value, 'label' => $dv->status->label()],
                    'dv_date' => $dv->dv_date->toDateString(),
                    'gross' => Money::format($dv->gross_cents),
                    'amount_due' => Money::format($due),
                    'iar_numbers' => $dv->deliveries->pluck('iar_number')->filter()->values()->all(),
                    'sent_to_finance_at' => $dv->sent_to_finance_at ? DisplayTime::format($dv->sent_to_finance_at) : null,
                    'void' => $dv->status === DvStatus::Voided ? [
                        'reason' => $dv->void_reason, 'by' => $dv->voider?->name, 'at' => $dv->voided_at ? DisplayTime::format($dv->voided_at) : null,
                    ] : null,
                    'finance' => $this->financeBlock($dv, $names),
                ];
            })->all(),
            'deliveries' => DeliveryPaymentState::forPo($po->id),
        ];
    }

    /**
     * Suggested deduction rows and the signatory for the form (a preview only; nothing is saved).
     *
     * @return array<string, mixed>
     */
    public function preview(int $grossCents, string $taxType, string $supplyType, bool $withRetention): array
    {
        $this->checkChoices($taxType, $supplyType);
        $rows = DvAmountRule::suggest($grossCents, $taxType, $supplyType, $withRetention);
        $due = DvAmountRule::dueCents($grossCents, DvAmountRule::deductionsCents($rows));

        return [
            'deductions' => array_map(fn (array $r) => ['kind' => $r['kind'], 'label' => $r['label'], 'amount' => Money::format($r['amount_cents']), 'source' => 'suggested'], $rows),
            'amount_due' => Money::format($due),
            'accountant' => DvSignatoryRule::accountant($grossCents, $due),
            'retention_default' => DvAmountRule::retentionDefault($supplyType),
        ];
    }

    // ---- edit -------------------------------------------------------------------------------------

    /**
     * Edits a DRAFT DV. With `resuggest` the deduction rows are replaced by new suggestions for the saved gross, tax type,
     * supply type and `with_retention`; otherwise `deductions` (kind, label, amount) are saved as typed.
     *
     * @param  array<string, mixed>  $data
     * @return bool true when something changed
     *
     * @throws ValidationException
     */
    public function update(DisbursementVoucher $voucher, array $data, User $actor): bool
    {
        $this->checkChoices((string) $data['tax_type'], (string) $data['supply_type']);

        return DB::transaction(function () use ($voucher, $data, $actor): bool {
            [$po, $dv, $deliveries] = $this->lockVoucher($voucher);

            if ($message = DvRule::editBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            $dv->load(['dvNumber.series', 'deductions']);
            $gross = Money::cents($data['gross']);

            if ($gross <= 0) {
                throw ValidationException::withMessages(['gross' => 'The gross amount must be more than zero.']);
            }

            $year = $dv->dvNumber->series->year;

            if ((int) substr((string) $data['dv_date'], 0, 4) !== $year) {
                throw ValidationException::withMessages(['dv_date' => "The date must be in {$year}, the year of DV number {$dv->dvNumber->number}."]);
            }

            if (($data['mode_of_payment'] ?? null) === 'others' && $this->clean($data['mode_other'] ?? null, 100) === null) {
                throw ValidationException::withMessages(['mode_other' => 'Say what the other mode of payment is.']);
            }

            $newRows = ! empty($data['resuggest'])
                ? array_map(fn (array $r) => $r + ['source' => 'suggested'], DvAmountRule::suggest($gross, $data['tax_type'], $data['supply_type'], (bool) ($data['with_retention'] ?? false)))
                : $this->typedRows($data['deductions'] ?? [], $gross, $data['tax_type'], $data['supply_type']);

            $due = DvAmountRule::dueCents($gross, DvAmountRule::deductionsCents($newRows));

            if ($due < 0) {
                throw ValidationException::withMessages(['deductions' => 'The deductions are more than the gross amount.']);
            }

            $accountant = DvSignatoryRule::accountant($gross, $due);

            $fields = [
                'dv_date' => (string) $data['dv_date'],
                'fund_cluster' => $this->clean($data['fund_cluster'] ?? null, 50),
                'mode_of_payment' => ($data['mode_of_payment'] ?? '') === '' ? null : $data['mode_of_payment'],
                'mode_other' => ($data['mode_of_payment'] ?? null) === 'others' ? $this->clean($data['mode_other'] ?? null, 100) : null,
                'payee_name' => $this->clean($data['payee_name'] ?? null, 255) ?? $dv->payee_name,
                'payee_address' => $this->clean($data['payee_address'] ?? null, 500),
                'payee_tin' => $this->clean($data['payee_tin'] ?? null, 50),
                'ors_burs_no' => $this->clean($data['ors_burs_no'] ?? null, 100),
                'responsibility_center' => $this->clean($data['responsibility_center'] ?? null, 100),
                'mfo_pap' => $this->clean($data['mfo_pap'] ?? null, 100),
                'particulars' => $this->clean($data['particulars'] ?? null, 2000),
                'remarks' => $this->clean($data['remarks'] ?? null, 500),
                'tax_type' => $data['tax_type'],
                'supply_type' => $data['supply_type'],
                'gross_cents' => $gross,
                'accountant_name' => $accountant['name'],
                'accountant_position' => $accountant['position'],
            ];

            $old = [];
            $new = [];

            foreach ($fields as $column => $value) {
                $before = $dv->getAttribute($column);
                $before = $before instanceof \DateTimeInterface ? $before->format('Y-m-d') : $before;

                if ($before !== $value && (string) $before !== (string) $value) {
                    [$label, $beforeText, $afterText] = $this->auditPair($column, $before, $value);
                    $old[$label] = $beforeText;
                    $new[$label] = $afterText;
                }
            }

            $oldRows = $dv->deductions->map(fn (DvDeduction $d) => ['kind' => $d->kind, 'label' => $d->label, 'amount_cents' => $d->amount_cents])->all();
            $sameRows = $oldRows === array_map(fn (array $r) => ['kind' => $r['kind'], 'label' => $r['label'], 'amount_cents' => $r['amount_cents']], $newRows);

            if (! $sameRows) {
                $old['deductions'] = $this->deductionText($oldRows);
                $new['deductions'] = $this->deductionText($newRows);
            }

            if ($old === [] && $new === []) {
                return false;
            }

            // Step 7.2b: an edited DV is no longer the printed copy: print it again before it is sent.
            $printCleared = $dv->printed_at !== null;

            $dv->forceFill($fields + [
                'printed_at' => null,
                'updated_by' => $actor->getKey(),
                'tax_snapshot' => DvAmountRule::snapshot($data['tax_type'], $data['supply_type'], (bool) ($data['with_retention'] ?? ($dv->tax_snapshot['with_retention'] ?? false))),
            ])->save();

            if (! $sameRows) {
                DvDeduction::query()->where('disbursement_voucher_id', $dv->id)->delete();

                foreach ($newRows as $i => $r) {
                    $this->newDeduction($dv, $r['kind'], $r['label'], $r['amount_cents'], $r['source'] ?? 'typed', $r['rate_bp'] ?? null, $i + 1);
                }
            }

            $new['amount_due'] = Money::php($due);

            Audit::log(
                event: 'dv_updated',
                subject: $dv,
                description: "Edited DV {$dv->number()}",
                old: $old,
                new: $new,
                extra: ['purchase_order_id' => $po->id] + ($printCleared ? ['print_cleared' => true] : []),
                causer: $actor,
                log: 'dv',
            );

            return true;
        });
    }

    // ---- step 7.3a: handover and the Finance steps (D10, D11) -------------------------------------

    /**
     * The Messenger records the handover of the DV package: when, who received it at Finance (typed), remarks and an OPTIONAL proof
     * (a scan of the signed copy, or a photo while config dv.handover.photo_enabled is on). Record only: NO status change.
     *
     * @param  array{handed_at: \DateTimeInterface|string, received_by_name: string, remarks?: string|null, proof_kind?: string|null}  $data
     */
    public function recordHandover(DisbursementVoucher $voucher, array $data, ?UploadedFile $proof, User $actor): DvHandover
    {
        // The time is typed in the office's clock (display timezone); it is stored in the application timezone like every other time.
        $handedAt = \Illuminate\Support\Carbon::parse((string) $data['handed_at'], (string) config('mms.display_timezone', 'Asia/Manila'))->setTimezone((string) config('app.timezone'));

        if ($handedAt->isAfter(now()->addMinutes(5))) {
            throw ValidationException::withMessages(['handed_at' => 'The handover cannot be in the future.']);
        }

        $data['handed_at'] = $handedAt;
        $kind = $proof ? (string) ($data['proof_kind'] ?? 'scan') : null;
        $stored = $proof ? $this->checkProof($proof, $kind) : null;
        $written = null;

        try {
            return DB::transaction(function () use ($voucher, $data, $proof, $kind, $stored, $actor, &$written): DvHandover {
                [$po, $dv] = $this->lockVoucher($voucher);

                if ($message = DvRule::handoverBlockReason($dv)) {
                    throw ValidationException::withMessages(['form' => $message]);
                }

                $row = new DvHandover;
                $fill = [
                    'disbursement_voucher_id' => $dv->id,
                    'handed_at' => $data['handed_at'],
                    'received_by_name' => trim((string) $data['received_by_name']),
                    'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null,
                    'recorded_by' => $actor->getKey(),
                ];

                if ($proof && $stored) {
                    $written = 'dv-handovers/'.$dv->id.'/'.Str::uuid().'.'.$stored;
                    Storage::disk('local')->put($written, (string) file_get_contents($proof->getRealPath()));
                    $fill += [
                        'proof_kind' => $kind,
                        'proof_path' => $written,
                        'proof_name' => mb_substr(preg_replace('/[^\p{L}\p{N}._ -]+/u', '', $proof->getClientOriginalName()) ?: 'proof.'.$stored, 0, 200),
                        'proof_mime' => ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][$stored],
                        'proof_size' => (int) $proof->getSize(),
                    ];
                }

                $row->forceFill($fill)->save();

                Audit::log(
                    event: 'dv_handover_recorded',
                    subject: $dv,
                    description: "Recorded the handover of DV {$dv->number()} to {$row->received_by_name}",
                    extra: ['purchase_order_id' => $po->id, 'handover_id' => $row->id, 'proof' => $kind ?? 'none'],
                    causer: $actor,
                    log: 'dv',
                );

                return $row;
            });
        } catch (\Throwable $e) {
            if ($written !== null) {
                Storage::disk('local')->delete($written); // the row was not saved: do not leave an orphan file
            }

            throw $e;
        }
    }

    /** Finance confirms receipt (manual button; the eSignature is not built). for_finance_processing -> received_by_finance. */
    public function confirmReceipt(DisbursementVoucher $voucher, User $actor): DisbursementVoucher
    {
        return DB::transaction(function () use ($voucher, $actor): DisbursementVoucher {
            [$po, $dv] = $this->lockVoucher($voucher);

            if ($message = DvRule::receiveBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            $this->move($dv, DvStatus::ReceivedByFinance, null, ['purchase_order_id' => $po->id, 'dv_id' => $dv->id]);
            $dv->forceFill(['received_by_finance_at' => now(), 'received_by' => $actor->getKey()])->save();

            Audit::log(event: 'dv_received_by_finance', subject: $dv, description: "Finance received DV {$dv->number()}", extra: ['purchase_order_id' => $po->id], causer: $actor, log: 'dv');

            return $dv;
        });
    }

    /**
     * The Cashier marks the payment disbursed with the data of section E (D11). Required fields: config dv.finance.required.
     * received_by_finance -> payment_disbursed, then the PO closing rule runs in the same transaction (D13).
     *
     * @param  array<string, mixed>  $data  check_ada_no, payment_date, bank_name_account, or_no, or_date, jev_no
     */
    public function markDisbursed(DisbursementVoucher $voucher, array $data, User $actor): DisbursementVoucher
    {
        $clean = [];
        foreach (['check_ada_no', 'bank_name_account', 'or_no', 'jev_no'] as $key) {
            $clean[$key] = filled($data[$key] ?? null) ? trim((string) $data[$key]) : null;
        }
        foreach (['payment_date', 'or_date'] as $key) {
            $clean[$key] = filled($data[$key] ?? null) ? (string) $data[$key] : null;
        }

        $errors = [];
        foreach ((array) config('mms.dv.finance.required', []) as $key) {
            if (($clean[$key] ?? null) === null) {
                $errors[$key] = 'This field is required to mark the payment as disbursed.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($voucher, $clean, $actor): DisbursementVoucher {
            [$po, $dv] = $this->lockVoucher($voucher);

            if ($message = DvRule::disburseBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            $this->move($dv, DvStatus::PaymentDisbursed, null, ['purchase_order_id' => $po->id, 'dv_id' => $dv->id]);
            $dv->forceFill($clean + ['disbursed_at' => now(), 'disbursed_by' => $actor->getKey()])->save();

            $closed = PoClosingRule::sync($po); // D13: a fully delivered and fully paid PO closes here

            Audit::log(
                event: 'dv_payment_disbursed',
                subject: $dv,
                description: "Payment disbursed for DV {$dv->number()}",
                extra: ['purchase_order_id' => $po->id, 'check_ada_no' => $clean['check_ada_no'], 'po_closed' => $closed],
                causer: $actor,
                log: 'dv',
            );

            return $dv;
        });
    }

    /** Finance returns the DV with remarks (5 to 500 characters). received_by_finance -> returned. Event DvReturned, no email. */
    public function returnToProcessor(DisbursementVoucher $voucher, string $reason, User $actor): DisbursementVoucher
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of 5 to 500 characters.']);
        }

        return DB::transaction(function () use ($voucher, $reason, $actor): DisbursementVoucher {
            [$po, $dv] = $this->lockVoucher($voucher);

            if ($message = DvRule::returnBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            $this->move($dv, DvStatus::Returned, $reason, ['purchase_order_id' => $po->id, 'dv_id' => $dv->id]);
            $dv->forceFill(['returned_at' => now(), 'returned_by' => $actor->getKey(), 'return_reason' => $reason])->save();

            PoClosingRule::sync($po); // D13 (a returned DV is not a paid DV)

            Audit::log(event: 'dv_returned', subject: $dv, description: "Finance returned DV {$dv->number()}", reason: $reason, extra: ['purchase_order_id' => $po->id], causer: $actor, log: 'dv');

            DB::afterCommit(fn () => DvReturned::dispatch($dv, $actor, $reason));

            return $dv;
        });
    }

    /** The DV Processor takes a returned DV back as a draft. It must be printed again (printed_at cleared); the RETURN remark follows from sent_to_finance_at. */
    public function reopenAsDraft(DisbursementVoucher $voucher, User $actor): DisbursementVoucher
    {
        return DB::transaction(function () use ($voucher, $actor): DisbursementVoucher {
            [$po, $dv] = $this->lockVoucher($voucher);

            if ($message = DvRule::reopenBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            $this->move($dv, DvStatus::Draft, null, ['purchase_order_id' => $po->id, 'dv_id' => $dv->id]);
            $dv->forceFill(['printed_at' => null, 'updated_by' => $actor->getKey()])->save();

            Audit::log(event: 'dv_reopened', subject: $dv, description: "Reopened DV {$dv->number()} as a draft after Finance returned it", extra: ['purchase_order_id' => $po->id], causer: $actor, log: 'dv');

            return $dv;
        });
    }

    /** One status move through StatusTransition, with its message shown as a form error. */
    private function move(DisbursementVoucher $dv, DvStatus $to, ?string $reason, array $extra): void
    {
        try {
            StatusTransition::apply($dv, 'status', $to, reason: $reason, extra: $extra, log: 'dv');
        } catch (InvalidStatusTransition $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }
    }

    /**
     * Looks at the proof file's CONTENT (not its name) and the switches of config dv.handover. Returns pdf, jpg or png.
     *
     * @throws ValidationException
     */
    private function checkProof(UploadedFile $file, ?string $kind): string
    {
        if (! in_array($kind, ['scan', 'photo'], true)) {
            throw ValidationException::withMessages(['proof' => 'Choose whether the file is a scan of the signed copy or a photo.']);
        }
        if ($kind === 'photo' && ! config('mms.dv.handover.photo_enabled')) {
            throw ValidationException::withMessages(['proof' => 'Photo proof is switched off until the DPU clears it. Upload a scan of the signed copy instead, or record the handover without a file.']);
        }
        if ($kind === 'scan' && ! config('mms.dv.handover.signature_scan')) {
            throw ValidationException::withMessages(['proof' => 'Uploading a scan of the signed copy is switched off.']);
        }
        if ($file->getSize() > ((int) config('mms.uploads.max_size_kb')) * 1024) {
            throw ValidationException::withMessages(['proof' => 'The file is too large (limit '.((int) config('mms.uploads.max_size_kb') / 1024).' MB).']);
        }

        $head = (string) @file_get_contents((string) $file->getRealPath(), false, null, 0, 1024);

        $type = match (true) {
            str_contains($head, '%PDF-') => 'pdf',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($head, "\x89PNG\r\n\x1A\x0A") => 'png',
            default => null,
        };

        if ($type === null || ($kind === 'photo' && $type === 'pdf')) {
            throw ValidationException::withMessages(['proof' => $kind === 'photo' ? 'A photo must be a JPG or PNG picture.' : 'The proof must be a PDF, JPG or PNG file.']);
        }

        return $type;
    }

    /** The stored proof of a handover, streamed (never a public URL). */
    public function proofResponse(DvHandover $handover): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($handover->proof_path && Storage::disk('local')->exists($handover->proof_path), 404);

        return Storage::disk('local')->response($handover->proof_path, $handover->proof_name ?: 'proof', [
            'Content-Type' => (string) $handover->proof_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ---- send to Finance processing (step 7.2b) ---------------------------------------------------

    /**
     * "Send to Finance processing": Draft -> For Finance processing. Allowed only for a printed, unedited Draft DV whose payment review
     * still passes (DvRule::sendBlockReason, asked again under the locks). Dispatches DvSentToFinanceProcessing after the commit and
     * sets the pending notice "email the DV files and the transmittal to COA" (decision 9: no email is sent here).
     */
    public function sendToFinance(DisbursementVoucher $voucher, User $actor): DisbursementVoucher
    {
        return DB::transaction(function () use ($voucher, $actor): DisbursementVoucher {
            [$po, $dv] = $this->lockVoucher($voucher);

            if ($message = DvRule::sendBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            try {
                StatusTransition::apply($dv, 'status', DvStatus::ForFinanceProcessing, extra: ['purchase_order_id' => $po->id, 'dv_id' => $dv->id], log: 'dv');
            } catch (InvalidStatusTransition $e) {
                throw ValidationException::withMessages(['form' => $e->getMessage()]);
            }

            $now = now();
            // Step 7.3a: a DV sent AGAIN after a return starts the Finance steps afresh (the audit trail keeps the history).
            $dv->forceFill([
                'sent_to_finance_at' => $now, 'sent_by' => $actor->getKey(), 'coa_email_pending_at' => $now,
                'received_by_finance_at' => null, 'received_by' => null, 'returned_at' => null, 'returned_by' => null, 'return_reason' => null,
            ])->save();

            Audit::log(
                event: 'dv_sent_to_finance',
                subject: $dv,
                description: "Sent DV {$dv->number()} to Finance processing",
                extra: ['purchase_order_id' => $po->id, 'coa_email' => 'pending (no email is sent yet)'],
                causer: $actor,
                log: 'dv',
            );

            DB::afterCommit(fn () => DvSentToFinanceProcessing::dispatch($dv, $actor));

            return $dv;
        });
    }

    // ---- void -------------------------------------------------------------------------------------

    /**
     * Voids a Draft or Returned DV. The number is voided with it (never reused); the review and the deliveries are free again
     * (the unique columns are cleared). The status change is written by StatusTransition::apply() (log "dv").
     *
     * @throws ValidationException
     */
    public function void(DisbursementVoucher $voucher, string $reason, User $actor): DisbursementVoucher
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of 5 to 500 characters.']);
        }

        return DB::transaction(function () use ($voucher, $reason, $actor): DisbursementVoucher {
            [$po, $dv] = $this->lockVoucher($voucher);

            if ($message = DvRule::voidBlockReason($dv)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            try {
                StatusTransition::apply($dv, 'status', DvStatus::Voided, reason: $reason, extra: ['purchase_order_id' => $po->id, 'dv_id' => $dv->id], log: 'dv');
            } catch (InvalidStatusTransition $e) {
                throw ValidationException::withMessages(['form' => $e->getMessage()]);
            }

            $dv->forceFill(['active_review_id' => null, 'void_reason' => $reason, 'voided_by' => $actor->getKey(), 'voided_at' => now()])->save();

            DB::table('dv_deliveries')->where('disbursement_voucher_id', $dv->id)->update(['active_delivery_id' => null]);

            $this->numbers->void($dv->dvNumber()->firstOrFail(), $reason);

            PoClosingRule::sync($po); // D13

            Audit::log(
                event: 'dv_voided',
                subject: $dv,
                description: "Voided DV {$dv->number()}",
                reason: $reason,
                extra: ['purchase_order_id' => $po->id, 'payment_review_id' => $dv->payment_review_id],
                causer: $actor,
                log: 'dv',
            );

            return $dv;
        });
    }

    // ---- lists ------------------------------------------------------------------------------------

    /** @param  array{search?: string, status?: string}  $filters */
    public function list(array $filters): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? '');

        $query = DisbursementVoucher::query()
            ->with(['dvNumber', 'creator:id,name'])
            ->withSum('deductions as deductions_sum', 'amount_cents')
            ->orderByDesc('id');

        if (DvStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('po_no', 'like', $like)
                ->orWhere('payee_name', 'like', $like)
                ->orWhere('ors_burs_no', 'like', $like)
                ->orWhereHas('dvNumber', fn ($n) => $n->where('number', 'like', $like)));
        }

        return $query->paginate(self::PER_PAGE)->withQueryString()->through(fn (DisbursementVoucher $dv) => [
            'id' => $dv->id,
            'number' => $dv->number(),
            'status' => ['value' => $dv->status->value, 'label' => $dv->status->label()],
            'po_id' => $dv->purchase_order_id,
            'po_no' => $dv->po_no,
            'payee' => $dv->payee_name,
            'dv_date' => $dv->dv_date->toDateString(),
            'gross' => Money::format($dv->gross_cents),
            'amount_due' => Money::format($dv->gross_cents - (int) $dv->deductions_sum),
            'created_by' => $dv->creator?->name,
        ]);
    }

    public function transmittals(): LengthAwarePaginator
    {
        return DvTransmittal::query()
            ->with(['vouchers.dvNumber', 'files.uploader:id,name'])
            ->orderByDesc('transmittal_date')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (DvTransmittal $t) => [
                'id' => $t->id,
                'date' => $t->transmittal_date->toDateString(),
                'count' => $t->vouchers->count(),
                'vouchers' => $t->vouchers->map(fn (DisbursementVoucher $v) => ['id' => $v->id, 'number' => $v->number(), 'remarks' => $v->pivot->remarks])->values()->all(),
                'signed' => $t->files->map(fn (DvTransmittalFile $f) => [
                    'id' => $f->id,
                    'name' => $f->name,
                    'uploaded_by' => $f->uploader?->name,
                    'uploaded_at' => DisplayTime::format($f->created_at),
                    'url' => "/dv-finance/transmittal-files/{$f->id}",
                    // DVs on the list now that were not on it when this copy was uploaded (voided ones are not printed).
                    'missing' => $t->vouchers
                        ->filter(fn (DisbursementVoucher $v) => $v->status !== DvStatus::Voided && ! in_array($v->id, $f->voucher_ids, true))
                        ->map(fn (DisbursementVoucher $v) => $v->number())->values()->all(),
                ])->all(),
            ]);
    }

    // ---- the signed transmittal (decision 90) ------------------------------------------------------

    public function uploadSignedTransmittal(DvTransmittal $transmittal, UploadedFile $file, User $actor): DvTransmittalFile
    {
        $type = $this->checkSignedCopy($file);
        $written = 'dv-transmittals/'.$transmittal->id.'/'.Str::uuid().'.'.$type;

        try {
            return DB::transaction(function () use ($transmittal, $file, $actor, $type, $written): DvTransmittalFile {
                $locked = DvTransmittal::query()->lockForUpdate()->findOrFail($transmittal->id);
                $ids = $locked->vouchers()->where('disbursement_vouchers.status', '!=', DvStatus::Voided->value)
                    ->pluck('disbursement_vouchers.id')->map(fn ($id) => (int) $id)->all();

                if ($ids === []) {
                    throw ValidationException::withMessages(['file' => 'Every DV on this transmittal is voided, so there is nothing to sign.']);
                }

                Storage::disk('local')->put($written, (string) file_get_contents($file->getRealPath()));

                $row = new DvTransmittalFile;
                $row->forceFill([
                    'dv_transmittal_id' => $locked->id,
                    'path' => $written,
                    'name' => mb_substr(preg_replace('/[^\p{L}\p{N}._ -]+/u', '', $file->getClientOriginalName()) ?: 'transmittal.'.$type, 0, 200),
                    'mime' => ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][$type],
                    'size' => (int) $file->getSize(),
                    'voucher_ids' => $ids,
                    'uploaded_by' => $actor->getKey(),
                ])->save();

                Audit::log(
                    event: 'transmittal_signed_uploaded',
                    subject: $locked,
                    description: 'Uploaded the signed IAR transmittal of '.$locked->transmittal_date->toDateString(),
                    extra: ['file_id' => $row->id, 'dv_ids' => $ids],
                    causer: $actor,
                    log: 'dv',
                );

                return $row;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($written); // the row was not saved: do not leave an orphan file

            throw $e;
        }
    }

    /** Streamed from the private disk, never a public URL. */
    public function signedTransmittalResponse(DvTransmittalFile $file): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->response($file->path, $file->name, [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The type is read from the file's content, not its name. */
    private function checkSignedCopy(UploadedFile $file): string
    {
        $maxKb = (int) config('mms.uploads.max_size_kb');

        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => 'The file is too large (limit '.($maxKb / 1024).' MB).']);
        }

        $head = (string) @file_get_contents((string) $file->getRealPath(), false, null, 0, 1024);

        return match (true) {
            str_contains($head, '%PDF-') => 'pdf',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($head, "\x89PNG\r\n\x1A\x0A") => 'png',
            default => throw ValidationException::withMessages(['file' => 'The signed copy must be a PDF, JPG or PNG file.']),
        };
    }

    /** Step 9.1c: DVs for Finance processing with no handover since the last send (one query). */
    public function countAwaitingHandover(): int
    {
        return DisbursementVoucher::query()
            ->where('status', DvStatus::ForFinanceProcessing->value)
            ->whereDoesntHave('handovers', fn ($h) => $h->whereColumn('dv_handovers.created_at', '>=', 'disbursement_vouchers.sent_to_finance_at'))
            ->count();
    }

    /** @return array<string, int> status value => number of DVs (for the dashboard) */
    public function countsByStatus(): array
    {
        return DisbursementVoucher::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }

    // ---- internals --------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'tax_types' => collect(DvAmountRule::taxTypes())->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'supply_types' => collect(DvAmountRule::supplyTypes())->map(fn (array $t, string $value) => [
                'value' => $value, 'label' => $t['label'], 'retention_default' => $t['retention_default'],
            ])->values()->all(),
            'modes_of_payment' => collect((array) config('mms.dv.modes_of_payment', []))->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values()->all(),
            'number_example' => DvNumberFormat::format($this->numbers->currentYear(), 1),
        ];
    }

    /** @return array{value: string, label: string} */
    private function stateOf(PaymentReview $review): array
    {
        $state = PaymentReadinessRule::evaluate($review)['state'];

        return ['value' => $state, 'label' => PaymentReadinessRule::stateLabel($state)];
    }

    /** @return array<string, mixed> */
    private function deliveryRow(Delivery $d): array
    {
        return [
            'id' => $d->id,
            'iar_number' => $d->iar_number,
            'invoice_no' => $d->invoice_no,
            'amount' => Money::format((int) $d->amount_cents),
            'date_received' => $d->date_received->toDateString(),
            'fund_cluster' => $d->fund_cluster,
        ];
    }

    private function today(): string
    {
        return now()->setTimezone((string) config('mms.display_timezone', 'Asia/Manila'))->toDateString();
    }

    private function clean(mixed $value, int $max): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @throws ValidationException */
    private function checkChoices(string $taxType, string $supplyType): void
    {
        $errors = [];

        if (! array_key_exists($taxType, DvAmountRule::taxTypes())) {
            $errors['tax_type'] = 'Choose a tax type from the list.';
        }

        if (! array_key_exists($supplyType, DvAmountRule::supplyTypes())) {
            $errors['supply_type'] = 'Choose a type of supplies from the list.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Typed rows: whole centavos, never negative. A row that equals a suggestion for the saved gross keeps "suggested"; any other is "typed".
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{kind: string, label: string, amount_cents: int, source: string, rate_bp: int|null}>
     */
    private function typedRows(array $rows, int $gross, string $taxType, string $supplyType): array
    {
        $suggested = collect(DvAmountRule::suggest($gross, $taxType, $supplyType, true))->keyBy(fn (array $r) => $r['kind'].'|'.$r['label'].'|'.$r['amount_cents']);
        $out = [];

        foreach (array_values($rows) as $i => $row) {
            $label = $this->clean($row['label'] ?? null, 100);
            $cents = Money::cents($row['amount'] ?? 0);
            $kind = in_array($row['kind'] ?? 'other', DvDeduction::KINDS, true) ? $row['kind'] : 'other';

            if ($label === null) {
                throw ValidationException::withMessages(["deductions.{$i}.label" => 'Write what this deduction is for.']);
            }

            if ($cents < 0) {
                throw ValidationException::withMessages(["deductions.{$i}.amount" => 'A deduction cannot be negative.']);
            }

            $hit = $suggested->get($kind.'|'.$label.'|'.$cents);
            $out[] = ['kind' => $kind, 'label' => $label, 'amount_cents' => $cents, 'source' => $hit ? 'suggested' : 'typed', 'rate_bp' => $hit['rate_bp'] ?? null];
        }

        return $out;
    }

    private function newDeduction(DisbursementVoucher $dv, string $kind, string $label, int $cents, string $source, ?int $rateBp, int $sort): void
    {
        $row = new DvDeduction;
        $row->forceFill([
            'disbursement_voucher_id' => $dv->id, 'kind' => $kind, 'label' => $label, 'amount_cents' => $cents,
            'source' => $source, 'rate_bp' => $rateBp, 'sort' => $sort,
        ])->save();
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function deductionText(array $rows): string
    {
        return $rows === [] ? 'none' : collect($rows)->map(fn (array $r) => $r['label'].': '.Money::php((int) $r['amount_cents']))->implode('; ');
    }

    /** @return array{0: string, 1: string, 2: string} audit label, text before, text after */
    private function auditPair(string $column, mixed $before, mixed $after): array
    {
        $labels = (array) config('mms.audit.fields', []);
        $key = match ($column) {
            'gross_cents' => 'gross',
            'accountant_name' => 'accountant',
            default => $column,
        };
        $format = fn ($v) => $column === 'gross_cents' ? Money::php((int) $v) : (($v === null || $v === '') ? '(empty)' : (string) $v);

        return [$labels[$key] ?? $key, $format($before), $format($after)];
    }

    /**
     * PO row first, then the review row, then its delivery rows (lowest id first), all locked.
     *
     * @return array{0: PurchaseOrder, 1: PaymentReview, 2: \Illuminate\Database\Eloquent\Collection<int, Delivery>}
     */
    private function lockReview(PaymentReview $review): array
    {
        $poId = PaymentReview::query()->whereKey($review->getKey())->value('purchase_order_id');
        $po = PurchaseOrder::query()->whereKey($poId)->lockForUpdate()->firstOrFail();
        $row = PaymentReview::query()->whereKey($review->getKey())->lockForUpdate()->firstOrFail();
        $ids = DB::table('payment_review_deliveries')->where('payment_review_id', $row->id)->orderBy('delivery_id')->pluck('delivery_id')->all();
        $deliveries = Delivery::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

        $po->loadMissing('supplier');
        $row->setRelation('purchaseOrder', $po);

        if ($row->status === PaymentReviewStatus::Voided) {
            throw ValidationException::withMessages(['form' => 'This payment review was voided and can no longer be changed.']);
        }

        return [$po, $row, $deliveries];
    }

    /**
     * PO row first, then the review row, then the DV row, then its delivery rows (lowest id first), all locked.
     *
     * @return array{0: PurchaseOrder, 1: DisbursementVoucher, 2: \Illuminate\Database\Eloquent\Collection<int, Delivery>}
     */
    private function lockVoucher(DisbursementVoucher $voucher): array
    {
        $poId = DisbursementVoucher::query()->whereKey($voucher->getKey())->value('purchase_order_id');
        $po = PurchaseOrder::query()->whereKey($poId)->lockForUpdate()->firstOrFail();
        $reviewId = DisbursementVoucher::query()->whereKey($voucher->getKey())->value('payment_review_id');
        PaymentReview::query()->whereKey($reviewId)->lockForUpdate()->first();
        $dv = DisbursementVoucher::query()->whereKey($voucher->getKey())->lockForUpdate()->firstOrFail();
        $ids = DB::table('dv_deliveries')->where('disbursement_voucher_id', $dv->id)->orderBy('delivery_id')->pluck('delivery_id')->all();
        $deliveries = Delivery::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

        return [$po, $dv, $deliveries];
    }
}
