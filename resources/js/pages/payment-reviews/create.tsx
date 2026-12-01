import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

// Step 7.1: choose the deliveries of ONE PO for a payment review. Only "Documents complete" deliveries with a quantity that are not on
// another open review can be ticked; every other delivery is listed with the reason. The server checks again (PaymentReviewService).
type Row = {
    id: number;
    iar_number: string;
    invoice_no: string;
    status: { value: string; label: string };
    amount: string;
    date_received: string;
    fund_cluster: string;
    eligible: boolean;
    reason: string | null;
};

type Props = {
    purchase_order: { id: number; po_number: string; supplier: string | null };
    deliveries: Row[];
    max_deliveries: number | null;
    provisional: boolean;
};

export default function PaymentReviewCreate({ purchase_order: po, deliveries, max_deliveries: max, provisional }: Props) {
    const [chosen, setChosen] = useState<number[]>([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const toggle = (id: number) => setChosen((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));
    const tooMany = max !== null && chosen.length > max;

    function submit() {
        router.post(
            '/payment-reviews',
            { purchase_order_id: po.id, delivery_ids: chosen },
            {
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onError: (errors: Record<string, string>) => setError(errors.form ?? errors.delivery_ids ?? Object.values(errors)[0] ?? 'The review could not be started.'),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <>
            <Head title={`Payment review for PO ${po.po_number}`} />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href={`/purchase-orders/${po.id}`}>
                        <ArrowLeft className="size-4" /> Back to PO {po.po_number}
                    </Link>
                </Button>

                <Heading title="Start a payment review" description={`PO ${po.po_number}${po.supplier ? ` · ${po.supplier}` : ''}`} />

                {provisional && <Notice tone="warning">{PROVISIONAL_NOTE}</Notice>}
                {error && <Notice tone="danger">{error}</Notice>}

                <SectionCard
                    title="Deliveries"
                    description={`Tick the deliveries this payment covers${max !== null ? ` (at most ${max})` : ''}. One review covers one PO.`}
                    actions={
                        <Button type="button" size="sm" disabled={busy || chosen.length === 0 || tooMany} onClick={submit}>
                            {busy ? 'Starting...' : `Start review${chosen.length > 0 ? ` (${chosen.length})` : ''}`}
                        </Button>
                    }
                >
                    {tooMany && <p className="text-sm text-destructive">Choose at most {max} {max === 1 ? 'delivery' : 'deliveries'}.</p>}

                    {deliveries.length === 0 ? (
                        <p className="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">This PO has no deliveries yet.</p>
                    ) : (
                        <ul className="space-y-2">
                            {deliveries.map((d) => (
                                <li key={d.id} className={`rounded-lg border p-3 ${d.eligible ? 'bg-background' : 'bg-muted/30'}`}>
                                    <label className={`flex items-start gap-3 ${d.eligible ? 'cursor-pointer' : 'cursor-not-allowed'}`}>
                                        <input
                                            type="checkbox"
                                            className="mt-1 size-4"
                                            disabled={!d.eligible}
                                            checked={chosen.includes(d.id)}
                                            onChange={() => toggle(d.id)}
                                            aria-label={`Choose IAR ${d.iar_number}`}
                                        />
                                        <span className="min-w-0 flex-1 space-y-0.5">
                                            <span className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                                IAR {d.iar_number}
                                                <Badge variant={d.status.value === 'complete' ? 'secondary' : 'outline'}>{d.status.label}</Badge>
                                            </span>
                                            <span className="block text-xs text-muted-foreground tabular-nums">
                                                Invoice {d.invoice_no} · Received {d.date_received} · Amount {formatPhp(d.amount)} · Fund cluster {d.fund_cluster}
                                            </span>
                                            {d.reason && <span className="block text-xs break-words text-muted-foreground">Cannot be chosen: {d.reason}</span>}
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </div>
        </>
    );
}

PaymentReviewCreate.layout = {
    breadcrumbs: [
        { title: 'DV & Finance', href: '/dv-finance' },
        { title: 'Start a payment review', href: '#' },
    ],
};
