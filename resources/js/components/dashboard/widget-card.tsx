import { Link } from '@inertiajs/react';
import { CheckCircle2, Clock } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { cn } from '@/lib/utils';

// Building blocks of the dashboard (step 9.1). Brand colors: green #0f8a3e / #0b5a2b, yellow #f5e400.

type StatCardProps = {
    title: string;
    value: number | string;
    hint?: string;
    icon: LucideIcon;
    // "alert" turns the icon and the number red; used only when the number means trouble.
    alert?: boolean;
    // Step 9.1d: with an href the whole card is a link; newCount > 0 adds a "+N new" pill (see config dashboard.recent_hours).
    href?: string;
    newCount?: number;
};

export function StatCard({ title, value, hint, icon: Icon, alert = false, href, newCount = 0 }: StatCardProps) {
    const card = (
        <div className={cn('flex items-center gap-3 rounded-xl border bg-card p-4 shadow-sm', href && 'transition-shadow hover:shadow-md')}>
            <div
                className={cn(
                    'flex size-11 shrink-0 items-center justify-center rounded-lg',
                    alert
                        ? 'bg-destructive/10 text-destructive'
                        : 'bg-[#0f8a3e]/10 text-[#0f8a3e] dark:bg-[#f5e400]/10 dark:text-[#f5e400]',
                )}
            >
                <Icon className="size-5" />
            </div>
            <div className="min-w-0 flex-1">
                <div className="flex items-center gap-2">
                    <p className="truncate text-xs text-muted-foreground">{title}</p>
                    {newCount > 0 && (
                        <span
                            className="ml-auto shrink-0 rounded-full bg-[#0f8a3e] px-2 py-0.5 text-[11px] leading-none font-semibold text-white tabular-nums dark:bg-[#f5e400] dark:text-black"
                            aria-label={`${newCount} new`}
                        >
                            +{newCount} new
                        </span>
                    )}
                </div>
                <p className={cn('text-2xl leading-tight font-semibold tabular-nums', alert && 'text-destructive')}>{value}</p>
                {hint && <p className="truncate text-xs text-muted-foreground">{hint}</p>}
            </div>
        </div>
    );

    return href ? (
        <Link href={href} className="block rounded-xl focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
            {card}
        </Link>
    ) : (
        card
    );
}

type WidgetCardProps = {
    title: string;
    description?: string;
    children: ReactNode;
    className?: string;
};

// A card only as tall as its content. It must never be stretched to match a neighbour: put widgets inside <Masonry>.
export function WidgetCard({ title, description, children, className }: WidgetCardProps) {
    return (
        <Card className={cn('gap-3 py-4', className)}>
            <CardHeader className="gap-1 px-5">
                <CardTitle className="text-base">{title}</CardTitle>
                {description && <CardDescription className="text-xs">{description}</CardDescription>}
            </CardHeader>
            <CardContent className="px-5">{children}</CardContent>
        </Card>
    );
}

// Two columns from the lg breakpoint, one below. Each card keeps its own height (no empty space in short cards),
// and whichever widgets the user is allowed to see just flow into the columns.
export function Masonry({ children }: { children: ReactNode }) {
    return <div className="columns-1 gap-4 lg:columns-2 [&>*]:mb-4 [&>*]:break-inside-avoid">{children}</div>;
}

export function EmptyNote({ children, positive = false }: { children: ReactNode; positive?: boolean }) {
    return (
        <div
            className={cn(
                'flex items-center justify-center gap-2 rounded-lg border border-dashed px-4 py-5 text-center text-sm',
                positive ? 'border-[#0f8a3e]/30 text-[#0b5a2b] dark:text-[#f5e400]' : 'text-muted-foreground',
            )}
        >
            {positive && <CheckCircle2 className="size-4 shrink-0" />}
            <span>{children}</span>
        </div>
    );
}

type Segment = { value: number; className: string };

// One horizontal bar split into coloured parts (a part is as wide as its share of the total).
export function StackedBar({ segments, label }: { segments: Segment[]; label: string }) {
    const parts = segments.filter((segment) => segment.value > 0);

    return (
        <div className="flex h-3 w-full gap-0.5 overflow-hidden rounded-full bg-muted" role="img" aria-label={label}>
            {parts.map((segment, index) => (
                <div key={index} className={segment.className} style={{ flexGrow: segment.value, flexBasis: 0 }} />
            ))}
        </div>
    );
}

// A colour dot, a label and a number. Zero rows fade so the eye goes to what has something in it.
export function LegendRow({ color, label, count }: { color: string; label: string; count: number }) {
    return (
        <div className={cn('flex items-center gap-2 text-sm', count === 0 && 'text-muted-foreground opacity-60')}>
            <span className={cn('size-2.5 shrink-0 rounded-full', color)} />
            <span className="min-w-0 flex-1 truncate">{label}</span>
            <span className="font-medium tabular-nums">{count}</span>
        </div>
    );
}

type PlaceholderProps = {
    title: string;
    description: string;
    step: string;
};

// A small card for a widget whose step is not built yet (the list lives in config/dashboard.php).
export function PlaceholderWidget({ title, description, step }: PlaceholderProps) {
    return (
        <div className="flex flex-col gap-1.5 rounded-xl border border-dashed bg-muted/20 p-4">
            <div className="flex items-start justify-between gap-2">
                <h3 className="text-sm font-semibold">{title}</h3>
                <span className="inline-flex shrink-0 items-center gap-1 rounded-full border border-[#0f8a3e]/30 bg-[#f5e400]/30 px-2 py-0.5 text-[11px] font-medium text-[#0b5a2b] dark:text-[#f5e400]">
                    <Clock className="size-3" />
                    Step {step}
                </span>
            </div>
            <p className="text-xs text-muted-foreground">{description}</p>
        </div>
    );
}