import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import DvNav from '@/components/dv-finance/dv-nav';
import Heading from '@/components/heading';
import { PaymentStateBadge, PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import type { PaymentState } from '@/components/payment-reviews/payment-shared';
import ResponsiveList from '@/components/responsive-list';
import type { ListColumn } from '@/components/responsive-list';
import { Notice } from '@/components/section-card';
import NextStepBanner from '@/components/purchase-orders/next-step-banner';
import type { NextStep } from '@/components/purchase-orders/next-step-banner';
import { Button } from '@/components/ui/button';

// Step 7.1: the DV & Finance landing page. Tab 1 "Ready for DV review": verified, open POs with at least one eligible delivery.
// Tab 2 "Open reviews". Messenger and Finance (no review permission) see only a note until step 7.3.
type ReadyRow = { po_id: number; po_number: string; supplier: string | null; eligible: number };
type OpenRow = { id: number; po_id: number; po_number: string; supplier: string | null; deliveries: number; state: PaymentState; created_by: string | null; created_at: string };

type Props = {
    next_step?: NextStep | null;
    can_read: boolean;
    can_vouchers?: boolean;
    tab: 'ready' | 'open';
    counts: { ready: number; open: number };
    rows: ReadyRow[] | OpenRow[];
    page: { current_page: number; last_page: number; total: number; from: number | null; to: number | null; prev_url: string | null; next_url: string | null };
    provisional: boolean;
};

const readyColumns: ListColumn<ReadyRow>[] = [
    {
        key: 'po_number',
        header: 'PO',
        card: 'title',
        cell: (r) => (
            <Link href={`/purchase-orders/${r.po_id}`} className="font-medium underline-offset-4 hover:underline">
                {r.po_number}
            </Link>
        ),
    },
    { key: 'supplier', header: 'Supplier', card: 'summary', cell: (r) => r.supplier ?? '—' },
    { key: 'eligible', header: 'Deliveries ready', card: 'badge', className: 'tabular-nums', cell: (r) => r.eligible },
    {
        key: 'actions',
        header: 'Actions',
        cell: (r) => (
            <Button asChild size="sm">
                <Link href={`/payment-reviews/create?purchase_order=${r.po_id}`}>Start review</Link>
            </Button>
        ),
    },
];

const openColumns: ListColumn<OpenRow>[] = [
    {
        key: 'id',
        header: 'Review',
        card: 'title',
        cell: (r) => (
            <Link href={`/payment-reviews/${r.id}`} className="font-medium underline-offset-4 hover:underline">
                #{r.id}
            </Link>
        ),
    },
    { key: 'state', header: 'Result', card: 'badge', cell: (r) => <PaymentStateBadge state={r.state} /> },
    {
        key: 'po_number',
        header: 'PO',
        card: 'summary',
        cell: (r) => (
            <Link href={`/purchase-orders/${r.po_id}`} className="underline-offset-4 hover:underline">
                {r.po_number}
            </Link>
        ),
    },
    { key: 'supplier', header: 'Supplier', cell: (r) => r.supplier ?? '—' },
    { key: 'deliveries', header: 'Deliveries', className: 'tabular-nums', cell: (r) => r.deliveries },
    { key: 'created_by', header: 'Started by', cell: (r) => r.created_by ?? '—' },
    { key: 'created_at', header: 'Started on', cell: (r) => r.created_at },
    {
        key: 'actions',
        header: 'Actions',
        cell: (r) => (
            <Button asChild size="sm" variant="outline">
                <Link href={`/payment-reviews/${r.id}`}>View</Link>
            </Button>
        ),
    },
];

export default function DvFinanceIndex({ can_read, can_vouchers, tab, counts, rows, page, provisional, next_step }: Props) {
    useFlashToast(); // e.g. "Payment review #1 voided." arrives here after a void
    const [loading, setLoading] = useState(false);

    const go = (url: string | null, params: Record<string, string> = {}) => {
        router.get(url ?? '/dv-finance', params, { preserveState: true, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    };

    return (
        <>
            <Head title="DV & Finance" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Heading title="DV & Finance" description="Part 4: review the supplier documents, then prepare the DV." />

                {can_vouchers && <DvNav />}

                <NextStepBanner step={next_step ?? null} />

                {provisional && can_read && <Notice tone="warning">{PROVISIONAL_NOTE}</Notice>}

                {!can_read ? (
                    <p className="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                        Nothing to do here yet. The handover and Finance screens come in a later step.
                    </p>
                ) : (
                    <>
                        <div role="tablist" className="flex flex-wrap gap-1 rounded-xl border bg-muted/40 p-1">
                            {(
                                [
                                    { key: 'ready', label: `Ready for DV review (${counts.ready})` },
                                    { key: 'open', label: `Open reviews (${counts.open})` },
                                ] as const
                            ).map((t) => (
                                <button
                                    key={t.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={tab === t.key}
                                    onClick={() => go(null, { tab: t.key })}
                                    className={`min-h-9 rounded-lg px-3 py-1.5 text-sm font-medium transition-colors ${
                                        tab === t.key ? 'bg-[#0f8a3e] text-white shadow-sm dark:bg-[#f5e400] dark:text-black' : 'text-muted-foreground hover:bg-background/60 hover:text-foreground'
                                    }`}
                                >
                                    {t.label}
                                </button>
                            ))}
                            {loading && <span className="self-center px-2 text-sm text-muted-foreground">Loading…</span>}
                        </div>

                        {tab === 'ready' ? (
                            <ResponsiveList columns={readyColumns} rows={rows as ReadyRow[]} rowKey={(r) => r.po_id} emptyMessage="No verified PO has a delivery that is ready for a payment review." />
                        ) : (
                            <ResponsiveList columns={openColumns} rows={rows as OpenRow[]} rowKey={(r) => r.id} emptyMessage="No open payment reviews." />
                        )}

                        {page.total > 0 && (
                            <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-muted-foreground">
                                <span>
                                    {page.from}–{page.to} of {page.total}
                                </span>
                                <div className="flex gap-2">
                                    <Button variant="outline" size="sm" disabled={!page.prev_url} onClick={() => go(page.prev_url)}>
                                        Previous
                                    </Button>
                                    <Button variant="outline" size="sm" disabled={!page.next_url} onClick={() => go(page.next_url)}>
                                        Next
                                    </Button>
                                </div>
                            </div>
                        )}
                    </>
                )}
            </div>
        </>
    );
}

DvFinanceIndex.layout = {
    breadcrumbs: [{ title: 'DV & Finance', href: '/dv-finance' }],
};