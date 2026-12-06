<?php

namespace App\Models;

use App\Enums\DvStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Disbursement Voucher (step 7.2, Part 4 step 2). ONE PO, one or more of its deliveries, generated from a payment review that
 * was ready. Amount due and the invoice / IAR lists are DERIVED (see App\Support\DvAmountRule and the deliveries), never stored.
 *
 * @property int $id
 * @property int $payment_review_id
 * @property int|null $active_review_id
 * @property int $purchase_order_id
 * @property int $dv_number_id
 * @property DvStatus $status
 * @property Carbon $dv_date
 * @property string|null $fund_cluster
 * @property string|null $mode_of_payment
 * @property string|null $mode_other
 * @property string $payee_name
 * @property string|null $payee_address
 * @property string|null $payee_tin
 * @property string|null $pr_no
 * @property string $po_no
 * @property string|null $ors_burs_no
 * @property string|null $responsibility_center
 * @property string|null $mfo_pap
 * @property string|null $particulars
 * @property string|null $remarks
 * @property string $tax_type
 * @property string $supply_type
 * @property int $gross_cents
 * @property array<string, mixed>|null $tax_snapshot
 * @property string|null $accountant_name
 * @property string|null $accountant_position
 * @property string|null $approver_name
 * @property string|null $approver_position
 * @property bool $rule_provisional
 * @property Carbon|null $printed_at
 * @property Carbon|null $sent_to_finance_at
 * @property int|null $sent_by
 * @property Carbon|null $coa_email_pending_at
 * @property Carbon|null $received_by_finance_at
 * @property int|null $received_by
 * @property string|null $check_ada_no
 * @property Carbon|null $payment_date
 * @property string|null $bank_name_account
 * @property string|null $or_no
 * @property Carbon|null $or_date
 * @property string|null $jev_no
 * @property Carbon|null $disbursed_at
 * @property int|null $disbursed_by
 * @property Carbon|null $returned_at
 * @property int|null $returned_by
 * @property string|null $return_reason
 * @property int $created_by
 * @property string|null $void_reason
 * @property Carbon|null $voided_at
 *
 * Nothing is mass-assignable: every write goes through DisbursementVoucherService (forceFill), and the status changes only
 * through App\Support\StatusTransition::apply().
 */
class DisbursementVoucher extends Model
{
    protected $guarded = ['*'];

    protected $attributes = ['status' => 'draft', 'rule_provisional' => true];

    protected function casts(): array
    {
        return [
            'status' => DvStatus::class,
            'dv_date' => 'date:Y-m-d',
            'gross_cents' => 'integer',
            'tax_snapshot' => 'array',
            'rule_provisional' => 'boolean',
            'voided_at' => 'datetime',
            'printed_at' => 'datetime',
            'sent_to_finance_at' => 'datetime',
            'coa_email_pending_at' => 'datetime',
            'received_by_finance_at' => 'datetime',
            'payment_date' => 'date',
            'or_date' => 'date',
            'disbursed_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function paymentReview(): BelongsTo
    {
        return $this->belongsTo(PaymentReview::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function dvNumber(): BelongsTo
    {
        return $this->belongsTo(DvNumber::class, 'dv_number_id');
    }

    public function deliveries(): BelongsToMany
    {
        return $this->belongsToMany(Delivery::class, 'dv_deliveries')
            ->withPivot('active_delivery_id')
            ->withTimestamps()
            ->orderBy('deliveries.id');
    }

    public function handovers(): HasMany
    {
        return $this->hasMany(DvHandover::class)->orderBy('handed_at')->orderBy('id');
    }

    public function deductions(): HasMany
    {
        return $this->hasMany(DvDeduction::class)->orderBy('sort')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function transmittals(): BelongsToMany
    {
        return $this->belongsToMany(DvTransmittal::class, 'dv_transmittal_items')->withPivot('remarks')->withTimestamps();
    }

    /** The printed number, e.g. V-26-0001. */
    public function number(): string
    {
        $this->loadMissing('dvNumber');

        return (string) ($this->dvNumber?->number ?? '#'.$this->id);
    }

    public function auditLabel(): string
    {
        return 'DV '.$this->number();
    }
}
