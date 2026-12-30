import { Link } from '@inertiajs/react';
import { EmptyNote, WidgetCard } from '@/components/dashboard/widget-card';
import type { DashboardWidgets } from '@/components/dashboard/dashboard-types';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';

// Decision 91: unpaid deliveries near or past the payment limit. The server does all the date work.
export function PaymentAgeWidget({ data }: { data: NonNullable<DashboardWidgets['payment_age']> }) {
    return (
        <WidgetCard title={`${data.limit}-day payment monitoring`} description={`Unpaid deliveries received ${data.warn} or more days ago · oldest first`}>
            {data.total === 0 ? (
                <EmptyNote positive>No unpaid delivery is {data.warn} days old yet.</EmptyNote>
            ) : (
                <>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="rounded-lg bg-red-500/10 p-3">
                            <div className="text-2xl font-semibold tabular-nums">{data.late}</div>
                            <p className="text-xs text-muted-foreground">Past {data.limit} days</p>
                        </div>
                        <div className="rounded-lg bg-amber-500/10 p-3">
                            <div className="text-2xl font-semibold tabular-nums">{data.near}</div>
                            <p className="text-xs text-muted-foreground">
                                Day {data.warn} to {data.limit}
                            </p>
                        </div>
                    </div>
                    <ul className="mt-3 divide-y">
                        {data.rows.map((row) => {
                            const body = (
                                <div className="flex items-center justify-between gap-3 px-1 py-2">
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-medium">PO {row.po_number}</p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            IAR {row.iar_number} · received {row.received_on}
                                        </p>
                                    </div>
                                    <Badge variant={row.late ? 'destructive' : 'secondary'} className={cn('shrink-0', !row.late && 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200')}>
                                        Day {row.days}
                                    </Badge>
                                </div>
                            );

                            return (
                                <li key={row.id}>
                                    {data.can_open ? (
                                        <Link href={`/purchase-orders/${row.purchase_order_id}`} className="block rounded-md transition-colors hover:bg-muted/50">
                                            {body}
                                        </Link>
                                    ) : (
                                        body
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                    {data.total > data.rows.length && (
                        <p className="mt-3 text-xs text-muted-foreground">
                            Showing the {data.rows.length} oldest of {data.total}.
                        </p>
                    )}
                </>
            )}
        </WidgetCard>
    );
}
