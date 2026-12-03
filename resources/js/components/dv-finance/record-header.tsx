import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

// Shared pieces of the payment review and DV pages (step 7.2 redesign). Brand colors: green #0f8a3e / #0b5a2b, yellow #f5e400.

// The one filled button of a page: the thing the user most likely wants to do next (Save, Generate DV, Open the DV).
export const brandButton = 'bg-[#0f8a3e] text-white hover:bg-[#0b5a2b] dark:bg-[#f5e400] dark:text-black dark:hover:bg-[#f5e400]/90';

export function BackLink({ href, children }: { href: string; children: ReactNode }) {
    return (
        <Link href={href} className="inline-flex items-center gap-1.5 text-sm text-muted-foreground transition-colors hover:text-foreground">
            <ArrowLeft className="size-4" />
            {children}
        </Link>
    );
}

type ActionLinkProps = {
    href: string;
    icon: LucideIcon;
    children: ReactNode;
    // true = the filled, green "next step" button; false = a bordered button.
    primary?: boolean;
};

// A link that looks like a button, with an icon, so it is obvious it can be clicked.
export function ActionLink({ href, icon: Icon, children, primary = false }: ActionLinkProps) {
    return (
        <Button asChild variant={primary ? 'default' : 'outline'} className={cn(primary && brandButton)}>
            <Link href={href}>
                <Icon className="size-4" />
                {children}
            </Link>
        </Button>
    );
}

type RecordHeaderProps = {
    title: ReactNode;
    subtitle?: ReactNode;
    badges?: ReactNode;
    actions?: ReactNode;
};

export function RecordHeader({ title, subtitle, badges, actions }: RecordHeaderProps) {
    return (
        <header className="flex flex-wrap items-start justify-between gap-4">
            <div className="min-w-0 space-y-1">
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
                    {badges}
                </div>
                {subtitle && <p className="text-sm text-muted-foreground">{subtitle}</p>}
            </div>
            {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </header>
    );
}

// A bar fixed to the bottom of the screen while there is something to save, so the Save button is never out of reach.
export function StickyBar({ children }: { children: ReactNode }) {
    return (
        <div className="sticky bottom-0 z-10 -mx-4 border-t bg-background/95 px-4 py-3 shadow-[0_-4px_12px_-8px_rgba(0,0,0,0.25)] backdrop-blur">
            <div className="flex flex-wrap items-center justify-between gap-3">{children}</div>
        </div>
    );
}

export function SavedText({ children }: { children: ReactNode }) {
    return (
        <span role="status" className="text-sm font-medium text-[#0b5a2b] dark:text-[#f5e400]">
            ✓ {children}
        </span>
    );
}

export function UnsavedText() {
    return <span className="text-sm font-medium text-amber-700 dark:text-amber-400">● Unsaved changes</span>;
}
