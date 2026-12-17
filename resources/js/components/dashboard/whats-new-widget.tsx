import { Link } from '@inertiajs/react';
import { Ban, ChevronRight, ClipboardList, Package, RefreshCw, RotateCcw, Truck } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';
import type { DashboardWidgets, WhatsNewItem, WhatsNewKind } from './dashboard-types';
import { EmptyNote, WidgetCard } from './widget-card';

// Step 9.1d. The "What's new" card: what appeared in the last few hours, newest first. Each row is a link to the record
// (or plain text when the person may not open it). The server decides what a person receives; nothing is checked here.

const ICON: Record<WhatsNewKind, LucideIcon> = {
    po_added: ClipboardList,
    delivery_recorded: Truck,
    dv_returned: RotateCcw,
    property_line: Package,
    termination: Ban,
    replacement: RefreshCw,
    po_returned: RotateCcw,
};

function Row({ item }: { item: WhatsNewItem }) {
    const Icon = ICON[item.kind] ?? ClipboardList;
    const returned = item.kind === 'dv_returned' || item.kind === 'po_returned';

    const body = (
        <div className="flex items-center gap-3 rounded-md px-2 py-2">
            <div
                className={cn(
                    'flex size-8 shrink-0 items-center justify-center rounded-md',
                    returned
                        ? 'bg-destructive/10 text-destructive'
                        : 'bg-[#0f8a3e]/10 text-[#0f8a3e] dark:bg-[#f5e400]/10 dark:text-[#f5e400]',
                )}
            >
                <Icon className="size-4" />
            </div>
            <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{item.title}</p>
                {item.detail && <p className="truncate text-xs text-muted-foreground">{item.detail}</p>}
            </div>
            <span className="shrink-0 text-xs text-muted-foreground">{item.ago}</span>
            {item.href && <ChevronRight className="size-4 shrink-0 text-muted-foreground" />}
        </div>
    );

    return item.href ? (
        <Link href={item.href} className="block rounded-md transition-colors hover:bg-muted/50">
            {body}
        </Link>
    ) : (
        body
    );
}

export function WhatsNewWidget({ data }: { data: NonNullable<DashboardWidgets['whats_new']> }) {
    const total = data.counts.pos + data.counts.deliveries + data.counts.property + data.counts.dvs + data.counts.terminations + data.counts.replacements + data.counts.returned;

    return (
        <WidgetCard title="What's new" description={`Last ${data.hours} hours · ${total} new`}>
            {data.items.length === 0 ? (
                <EmptyNote positive>{`Nothing new in the last ${data.hours} hours.`}</EmptyNote>
            ) : (
                <>
                    <ul className="divide-y">
                        {data.items.map((item) => (
                            <li key={item.key}>
                                <Row item={item} />
                            </li>
                        ))}
                    </ul>
                    {total > data.items.length && (
                        <p className="mt-2 text-xs text-muted-foreground">
                            Showing the latest {data.items.length} of {total}.
                        </p>
                    )}
                </>
            )}
        </WidgetCard>
    );
}