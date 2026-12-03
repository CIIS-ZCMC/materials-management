import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

// One tab style for the whole app, copied from the DV & Finance tabs: the active tab has a light brand-green background and a
// green underline (yellow in dark mode).
// Use it for page tabs (give an item `href`, it becomes a link) and for in-page tabs (give it `onClick`, it becomes a button).
// `count` draws a small number pill after the label. `compact` is for a second row of tabs under a page-level row.
// `wrap` lets the tabs wrap onto a second line (phones) instead of scrolling sideways.
export type PageTabItem = {
    key: string;
    label: string;
    active: boolean;
    icon?: LucideIcon;
    count?: number;
    // A small pulsing dot: "this tab has something for you to do" (used by the PO page's next step).
    attention?: boolean;
    href?: string;
    onClick?: () => void;
};

type Props = {
    items: PageTabItem[];
    label: string; // aria-label of the tab row
    compact?: boolean;
    wrap?: boolean;
    className?: string;
};

export default function PageTabs({ items, label, compact = false, wrap = false, className }: Props) {
    const allLinks = items.every((item) => item.href);

    const tabClass = (active: boolean) =>
        cn(
            'inline-flex shrink-0 items-center gap-2 rounded-t-md border-b-2 font-medium whitespace-nowrap transition-colors',
            compact ? 'px-3 py-2 text-sm' : 'px-4 py-2.5 text-sm',
            active
                ? 'border-[#0f8a3e] bg-[#0f8a3e]/10 text-[#0b5a2b] dark:border-[#f5e400] dark:bg-[#f5e400]/10 dark:text-[#f5e400]'
                : 'border-transparent text-muted-foreground hover:bg-muted/60 hover:text-foreground',
        );

    const content = (item: PageTabItem) => (
        <>
            {item.icon && <item.icon className={cn('size-4', item.active && 'text-[#0f8a3e] dark:text-[#f5e400]')} />}
            {item.label}
            {item.attention && (
                <span className="relative flex size-2.5">
                    <span className="absolute inline-flex size-full rounded-full bg-amber-400 opacity-75 motion-safe:animate-ping" />
                    <span className="relative inline-flex size-2.5 rounded-full bg-amber-500" />
                    <span className="sr-only">needs your action</span>
                </span>
            )}
            {item.count !== undefined && (
                <span
                    className={cn(
                        'rounded-full px-1.5 text-xs leading-5 tabular-nums',
                        item.active ? 'bg-[#0f8a3e]/15 text-[#0b5a2b] dark:bg-[#f5e400]/20 dark:text-[#f5e400]' : 'bg-muted text-muted-foreground',
                    )}
                >
                    {item.count}
                </span>
            )}
        </>
    );

    const rowClass = cn('flex gap-1 border-b', wrap ? 'flex-wrap' : '-mx-4 overflow-x-auto px-4 md:mx-0 md:px-0', className);

    const row = items.map((item) =>
        item.href ? (
            <Link key={item.key} href={item.href} aria-current={item.active ? 'page' : undefined} className={cn('-mb-px', tabClass(item.active))}>
                {content(item)}
            </Link>
        ) : (
            <button
                key={item.key}
                type="button"
                role="tab"
                aria-selected={item.active}
                onClick={item.onClick}
                className={cn('-mb-px', tabClass(item.active))}
            >
                {content(item)}
            </button>
        ),
    );

    return allLinks ? (
        <nav aria-label={label} className={rowClass}>
            {row}
        </nav>
    ) : (
        <div role="tablist" aria-label={label} className={rowClass}>
            {row}
        </div>
    );
}