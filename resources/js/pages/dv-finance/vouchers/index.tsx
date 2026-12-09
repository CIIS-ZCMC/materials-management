import { Head, Link, router } from '@inertiajs/react';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import DvNav from '@/components/dv-finance/dv-nav';
import Heading from '@/components/heading';
import LiveSearchInput from '@/components/live-search-input';
import PaginationBar from '@/components/pagination-bar';
import type { PaginationMeta } from '@/components/pagination-bar';
import { formatPhp } from '@/components/purchase-orders/po-format';
import ResponsiveList from '@/components/responsive-list';
import NextStepBanner from '@/components/purchase-orders/next-step-banner';
import type { NextStep } from '@/components/purchase-orders/next-step-banner';
import type { ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useLiveSearch } from '@/hooks/use-live-search';

// Step 7.2: the list of Disbursement Vouchers. Search by DV number, PO, payee or ORS/BURS; filter by status.
type Row = {
    id: number;
    number: string;
    status: { value: string; label: string };
    po_id: number;
    po_no: string;
    payee: string;
    dv_date: string;
    gross: string;
    amount_due: string;
    created_by: string | null;
};

type Props = {
    next_step: NextStep | null;
    vouchers: PaginationMeta & { data: Row[] };
    filters: { search: string; status: string };
    can_reviews: boolean;
};

const STATUSES = [
    { value: '', label: 'All statuses' },
    { value: 'draft', label: 'Draft' },
    { value: 'for_finance_processing', label: 'For Finance Processing' },
    { value: 'received_by_finance', label: 'Received by Finance' },
    { value: 'returned', label: 'Returned by Finance' },
    { value: 'payment_disbursed', label: 'Payment disbursed' },
    { value: 'voided', label: 'Voided' },
];

const columns: ListColumn<Row>[] = [
    {
        key: 'number',
        header: 'DV no.',
        card: 'title',
        cell: (r) => (
            <Link href={`/dv-finance/vouchers/${r.id}`} className="font-mono font-medium underline-offset-4 hover:underline">
                {r.number}
            </Link>
        ),
    },
    { key: 'status', header: 'Status', card: 'badge', cell: (r) => <Badge variant={r.status.value === 'voided' ? 'destructive' : 'outline'}>{r.status.label}</Badge> },
    {
        key: 'po',
        header: 'PO',
        card: 'summary',
        cell: (r) => (
            <Link href={`/purchase-orders/${r.po_id}`} className="underline-offset-4 hover:underline">
                {r.po_no}
            </Link>
        ),
    },
    { key: 'payee', header: 'Payee', cell: (r) => r.payee },
    { key: 'dv_date', header: 'DV date', className: 'tabular-nums', cell: (r) => r.dv_date },
    { key: 'gross', header: 'Gross', className: 'tabular-nums', cell: (r) => formatPhp(r.gross) },
    { key: 'due', header: 'Amount due', className: 'tabular-nums', cell: (r) => formatPhp(r.amount_due) },
    {
        key: 'actions',
        header: 'Actions',
        cell: (r) => (
            <Button asChild size="sm" variant="outline">
                <Link href={`/dv-finance/vouchers/${r.id}`}>View</Link>
            </Button>
        ),
    },
];

const selectClass = 'border-input h-9 rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function VouchersIndex({ vouchers, filters, can_reviews, next_step }: Props) {
    useFlashToast(); // shows "DV V-26-0001 voided." after a void sends you back here
    const search = useLiveSearch({ url: '/dv-finance/vouchers', initial: filters.search ?? '', only: ['vouchers', 'filters'] });

    return (
        <>
            <Head title="Disbursement vouchers" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Heading title="DV & Finance" description={can_reviews ? 'Part 4: review the supplier documents, then prepare the DV.' : 'Part 4: hand the DV over, confirm receipt, pay or return it.'} />

                <DvNav showReviews={can_reviews} />

                <NextStepBanner step={next_step} />

                <p className="text-sm text-muted-foreground">
                    {can_reviews ? 'A DV is generated from a payment review that passed its checks.' : 'Open a DV to record the handover (Messenger) or to confirm receipt, pay or return it (Finance).'}
                </p>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="min-w-64 flex-1">
                        <LiveSearchInput
                            value={search.value}
                            onChange={search.setValue}
                            onClear={search.clear}
                            onSubmit={search.flush}
                            loading={search.loading}
                            placeholder="Search DV no., PO, payee or ORS/BURS"
                        />
                    </div>
                    <select
                        className={selectClass}
                        value={filters.status}
                        aria-label="Status"
                        onChange={(e) => router.get('/dv-finance/vouchers', { search: filters.search, status: e.target.value }, { preserveState: true, only: ['vouchers', 'filters'] })}
                    >
                        {STATUSES.map((s) => (
                            <option key={s.value} value={s.value}>
                                {s.label}
                            </option>
                        ))}
                    </select>
                </div>

                <ResponsiveList columns={columns} rows={vouchers.data} rowKey={(r) => r.id} loading={search.loading} emptyMessage="No disbursement vouchers yet." />
                <PaginationBar meta={vouchers} onNavigate={search.goTo} noun="vouchers" />
            </div>
        </>
    );
}

VouchersIndex.layout = {
    breadcrumbs: [
        { title: 'DV & Finance', href: '/dv-finance' },
        { title: 'Disbursement vouchers', href: '/dv-finance/vouchers' },
    ],
};
