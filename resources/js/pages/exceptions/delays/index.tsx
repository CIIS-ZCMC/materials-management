import { Head, Link } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import Heading from '@/components/heading';
import LiveSearchInput from '@/components/live-search-input';
import PageTabs from '@/components/page-tabs';
import PaginationBar, { type PaginationMeta } from '@/components/pagination-bar';
import RequestTerminationDialog from '@/components/purchase-orders/request-termination-dialog';
import ReopenAccessDialog from '@/components/purchase-orders/reopen-access-dialog';
import OverdueBadgeSlot, { type PoTimingBadge } from '@/components/purchase-orders/overdue-badge-slot';
import ResponsiveList, { type ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useLiveSearch } from '@/hooks/use-live-search';
import { index } from '@/routes/exceptions/delays';

// Step 8.3a: the Delays page (Flow C). The server (DelayService + App\Support\PoTiming) decides which POs are late and by how
// many days; this page only draws them. The Head of MMS can reopen a locked PO here (8.3b); 8.3c adds "Request Notice to Terminate".

type DelayRow = {
    id: number;
    po_number: string;
    supplier: string;
    due_date: string;
    po_date: string | null;
    days_late: number;
    timing: string;
    badge: PoTimingBadge;
    locked: boolean; // step 8.3b: past grace and no reopen counting
    reopened: boolean; // step 8.3b: a reopen is counting now
    can_request: boolean; // step 8.3c
    progress: { value: string; label: string };
};

type Props = {
    delays: PaginationMeta & { data: DelayRow[] };
    counts: { all: number; overdue: number; past_grace: number };
    filters: { search: string; filter: '' | 'overdue' | 'past_grace' };
    grace: { days: number | null; provisional: boolean };
    canOpenPo: boolean;
    canReopen: boolean; // po.reopen (and po.view)
    canRequest: boolean; // delay.request-termination (and po.view)
    reopenDays: number;
};

export default function DelaysIndex({ delays, counts, filters, grace, canOpenPo, canReopen, canRequest, reopenDays }: Props) {
    // Live search (debounced, server-side). The filter tab travels with every search, so typing never loses it.
    const search = useLiveSearch({
        url: '/exceptions/delays',
        initial: filters.search ?? '',
        only: ['delays', 'counts', 'filters'],
        params: { filter: filters.filter },
    });

    const poLink = (row: DelayRow) =>
        canOpenPo ? (
            <Link href={`/purchase-orders/${row.id}`} className="font-medium text-primary hover:underline">
                {row.po_number}
            </Link>
        ) : (
            <span className="font-medium">{row.po_number}</span>
        );

    const columns: ListColumn<DelayRow>[] = [
        { key: 'po_number', header: 'PO number', card: 'title', className: 'font-mono', cell: poLink, cardCell: (r) => r.po_number },
        { key: 'supplier', header: 'Supplier', card: 'summary', cell: (r) => r.supplier },
        {
            key: 'timing',
            header: 'Late by',
            card: 'badge',
            cell: (r) => (
                <span className="inline-flex flex-wrap items-center gap-1">
                    <OverdueBadgeSlot timing={r.badge} className="ml-0" />
                    {r.locked && (
                        <Badge variant="secondary" className="whitespace-nowrap" title="No new delivery or delivered quantity until the Head of MMS reopens it">
                            <Lock className="size-3" /> Locked
                        </Badge>
                    )}
                    {r.reopened && (
                        <Badge variant="outline" className="whitespace-nowrap" title="Reopened by the Head of MMS">
                            Reopened
                        </Badge>
                    )}
                </span>
            ),
        },
        { key: 'due_date', header: 'Due date', card: 'summary', className: 'tabular-nums', cell: (r) => r.due_date, cardCell: (r) => `Due ${r.due_date}` },
        {
            key: 'progress',
            header: 'Delivery',
            cell: (r) => <Badge variant={r.progress.value === 'partial' ? 'secondary' : 'outline'}>{r.progress.label}</Badge>,
        },
        { key: 'po_date', header: 'PO date', className: 'tabular-nums', cell: (r) => r.po_date ?? '—' },
    ];

    const graceText =
        grace.days === null
            ? 'The grace period is not set, so nothing is past grace yet.'
            : `Grace period: ${grace.days} calendar days after the due date${grace.provisional ? ' (provisional, to confirm with MMS)' : ''}.`;

    return (
        <>
            <Head title="Delays" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Heading title="Delays" description="Verified POs past their due date and not fully delivered, most days late first" />

                <p className="text-sm text-muted-foreground">
                    {graceText} An approved extension moves the due date, so the PO leaves this list.
                </p>

                <PageTabs
                    label="Show"
                    wrap
                    items={[
                        { key: 'all', label: 'All late', count: counts.all, active: filters.filter === '', onClick: () => search.apply({ filter: '' }) },
                        { key: 'overdue', label: 'Overdue', count: counts.overdue, active: filters.filter === 'overdue', onClick: () => search.apply({ filter: 'overdue' }) },
                        {
                            key: 'past_grace',
                            label: 'Past grace',
                            count: counts.past_grace,
                            active: filters.filter === 'past_grace',
                            onClick: () => search.apply({ filter: 'past_grace' }),
                        },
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
                    rows={delays.data}
                    rowKey={(r) => r.id}
                    loading={search.loading}
                    emptyMessage={filters.search || filters.filter ? 'No late POs match.' : 'Nothing is late right now.'}
                    renderActions={
                        canOpenPo
                            ? (r) => (
                                  <span className="inline-flex flex-wrap items-center gap-2">
                                      {canReopen && r.locked && <ReopenAccessDialog poId={r.id} poNumber={r.po_number} days={reopenDays} returnTo="delays" />}
                                      {canRequest && r.can_request && <RequestTerminationDialog poId={r.id} poNumber={r.po_number} daysLate={r.days_late} dueDate={r.due_date} />}
                                      <Button asChild size="sm" variant="outline">
                                          <Link href={`/purchase-orders/${r.id}`}>View PO</Link>
                                      </Button>
                                  </span>
                              )
                            : undefined
                    }
                />

                <PaginationBar meta={delays} onNavigate={search.goTo} noun="late POs" />
            </div>
        </>
    );
}

DelaysIndex.layout = {
    breadcrumbs: [{ title: 'Delays', href: index() }],
};
