import { Link } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import type { FinanceData } from '@/components/dv-finance/finance-card';
import { orDash } from '@/components/purchase-orders/po-format';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';

// Step 7.3b: the "Payments" tab of the PO page. DISPLAY ONLY: every DV of this PO with its Finance steps, and a paid / unpaid mark per
// delivery. The server works it all out (DisbursementVoucherService::poPayments, DeliveryPaymentState) and sends it only to people who
// may read DVs; every action stays on the DV page, which each DV links to.
export type PoPaymentDelivery = {
    id: number;
    iar_number: string | null;
    invoice_no: string | null;
    amount: string;
    date_received: string;
    state: 'paid' | 'on_dv' | 'no_dv';
    dv: { id: number; number: string; status: string; status_label: string } | null;
};

export type PoPaymentVoucher = {
    id: number;
    number: string;
    status: { value: string; label: string };
    dv_date: string;
    gross: string;
    amount_due: string;
    iar_numbers: string[];
    sent_to_finance_at: string | null;
    void: { reason: string | null; by: string | null; at: string | null } | null;
    finance: FinanceData;
};

export type PoPaymentsData = {
    vouchers: PoPaymentVoucher[];
    deliveries: PoPaymentDelivery[];
};

const PAID_CLASS = 'border-transparent bg-[#0f8a3e] text-white';

function statusBadge(value: string, label: string) {
    if (value === 'payment_disbursed') {
        return <Badge className={PAID_CLASS}>{label}</Badge>;
    }

    if (value === 'returned') {
        return <Badge variant="destructive">{label}</Badge>;
    }

    return <Badge variant="secondary">{label}</Badge>;
}

function DeliveryMark({ delivery }: { delivery: PoPaymentDelivery }) {
    if (delivery.state === 'paid') {
        return <Badge className={PAID_CLASS}>Paid</Badge>;
    }

    return (
        <span className="flex flex-wrap items-center gap-1.5">
            <Badge variant="secondary" className="border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                Unpaid
            </Badge>
            <span className="text-xs text-muted-foreground">
                {delivery.dv ? `on DV ${delivery.dv.number} · ${delivery.dv.status_label}` : 'no DV yet'}
            </span>
        </span>
    );
}

function Field({ label, value }: { label: string; value: string | null }) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="break-words text-sm font-medium">{orDash(value)}</dd>
        </div>
    );
}

function FinanceSteps({ dv }: { dv: PoPaymentVoucher }) {
    const { finance } = dv;
    const returned = finance.returned;
    const payment = finance.payment;
    const nothing = !dv.sent_to_finance_at && finance.handovers.length === 0 && !finance.received && !payment && !returned;

    if (nothing) {
        return <p className="text-sm text-muted-foreground">Not sent to Finance yet.</p>;
    }

    return (
        <div className="space-y-3 text-sm">
            {dv.sent_to_finance_at && (
                <p>
                    <span className="text-muted-foreground">Sent to Finance processing:</span> {dv.sent_to_finance_at}
                </p>
            )}

            {finance.handovers.length > 0 && (
                <div>
                    <p className="text-xs font-medium text-muted-foreground">Handovers to Finance</p>
                    <ul className="mt-1 space-y-1.5">
                        {finance.handovers.map((h) => (
                            <li key={h.id} className="rounded-md bg-muted/50 px-3 py-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span>
                                        {h.handed_at} · received by <span className="font-medium">{h.received_by_name}</span>
                                    </span>
                                    {h.proof && (
                                        <a href={h.proof.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-xs text-[#0f8a3e] underline-offset-4 hover:underline dark:text-[#f5e400]">
                                            <FileText className="size-3.5" />
                                            {h.proof.kind === 'photo' ? 'Photo' : 'Signed copy'}
                                        </a>
                                    )}
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Recorded by {orDash(h.recorded_by)}
                                    {h.remarks ? ` · ${h.remarks}` : ''}
                                </p>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {finance.received && (
                <p>
                    <span className="text-muted-foreground">Received by Finance:</span> {finance.received.at}
                    {finance.received.by ? ` · ${finance.received.by}` : ''}
                </p>
            )}

            {returned && (
                <div className={cn('rounded-md border px-3 py-2', dv.status.value === 'returned' ? 'border-destructive/40 bg-destructive/5' : 'bg-muted/40')}>
                    <p className="font-medium">
                        {dv.status.value === 'returned' ? 'Returned by Finance' : 'Was returned by Finance (reopened since)'}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {returned.at}
                        {returned.by ? ` · ${returned.by}` : ''}
                    </p>
                    <p className="mt-1 whitespace-pre-line break-words">{returned.reason ?? 'No remarks were recorded.'}</p>
                </div>
            )}

            {payment && (
                <div>
                    <p className="text-xs font-medium text-muted-foreground">
                        Payment disbursed {payment.at}
                        {payment.by ? ` · ${payment.by}` : ''}
                    </p>
                    <dl className="mt-1 grid gap-3 sm:grid-cols-3">
                        <Field label="Check / ADA no." value={payment.check_ada_no} />
                        <Field label="Payment date" value={payment.payment_date} />
                        <Field label="Bank and account" value={payment.bank_name_account} />
                        <Field label="OR no." value={payment.or_no} />
                        <Field label="OR date" value={payment.or_date} />
                        <Field label="JEV no." value={payment.jev_no} />
                    </dl>
                </div>
            )}
        </div>
    );
}

export default function PoPaymentsPanel({ data }: { data: PoPaymentsData }) {
    const unpaid = data.deliveries.filter((d) => d.state !== 'paid').length;

    return (
        <div className="space-y-6">
            <section className="space-y-2">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 className="text-sm font-semibold">Deliveries</h2>
                    <p className="text-xs text-muted-foreground">
                        {data.deliveries.length === 0
                            ? 'Nothing delivered yet.'
                            : unpaid === 0
                              ? 'Every delivery is paid.'
                              : `${unpaid} of ${data.deliveries.length} not paid yet. The PO closes when it is fully delivered and every delivery is paid.`}
                    </p>
                </div>
                {data.deliveries.length > 0 && (
                    <ul className="divide-y rounded-xl border bg-card">
                        {data.deliveries.map((d) => (
                            <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                                <div className="min-w-0">
                                    <div className="text-sm font-medium">IAR {orDash(d.iar_number)}</div>
                                    <div className="text-xs text-muted-foreground">
                                        Invoice {orDash(d.invoice_no)} · received {d.date_received}
                                    </div>
                                </div>
                                <div className="flex flex-wrap items-center gap-3">
                                    <span className="text-sm font-medium tabular-nums">{d.amount}</span>
                                    <DeliveryMark delivery={d} />
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="space-y-3">
                <h2 className="text-sm font-semibold">Disbursement vouchers</h2>
                {data.vouchers.length === 0 ? (
                    <p className="rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground">No DV has been made for this PO yet.</p>
                ) : (
                    data.vouchers.map((dv) => (
                        <article key={dv.id} className={cn('rounded-xl border bg-card p-4', dv.status.value === 'voided' && 'opacity-70')}>
                            <header className="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <Link href={`/dv-finance/vouchers/${dv.id}`} className="text-base font-semibold underline-offset-4 hover:underline">
                                        DV {dv.number}
                                    </Link>
                                    <p className="text-xs text-muted-foreground">
                                        {dv.dv_date}
                                        {dv.iar_numbers.length > 0 ? ` · IAR ${dv.iar_numbers.join(', ')}` : ''}
                                    </p>
                                </div>
                                <div className="flex flex-col items-end gap-1">
                                    {statusBadge(dv.status.value, dv.status.label)}
                                    <span className="text-xs tabular-nums text-muted-foreground">
                                        Gross {dv.gross} · due {dv.amount_due}
                                    </span>
                                </div>
                            </header>

                            <div className="mt-3 border-t pt-3">
                                {dv.void ? (
                                    <p className="text-sm">
                                        <span className="font-medium">Voided.</span> {dv.void.reason ?? 'No reason was recorded.'}
                                        <span className="block text-xs text-muted-foreground">
                                            {dv.void.by ?? 'Unknown user'}
                                            {dv.void.at ? ` · ${dv.void.at}` : ''}
                                        </span>
                                    </p>
                                ) : (
                                    <FinanceSteps dv={dv} />
                                )}
                            </div>
                        </article>
                    ))
                )}
            </section>
        </div>
    );
}
