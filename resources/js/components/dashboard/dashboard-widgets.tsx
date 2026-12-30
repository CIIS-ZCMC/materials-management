import { Link } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { orDash } from '@/components/purchase-orders/po-format';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { cn } from '@/lib/utils';
import type { DashboardWidgets } from './dashboard-types';
import { EmptyNote, LegendRow, StackedBar, WidgetCard } from './widget-card';

// The real widgets of step 9.1. Numbers come from the server; the browser only draws them.

const STATUS_COLOR: Record<string, string> = {
    draft: 'bg-slate-400',
    uploaded: 'bg-sky-500',
    escalated: 'bg-amber-500',
    verified: 'bg-[#0f8a3e]',
    for_termination_approval: 'bg-orange-500',
    for_termination: 'bg-red-500',
    cancelled: 'bg-neutral-500',
    terminated: 'bg-red-800',
};

const PROGRESS_COLOR: Record<string, string> = {
    not_delivered: 'bg-amber-500',
    partial: 'bg-sky-500',
    full: 'bg-[#0f8a3e]',
};

const FALLBACK_COLOR = 'bg-muted-foreground';

export function PoStatusWidget({ data }: { data: NonNullable<DashboardWidgets['po_status']> }) {
    const verifiedTotal = data.verified_progress.reduce((sum, item) => sum + item.count, 0);

    return (
        <WidgetCard title="POs by status" description={`${data.open_total} open · ${data.closed_total} closed (closed POs are not counted below)`}>
            <StackedBar
                label="Open POs by status"
                segments={data.statuses.map((item) => ({ value: item.count, className: STATUS_COLOR[item.value] ?? FALLBACK_COLOR }))}
            />

            <div className="mt-4 grid gap-x-6 gap-y-2 sm:grid-cols-2">
                {data.statuses.map((item) => (
                    <LegendRow key={item.value} color={STATUS_COLOR[item.value] ?? FALLBACK_COLOR} label={item.label} count={item.count} />
                ))}
            </div>

            <div className="mt-5 border-t pt-4">
                <p className="mb-3 text-sm font-medium">Verified POs by delivery progress</p>
                {verifiedTotal === 0 ? (
                    <p className="text-sm text-muted-foreground">No open verified POs yet.</p>
                ) : (
                    <>
                        <StackedBar
                            label="Verified POs by delivery progress"
                            segments={data.verified_progress.map((item) => ({
                                value: item.count,
                                className: PROGRESS_COLOR[item.value] ?? FALLBACK_COLOR,
                            }))}
                        />
                        <div className="mt-3 grid gap-2">
                            {data.verified_progress.map((item) => (
                                <LegendRow key={item.value} color={PROGRESS_COLOR[item.value] ?? FALLBACK_COLOR} label={item.label} count={item.count} />
                            ))}
                        </div>
                    </>
                )}
            </div>
        </WidgetCard>
    );
}

export function OverdueWidget({ data }: { data: NonNullable<DashboardWidgets['overdue']> }) {
    const description =
        data.grace_days === null
            ? 'Verified POs past their due date and not fully delivered · grace period not set yet'
            : `Verified POs past their due date and not fully delivered · grace period ${data.grace_days} days${data.grace_provisional ? ' (provisional)' : ''}`;

    return (
        <WidgetCard title="Overdue POs" description={description}>
            {data.rows.length === 0 ? (
                <EmptyNote positive>Nothing is overdue right now.</EmptyNote>
            ) : (
                <ul className="-my-1 divide-y">
                    {data.rows.map((row) => {
                        const body = (
                            <div className="flex items-center justify-between gap-3 px-1 py-2.5">
                                <div className="min-w-0">
                                    <div className="truncate text-sm font-medium">{row.po_number}</div>
                                    <div className="truncate text-xs text-muted-foreground">
                                        {row.supplier} · due {orDash(row.due_date)} · {row.progress}
                                    </div>
                                </div>
                                <Badge variant={row.past_grace ? 'destructive' : 'secondary'} className="shrink-0">
                                    {row.days_late}d late{row.locked ? ' · Locked' : row.past_grace ? ' · past grace' : ''}
                                </Badge>
                            </div>
                        );

                        return (
                            <li key={row.id}>
                                {data.can_open ? (
                                    <Link href={`/purchase-orders/${row.id}`} className="block rounded-md transition-colors hover:bg-muted/50">
                                        {body}
                                    </Link>
                                ) : (
                                    body
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {data.total > data.rows.length && (
                <p className="mt-3 text-xs text-muted-foreground">
                    Showing the {data.rows.length} most late of {data.total} overdue POs.
                </p>
            )}
        </WidgetCard>
    );
}

const BAR_AREA_PX = 96; // tallest bar; the count label sits above it

export function TransactionsWidget({ data }: { data: NonNullable<DashboardWidgets['transactions']> }) {
    const days = data.days;
    const max = Math.max(1, ...days.map((day) => day.count));
    const quiet = days.every((day) => day.count === 0);
    const middle = days[Math.floor(days.length / 2)];
    const last = days.length - 1;

    return (
        <WidgetCard
            title={`Deliveries, last ${days.length} days`}
            description={`${data.total} recorded in total · one delivery = one IAR · voided not counted`}
        >
            {quiet ? (
                <EmptyNote>No deliveries in the last {days.length} days.</EmptyNote>
            ) : (
                <>
                    <div className="relative" role="img" aria-label={`Deliveries recorded per day, peak ${max} a day`}>
                        <div className="pointer-events-none absolute inset-x-0 top-4 bottom-0 flex flex-col justify-between">
                            <div className="border-t border-dashed" />
                            <div className="border-t border-dashed" />
                            <div className="border-t" />
                        </div>
                        <div className="relative flex items-end gap-1.5" style={{ height: BAR_AREA_PX + 16 }}>
                            {days.map((day, index) => (
                                <div
                                    key={day.date}
                                    className="flex h-full flex-1 flex-col items-center justify-end gap-0.5"
                                    title={`${day.label}: ${day.count} ${day.count === 1 ? 'delivery' : 'deliveries'}`}
                                >
                                    {day.count > 0 && <span className="text-[10px] leading-none tabular-nums text-muted-foreground">{day.count}</span>}
                                    <div
                                        className={cn(
                                            'w-full rounded-t',
                                            day.count === 0 ? 'bg-muted' : index === last ? 'bg-[#0f8a3e]' : 'bg-[#0f8a3e]/60',
                                        )}
                                        style={{ height: day.count === 0 ? 2 : Math.max(6, Math.round((day.count / max) * BAR_AREA_PX)) }}
                                    />
                                </div>
                            ))}
                        </div>
                    </div>
                    <div className="mt-2 flex justify-between text-[11px] text-muted-foreground">
                        <span>{days[0]?.label}</span>
                        <span>{middle?.label}</span>
                        <span>{days[last]?.label} · today {data.today}</span>
                    </div>
                </>
            )}
        </WidgetCard>
    );
}

export function SupplierWidget({ data }: { data: NonNullable<DashboardWidgets['suppliers']> }) {
    return (
        <WidgetCard
            title="Low-performing suppliers"
            description={`Most overdue POs right now · suppliers with at least ${data.min_pos} verified POs`}
        >
            {data.rows.length === 0 ? (
                <EmptyNote positive>No ranked supplier has overdue POs.</EmptyNote>
            ) : (
                <ol className="space-y-3">
                    {data.rows.map((row, index) => (
                        <li key={row.supplier_id} className="space-y-1.5">
                            <div className="flex items-center gap-3">
                                <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-medium">
                                    {index + 1}
                                </span>
                                <div className="min-w-0 flex-1">
                                    <div className="truncate text-sm font-medium">{row.name}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {row.overdue} of {row.verified} verified POs overdue
                                    </div>
                                </div>
                                <Badge variant={row.share >= 50 ? 'destructive' : 'secondary'}>{row.share}%</Badge>
                            </div>
                            <div className="ml-9 h-1.5 rounded-full bg-muted">
                                <div
                                    className={cn('h-1.5 rounded-full', row.share >= 50 ? 'bg-destructive' : 'bg-[#0f8a3e]')}
                                    style={{ width: `${Math.min(100, row.share)}%` }}
                                />
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </WidgetCard>
    );
}

export function PropertyWidget({ data }: { data: NonNullable<DashboardWidgets['property']> }) {
    return (
        <WidgetCard title="Property documentation pending" description="Delivered lines waiting for the Inventory Team">
            <div className="grid grid-cols-2 gap-3">
                <div className="rounded-lg bg-muted/50 p-3">
                    <div className="text-2xl font-semibold tabular-nums">{data.pending_decision}</div>
                    <p className="text-xs text-muted-foreground">waiting for the equipment decision</p>
                </div>
                <div className="rounded-lg bg-muted/50 p-3">
                    <div className="text-2xl font-semibold tabular-nums">{data.pending_documents}</div>
                    <p className="text-xs text-muted-foreground">waiting for PAR, Sub-PAR or ICS</p>
                </div>
            </div>
            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                {data.provisional ? (
                    <span className="text-muted-foreground">PAR and ICS value limits are still provisional.</span>
                ) : (
                    <span />
                )}
                <Link href="/property-documents" className="text-sm text-[#0f8a3e] underline-offset-4 hover:underline dark:text-[#f5e400]">
                    Open Property Documents
                </Link>
            </div>
        </WidgetCard>
    );
}

export function PendingDvWidget({ data }: { data: NonNullable<DashboardWidgets['pending_dvs']> }) {
    const cells = [
        { n: data.draft, text: 'drafts not printed yet' },
        { n: data.ready_to_send, text: 'printed, ready to send' },
        { n: data.for_finance, text: 'waiting to be forwarded to Finance' },
    ];

    return (
        <WidgetCard title="Pending DVs" description="Disbursement vouchers still being prepared or waiting to be forwarded to Finance">
            <div className="grid grid-cols-3 gap-3">
                {cells.map((cell) => (
                    <div key={cell.text} className="rounded-lg bg-muted/50 p-3">
                        <div className="text-2xl font-semibold tabular-nums">{cell.n}</div>
                        <p className="text-xs text-muted-foreground">{cell.text}</p>
                    </div>
                ))}
            </div>
            <div className="mt-3 flex justify-end text-xs">
                <Link href="/dv-finance/vouchers" className="text-sm text-[#0f8a3e] underline-offset-4 hover:underline dark:text-[#f5e400]">
                    Open the DV list
                </Link>
            </div>
        </WidgetCard>
    );
}

// ---- step 7.3b (section dv-finance) --------------------------------------------------------------------------------------------

const DV_STATUS_COLOR: Record<string, string> = {
    draft: 'bg-slate-400',
    for_finance_processing: 'bg-sky-500',
    received_by_finance: 'bg-amber-500',
    payment_disbursed: 'bg-[#0f8a3e]',
    returned: 'bg-red-500',
};

export function DvStatusWidget({ data }: { data: NonNullable<DashboardWidgets['dv_status']> }) {
    return (
        <WidgetCard title="DV processing status" description={`${data.active_total} DVs on record (voided ones are not counted)`}>
            <StackedBar
                label="DVs by status"
                segments={data.statuses.map((item) => ({ value: item.count, className: DV_STATUS_COLOR[item.value] ?? FALLBACK_COLOR }))}
            />
            <div className="mt-4 grid gap-2 sm:grid-cols-2">
                {data.statuses.map((item) => {
                    const body = (
                        <div className="flex items-center justify-between gap-3 rounded-lg bg-muted/50 px-3 py-2">
                            <span className="flex items-center gap-2 text-sm">
                                <span className={cn('size-2.5 shrink-0 rounded-full', DV_STATUS_COLOR[item.value] ?? FALLBACK_COLOR)} />
                                {item.label}
                            </span>
                            <span className="text-lg font-semibold tabular-nums">{item.count}</span>
                        </div>
                    );

                    return data.can_open ? (
                        <Link key={item.value} href={`/dv-finance/vouchers?status=${item.value}`} className="block rounded-lg transition-colors hover:bg-muted">
                            {body}
                        </Link>
                    ) : (
                        <div key={item.value}>{body}</div>
                    );
                })}
            </div>
        </WidgetCard>
    );
}

export function FinanceReturnsWidget({ data }: { data: NonNullable<DashboardWidgets['finance_returns']> }) {
    return (
        <WidgetCard title="Pending Finance returns" description="DVs Finance sent back with remarks that the DV Processor has not reopened yet · oldest first">
            {data.rows.length === 0 ? (
                <EmptyNote positive>Finance has nothing waiting to be fixed.</EmptyNote>
            ) : (
                <ul className="-my-1 divide-y">
                    {data.rows.map((row) => {
                        const body = (
                            <div className="flex items-start justify-between gap-3 px-1 py-2.5">
                                <div className="min-w-0">
                                    <div className="truncate text-sm font-medium">
                                        DV {row.number}
                                        {row.po_number ? ` · PO ${row.po_number}` : ''}
                                    </div>
                                    <div className="truncate text-xs text-muted-foreground">
                                        {orDash(row.payee)} · returned {orDash(row.returned_on)}
                                    </div>
                                    {row.reason && <p className="mt-0.5 line-clamp-2 break-words text-xs text-muted-foreground">“{row.reason}”</p>}
                                </div>
                                <Badge variant={row.days_waiting > 0 ? 'destructive' : 'secondary'} className="shrink-0">
                                    {row.days_waiting === 0 ? 'today' : `${row.days_waiting}d waiting`}
                                </Badge>
                            </div>
                        );

                        return (
                            <li key={row.id}>
                                {data.can_open ? (
                                    <Link href={`/dv-finance/vouchers/${row.id}`} className="block rounded-md transition-colors hover:bg-muted/50">
                                        {body}
                                    </Link>
                                ) : (
                                    body
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {data.total > data.rows.length && (
                <p className="mt-3 text-xs text-muted-foreground">
                    Showing the {data.rows.length} oldest of {data.total} returned DVs.
                </p>
            )}
        </WidgetCard>
    );
}

export function PaymentPipelineWidget({ data }: { data: NonNullable<DashboardWidgets['payment_pipeline']> }) {
    const cells = [
        { key: 'no_dv', label: 'Delivered, no DV yet', cell: data.no_dv, tone: 'bg-amber-500/10' },
        { key: 'on_dv', label: 'On a DV, not paid yet', cell: data.on_dv, tone: 'bg-sky-500/10' },
        { key: 'paid', label: 'Paid (all time)', cell: data.paid, tone: 'bg-[#0f8a3e]/10' },
    ];

    return (
        <WidgetCard title="PO and DV summary" description="Deliveries that need payment, from delivery to payment (counted per delivery, one IAR each)">
            <div className="grid grid-cols-3 gap-3">
                {cells.map(({ key, label, cell, tone }) => (
                    <div key={key} className={cn('rounded-lg p-3', tone)}>
                        <div className="text-2xl font-semibold tabular-nums">{cell.count}</div>
                        <p className="text-xs text-muted-foreground">{label}</p>
                        <p className="mt-1 text-xs font-medium break-words tabular-nums">{formatPhp(cell.amount)}</p>
                    </div>
                ))}
            </div>
        </WidgetCard>
    );
}

// Step 8.2b: open replacement requests (Flow B), oldest first. The numbers and stages come from the server.
export function ReplacementQueueWidget({ data }: { data: NonNullable<DashboardWidgets['replacement_queue']> }) {
    const cells = [
        { key: 'open', label: 'Waiting for notice', value: data.open, tone: 'bg-amber-500/10' },
        { key: 'notice_requested', label: 'Notice requested', value: data.notice_requested, tone: 'bg-orange-500/10' },
        { key: 'pull_out', label: 'Pull-Out Form done', value: data.pull_out, tone: 'bg-sky-500/10' },
        { key: 'retrieved', label: 'With the supplier', value: data.retrieved, tone: 'bg-violet-500/10' },
    ];

    return (
        <WidgetCard title="Open replacement requests" description="Delivered items the supplier still has to replace">
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                {cells.map(({ key, label, value, tone }) => (
                    <div key={key} className={cn('rounded-lg p-3', tone)}>
                        <div className="text-2xl font-semibold tabular-nums">{value}</div>
                        <p className="text-xs text-muted-foreground">{label}</p>
                    </div>
                ))}
            </div>
            {data.rows.length === 0 ? (
                <EmptyNote positive>No open replacement requests.</EmptyNote>
            ) : (
                <ul className="mt-3 divide-y">
                    {data.rows.map((row) => {
                        const body = (
                            <div className="flex items-center gap-3 px-1 py-2">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-mono text-sm font-medium">{row.po_number}</p>
                                    <p className="truncate text-xs text-muted-foreground">{row.supplier}</p>
                                </div>
                                <Badge variant="secondary">{row.stage_label}</Badge>
                            </div>
                        );

                        return (
                            <li key={row.id}>
                                {data.can_open ? (
                                    <Link href={`/purchase-orders/${row.po_id}?tab=replacements`} className="block rounded-md hover:bg-muted/50">
                                        {body}
                                    </Link>
                                ) : (
                                    body
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {data.total > data.rows.length && <p className="mt-2 text-xs text-muted-foreground">Showing the oldest {data.rows.length} of {data.total}.</p>}
        </WidgetCard>
    );
}

// Step 8.1b: open termination requests (Flow A), oldest first. The numbers and stages come from the server.
export function TerminationQueueWidget({ data }: { data: NonNullable<DashboardWidgets['termination_queue']> }) {
    const cells = [
        { key: 'approval', label: 'Waiting for approval', value: data.approval, tone: 'bg-amber-500/10' },
        { key: 'to_legal', label: 'Approved, send to Legal', value: data.to_legal, tone: 'bg-orange-500/10' },
        { key: 'with_legal', label: 'With Legal', value: data.with_legal, tone: 'bg-sky-500/10' },
    ];

    return (
        <WidgetCard title="Termination requests" description="Open requests: waiting for approval, or for the Notice of Termination">
            <div className="grid grid-cols-3 gap-3">
                {cells.map(({ key, label, value, tone }) => (
                    <div key={key} className={cn('rounded-lg p-3', tone)}>
                        <div className="text-2xl font-semibold tabular-nums">{value}</div>
                        <p className="text-xs text-muted-foreground">{label}</p>
                    </div>
                ))}
            </div>
            {data.rows.length === 0 ? (
                <EmptyNote positive>No open termination requests.</EmptyNote>
            ) : (
                <ul className="mt-3 divide-y">
                    {data.rows.map((row) => {
                        const body = (
                            <div className="flex items-center gap-3 px-1 py-2">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-mono text-sm font-medium">{row.po_number}</p>
                                    <p className="truncate text-xs text-muted-foreground">{row.supplier}</p>
                                </div>
                                <Badge variant="secondary">{row.stage_label}</Badge>
                            </div>
                        );

                        return (
                            <li key={row.id}>
                                {data.can_open ? (
                                    <Link href={`/purchase-orders/${row.po_id}?tab=termination`} className="block rounded-md hover:bg-muted/50">
                                        {body}
                                    </Link>
                                ) : (
                                    body
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {data.total > data.rows.length && <p className="mt-2 text-xs text-muted-foreground">Showing the oldest {data.rows.length} of {data.total}.</p>}
        </WidgetCard>
    );
}
