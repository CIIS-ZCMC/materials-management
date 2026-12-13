import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import LiveSearchInput from '@/components/live-search-input';
import PageTabs from '@/components/page-tabs';
import PaginationBar, { type PaginationMeta } from '@/components/pagination-bar';
import ResponsiveList, { type ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useLiveSearch } from '@/hooks/use-live-search';
import { index } from '@/routes/exceptions/cancellations';

// Step 8.1b: the Cancellations page (Flow A). Read-only list of the termination requests. The server (CancellationService +
// TerminationRule) decides each stage; the actions (send to Legal, upload the Notice, finalize) are on the PO's Termination tab.

type Stage = '' | 'open' | 'approval' | 'legal' | 'finalized' | 'ended';

type RequestRow = {
    id: number;
    po_id: number | null;
    po_number: string;
    supplier: string;
    requested_on: string | null;
    stage: { value: string; label: string; open: boolean };
    outcome: 'cancelled' | 'terminated' | null;
    po_status: string | null;
};

type Props = {
    requests: PaginationMeta & { data: RequestRow[] };
    counts: { all: number; open: number; approval: number; legal: number; finalized: number; ended: number };
    filters: { search: string; stage: Stage };
    canOpenPo: boolean;
};

const termUrl = (r: RequestRow) => `/purchase-orders/${r.po_id}?tab=termination`;

export default function CancellationsIndex({ requests, counts, filters, canOpenPo }: Props) {
    // Live search (debounced, server-side). The stage tab travels with every search, so typing never loses it.
    const search = useLiveSearch({
        url: '/exceptions/cancellations',
        initial: filters.search ?? '',
        only: ['requests', 'counts', 'filters'],
        params: { stage: filters.stage },
    });

    const tab = (key: Stage, label: string, count: number) => ({
        key: key || 'all',
        label,
        count,
        active: filters.stage === key,
        onClick: () => search.apply({ stage: key }),
    });

    const stageBadge = (r: RequestRow) => (
        <Badge variant={r.stage.value === 'finalized' ? 'default' : r.stage.open ? 'secondary' : 'outline'}>{r.stage.label}</Badge>
    );

    const columns: ListColumn<RequestRow>[] = [
        {
            key: 'po_number',
            header: 'PO number',
            card: 'title',
            className: 'font-mono',
            cell: (r) =>
                canOpenPo && r.po_id ? (
                    <Link href={termUrl(r)} className="font-medium text-primary hover:underline">
                        {r.po_number}
                    </Link>
                ) : (
                    <span className="font-medium">{r.po_number}</span>
                ),
            cardCell: (r) => r.po_number,
        },
        { key: 'supplier', header: 'Supplier', card: 'summary', cell: (r) => r.supplier },
        { key: 'stage', header: 'Stage', card: 'badge', cell: stageBadge },
        {
            key: 'outcome',
            header: 'Outcome',
            cell: (r) => (r.outcome ? (r.outcome === 'cancelled' ? 'Cancelled' : 'Terminated') : '—'),
        },
        { key: 'po_status', header: 'PO status', cell: (r) => r.po_status ?? '—' },
        {
            key: 'requested_on',
            header: 'Requested on',
            card: 'summary',
            className: 'tabular-nums',
            cell: (r) => r.requested_on ?? '—',
            cardCell: (r) => `Requested ${r.requested_on ?? '—'}`,
        },
    ];

    return (
        <>
            <Head title="Cancellations" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Heading title="Cancellations" description="Recommendations to terminate, Notices of Termination, and cancelled or terminated POs" />

                <PageTabs
                    label="Show"
                    wrap
                    items={[
                        tab('', 'All', counts.all),
                        tab('open', 'Open', counts.open),
                        tab('approval', 'Waiting for approval', counts.approval),
                        tab('legal', 'With Legal', counts.legal),
                        tab('finalized', 'Finalized', counts.finalized),
                        tab('ended', 'Ended', counts.ended),
                    ]}
                />

                <LiveSearchInput
                    value={search.value}
                    onChange={search.setValue}
                    onClear={search.clear}
                    onSubmit={search.flush}
                    loading={search.loading}
                    placeholder="Search PO number or supplier"
                />

                <ResponsiveList
                    columns={columns}
                    rows={requests.data}
                    rowKey={(r) => r.id}
                    loading={search.loading}
                    emptyMessage={filters.search || filters.stage ? 'No termination requests match.' : 'No termination requests yet.'}
                    renderActions={
                        canOpenPo
                            ? (r) =>
                                  r.po_id ? (
                                      <Button asChild size="sm" variant="outline">
                                          <Link href={termUrl(r)}>Open</Link>
                                      </Button>
                                  ) : null
                            : undefined
                    }
                />

                <PaginationBar meta={requests} onNavigate={search.goTo} noun="termination requests" />
            </div>
        </>
    );
}

CancellationsIndex.layout = {
    breadcrumbs: [{ title: 'Cancellations', href: index() }],
};
