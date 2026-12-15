import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import LiveSearchInput from '@/components/live-search-input';
import PageTabs from '@/components/page-tabs';
import PaginationBar, { type PaginationMeta } from '@/components/pagination-bar';
import ResponsiveList, { type ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useLiveSearch } from '@/hooks/use-live-search';
import { index } from '@/routes/exceptions/replacements';

// Step 8.2b: the Replacements page (Flow B). Read-only list of the replacement requests. The server (ReplacementListService +
// ReplacementRule) decides each stage; the actions (advance notice, Pull-Out Form, retrieved, received) are on the PO's Replacements tab.

type Stage = '' | 'active' | 'open' | 'notice_requested' | 'pull_out' | 'retrieved' | 'received' | 'withdrawn';

type RequestRow = {
    id: number;
    po_id: number | null;
    po_number: string;
    supplier: string;
    items: number;
    reason: string;
    contacted_on: string | null;
    stage: { value: string; label: string; open: boolean };
};

type Props = {
    requests: PaginationMeta & { data: RequestRow[] };
    counts: { all: number; active: number; open: number; notice_requested: number; pull_out: number; retrieved: number; received: number; withdrawn: number };
    filters: { search: string; stage: Stage };
    canOpenPo: boolean;
};

const tabUrl = (r: RequestRow) => `/purchase-orders/${r.po_id}?tab=replacements`;

export default function ReplacementsIndex({ requests, counts, filters, canOpenPo }: Props) {
    // Live search (debounced, server-side). The stage tab travels with every search, so typing never loses it.
    const search = useLiveSearch({
        url: '/exceptions/replacements',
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
        <Badge variant={r.stage.value === 'received' ? 'default' : r.stage.open ? 'secondary' : 'outline'}>{r.stage.label}</Badge>
    );

    const columns: ListColumn<RequestRow>[] = [
        {
            key: 'po_number',
            header: 'PO number',
            card: 'title',
            className: 'font-mono',
            cell: (r) =>
                canOpenPo && r.po_id ? (
                    <Link href={tabUrl(r)} className="font-medium text-primary hover:underline">
                        {r.po_number}
                    </Link>
                ) : (
                    <span className="font-medium">{r.po_number}</span>
                ),
            cardCell: (r) => r.po_number,
        },
        { key: 'supplier', header: 'Supplier', card: 'summary', cell: (r) => r.supplier },
        { key: 'stage', header: 'Stage', card: 'badge', cell: stageBadge },
        { key: 'items', header: 'Items', className: 'tabular-nums', cell: (r) => r.items },
        { key: 'reason', header: 'Reason', cell: (r) => r.reason },
        {
            key: 'contacted_on',
            header: 'Supplier contacted',
            card: 'summary',
            className: 'tabular-nums',
            cell: (r) => r.contacted_on ?? '—',
            cardCell: (r) => `Contacted ${r.contacted_on ?? '—'}`,
        },
    ];

    return (
        <>
            <Head title="Replacements" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Heading title="Replacements" description="Delivered items the supplier must replace: advance notice, Pull-Out Form, pick-up and the replacement received" />

                <PageTabs
                    label="Show"
                    wrap
                    items={[
                        tab('', 'All', counts.all),
                        tab('active', 'In progress', counts.active),
                        tab('open', 'Waiting for notice', counts.open),
                        tab('notice_requested', 'Notice requested', counts.notice_requested),
                        tab('pull_out', 'Pull-Out Form done', counts.pull_out),
                        tab('retrieved', 'Retrieved', counts.retrieved),
                        tab('received', 'Received', counts.received),
                        tab('withdrawn', 'Withdrawn', counts.withdrawn),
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
                    emptyMessage={filters.search || filters.stage ? 'No replacement requests match.' : 'No replacement requests yet.'}
                    renderActions={
                        canOpenPo
                            ? (r) =>
                                  r.po_id ? (
                                      <Button asChild size="sm" variant="outline">
                                          <Link href={tabUrl(r)}>Open</Link>
                                      </Button>
                                  ) : null
                            : undefined
                    }
                />

                <PaginationBar meta={requests} onNavigate={search.goTo} noun="replacement requests" />
            </div>
        </>
    );
}

ReplacementsIndex.layout = {
    breadcrumbs: [{ title: 'Replacements', href: index() }],
};
