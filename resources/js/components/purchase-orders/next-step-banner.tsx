import { Link } from '@inertiajs/react';
import { ArrowRight, Clock, ListChecks } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

// "Your next step" on the pages of the process. The server (App\Support\NextStepRule) decides what it says; this only draws it.
// tone "action": the person can do something now (green box, and the target tab gets a dot). tone "wait": nothing to do yet (grey box).
export type NextStep = {
    key: string;
    title: string;
    message: string;
    tone: 'action' | 'wait';
    tab: string | null; // a tab of the PO page to open, e.g. "documents"
    href: string | null; // or a page to go to
    cta: string | null; // label of the href button
};

type Props = {
    step: NextStep | null;
    // The three below matter only on a page with tabs (the PO page).
    currentTab?: string;
    tabLabels?: Record<string, string>;
    onOpenTab?: (tab: string) => void;
};

export default function NextStepBanner({ step, currentTab = '', tabLabels = {}, onOpenTab }: Props) {
    if (!step) {
        return null;
    }

    const action = step.tone === 'action';
    const Icon = action ? ListChecks : Clock;
    // A link button (a page to open) wins over the tab button; the target tab still gets its dot on the PO page.
    const showTabButton = onOpenTab !== undefined && action && step.tab !== null && step.tab !== currentTab && !step.href;

    return (
        <div
            role="status"
            className={cn(
                'flex flex-wrap items-center justify-between gap-4 rounded-xl border p-4',
                action ? 'border-2 border-[#0f8a3e]/40 bg-[#0f8a3e]/5 dark:border-[#f5e400]/40 dark:bg-[#f5e400]/5' : 'border-dashed bg-muted/30',
            )}
        >
            <div className="flex min-w-0 items-start gap-3">
                <Icon className={cn('mt-0.5 size-5 shrink-0', action ? 'text-[#0f8a3e] dark:text-[#f5e400]' : 'text-muted-foreground')} />
                <div className="min-w-0 space-y-0.5">
                    <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">{action ? 'Your next step' : 'Waiting'}</p>
                    <p className="font-semibold">{step.title}</p>
                    <p className="text-sm break-words text-muted-foreground">{step.message}</p>
                </div>
            </div>

            {showTabButton && step.tab && (
                <Button
                    type="button"
                    className="bg-[#0f8a3e] text-white hover:bg-[#0b5a2b] dark:bg-[#f5e400] dark:text-black dark:hover:bg-[#f5e400]/90"
                    onClick={() => onOpenTab?.(step.tab as string)}
                >
                    Open the {tabLabels[step.tab] ?? step.tab} tab <ArrowRight className="size-4" />
                </Button>
            )}

            {action && step.href && step.href.startsWith('#') && (
                <Button
                    type="button"
                    className="bg-[#0f8a3e] text-white hover:bg-[#0b5a2b] dark:bg-[#f5e400] dark:text-black dark:hover:bg-[#f5e400]/90"
                    onClick={() => document.getElementById((step.href as string).slice(1))?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
                >
                    {step.cta ?? 'Go there'} <ArrowRight className="size-4" />
                </Button>
            )}

            {action && step.href && !step.href.startsWith('#') && (
                <Button asChild className="bg-[#0f8a3e] text-white hover:bg-[#0b5a2b] dark:bg-[#f5e400] dark:text-black dark:hover:bg-[#f5e400]/90">
                    <Link href={step.href}>
                        {step.cta ?? 'Open'} <ArrowRight className="size-4" />
                    </Link>
                </Button>
            )}
        </div>
    );
}
