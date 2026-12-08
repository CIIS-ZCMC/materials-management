<?php

namespace App\Support;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DvStatus;
use App\Models\Delivery;
use Illuminate\Support\Facades\DB;

/**
 * Step 7.3b: "paid or unpaid?" for each delivery of a PO, for the PO page "Payments" tab. DERIVED on every request, never stored.
 *
 * The deliveries that need payment are the same ones PoClosingRule::shouldBeClosed() looks at: not voided and with an active
 * delivered quantity above zero. A delivery is
 *   paid     on a DV that is in payment_disbursed
 *   on_dv    on a DV that is not voided and not yet paid (draft, for Finance, received, returned)
 *   no_dv    on no DV that is not voided
 * (a voided DV frees its deliveries, so it counts for nothing here). PoClosingRule's "unpaid" is exactly "not paid", and a test
 * (PoPaymentsTabTest) checks that the two never disagree.
 */
final class DeliveryPaymentState
{
    public const PAID = 'paid';

    public const ON_DV = 'on_dv';

    public const NO_DV = 'no_dv';

    /**
     * Two queries, however many deliveries the PO has.
     *
     * @return list<array{id: int, iar_number: string|null, invoice_no: string|null, amount: string, date_received: string, state: string, dv: array{id: int, number: string, status: string, status_label: string}|null}>
     */
    public static function forPo(int $poId): array
    {
        $deliveries = Delivery::query()
            ->where('purchase_order_id', $poId)
            ->where('status', '!=', DeliveryStatus::Voided->value)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('delivery_items')
                ->whereColumn('delivery_items.delivery_id', 'deliveries.id')
                ->where('delivery_items.status', DeliveryItemStatus::Active->value)
                ->where('delivery_items.quantity', '>', 0))
            ->orderBy('id')
            ->get();

        if ($deliveries->isEmpty()) {
            return [];
        }

        $links = DB::table('dv_deliveries')
            ->join('disbursement_vouchers', 'disbursement_vouchers.id', '=', 'dv_deliveries.disbursement_voucher_id')
            ->join('dv_numbers', 'dv_numbers.id', '=', 'disbursement_vouchers.dv_number_id')
            ->whereIn('dv_deliveries.delivery_id', $deliveries->pluck('id')->all())
            ->where('disbursement_vouchers.status', '!=', DvStatus::Voided->value)
            ->get(['dv_deliveries.delivery_id', 'disbursement_vouchers.id as dv_id', 'disbursement_vouchers.status', 'dv_numbers.number'])
            ->keyBy('delivery_id');

        return $deliveries->map(function (Delivery $d) use ($links): array {
            $link = $links->get($d->id);
            $status = $link ? DvStatus::from($link->status) : null;

            return [
                'id' => $d->id,
                'iar_number' => $d->iar_number,
                'invoice_no' => $d->invoice_no,
                'amount' => Money::format((int) $d->amount_cents),
                'date_received' => $d->date_received->toDateString(),
                'state' => $status === null ? self::NO_DV : ($status === DvStatus::PaymentDisbursed ? self::PAID : self::ON_DV),
                'dv' => $link ? ['id' => (int) $link->dv_id, 'number' => (string) $link->number, 'status' => $status->value, 'status_label' => $status->label()] : null,
            ];
        })->all();
    }
}
