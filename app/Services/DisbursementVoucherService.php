<?php

namespace App\Services;

use App\Enums\DvStatus;
use App\Events\DvSentToFinanceProcessing;
use App\Enums\PaymentReviewStatus;
use App\Exceptions\InvalidStatusTransition;
use App\Models\Delivery;
use App\Models\DisbursementVoucher;
use App\Models\DvDeduction;
use App\Models\DvTransmittal;
use App\Models\PaymentReview;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\DisplayTime;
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
            'can' => ['edit' => $can && $editReason === null, 'void' => $can && $voidReason === null, 'print' => $can && $printReason === null, 'send' => $can && $sendReason === null],
            'reasons' => ['edit' => $editReason, 'void' => $voidReason, 'print' => $printReason, 'send' => $sendReason],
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
            $dv->forceFill(['sent_to_finance_at' => $now, 'sent_by' => $actor->getKey(), 'coa_email_pending_at' => $now])->save();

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
            ->with(['vouchers.dvNumber'])
            ->orderByDesc('transmittal_date')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (DvTransmittal $t) => [
                'id' => $t->id,
                'date' => $t->transmittal_date->toDateString(),
                'count' => $t->vouchers->count(),
                'vouchers' => $t->vouchers->map(fn (DisbursementVoucher $v) => ['id' => $v->id, 'number' => $v->number(), 'remarks' => $v->pivot->remarks])->values()->all(),
            ]);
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
