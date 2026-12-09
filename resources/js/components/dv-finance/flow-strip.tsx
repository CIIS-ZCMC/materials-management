import { Link } from '@inertiajs/react';
import { Check, ChevronRight, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { cn } from '@/lib/utils';

// Where this record sits in Part 4: Deliveries, Payment review, DV, IAR transmittal, Finance (step 7.2 redesign).
// Only draws what it is told; the page works out each state.
// Two separate things are shown:
//  - state: how far the record has got (done / current = the next thing to do / todo / void = cancelled or voided / alert = needs attention).
//  - viewing: the page the user is looking at right now. Exactly one step should have it. It gets a highlighted tab
//    with an underline (same look as DvNav), is not a link (you are already there) and has aria-current="page".
export type FlowStep = {
    label: string;
    state: 'done' | 'current' | 'todo' | 'void' | 'alert';
    href?: string;
    // A step that changes something on the same page (for example opens a tab) instead of going to another page.
    onClick?: () => void;
    viewing?: boolean;
};

// compact = tighter spacing; wrap = steps wrap onto a second line instead of scrolling sideways (used when there are many steps).
export default function FlowStrip({
    steps,
    label = 'Progress of this payment',
    compact = false,
    wrap = false,
}: {
    steps: FlowStep[];
    label?: string;
    compact?: boolean;
    wrap?: boolean;
}) {
    const list = useRef<HTMLOListElement>(null);

    // On a narrow screen the strip scrolls sideways: bring the step you are on (or the next one to do) into view, inside the strip only.
    useEffect(() => {
        const box = list.current;
        const target = box?.querySelector<HTMLElement>('[data-focus="true"]');

        if (box && target && box.scrollWidth > box.clientWidth) {
            box.scrollTo({ left: Math.max(0, target.offsetLeft - box.clientWidth / 2 + target.clientWidth / 2), behavior: 'auto' });
        }
    }, [steps]);

    return (
        <ol ref={list} className={cn('relative flex items-center rounded-xl border bg-card text-sm shadow-sm', wrap ? 'flex-wrap gap-y-1' : 'overflow-x-auto', compact ? 'gap-0.5 px-3 py-2.5' : 'gap-1 px-4 py-3')} aria-label={label}>
            {steps.map((step, index) => {
                const inner = (
                    <>
                        <span
                            className={cn(
                                'flex size-6 shrink-0 items-center justify-center rounded-full border text-xs font-semibold',
                                step.state === 'done' && 'border-[#0f8a3e] bg-[#0f8a3e] text-white',
                                step.state === 'current' && 'border-[#0f8a3e] bg-[#0f8a3e]/10 text-[#0b5a2b] dark:text-[#f5e400]',
                                step.state === 'current' && !step.viewing && 'ring-2 ring-[#0f8a3e]/30',
                                step.state === 'todo' && 'border-dashed text-muted-foreground',
                                step.state === 'void' && 'border-destructive bg-destructive/10 text-destructive',
                                step.state === 'alert' && 'border-amber-500 bg-amber-500/10 text-amber-700 dark:text-amber-400',
                            )}
                        >
                            {step.state === 'done' ? <Check className="size-3.5" /> : step.state === 'void' ? <X className="size-3.5" /> : step.state === 'alert' ? '!' : index + 1}
                        </span>
                        <span
                            className={cn(
                                'whitespace-nowrap',
                                step.viewing && 'font-semibold text-foreground',
                                step.state === 'todo' && !step.viewing && 'text-muted-foreground',
                                step.state === 'void' && 'text-destructive line-through',
                                step.state === 'alert' && 'font-medium text-amber-700 dark:text-amber-400',
                            )}
                        >
                            {step.label}
                        </span>
                    </>
                );

                const base = cn('flex items-center rounded-md border-b-2 py-1', compact ? 'gap-1.5 px-1.5' : 'gap-2 px-2');

                return (
                    <li key={step.label} data-focus={step.viewing || (step.state === 'current' && !steps.some((s) => s.viewing)) ? 'true' : undefined} className="flex shrink-0 items-center gap-1">
                        {step.viewing ? (
                            // The page you are on: highlighted, underlined, not clickable.
                            <span
                                aria-current="page"
                                title="You are on this page"
                                className={cn(base, 'border-[#0f8a3e] bg-[#0f8a3e]/10 dark:border-[#f5e400] dark:bg-[#f5e400]/10')}
                            >
                                {inner}
                            </span>
                        ) : step.onClick ? (
                            <button type="button" onClick={step.onClick} className={cn(base, 'border-transparent transition-colors hover:bg-muted')}>
                                {inner}
                            </button>
                        ) : step.href ? (
                            <Link href={step.href} className={cn(base, 'border-transparent transition-colors hover:bg-muted')}>
                                {inner}
                            </Link>
                        ) : (
                            <span className={cn(base, 'border-transparent')}>{inner}</span>
                        )}
                        {index < steps.length - 1 && <ChevronRight className={cn('shrink-0 text-muted-foreground/60', compact ? 'size-3.5' : 'size-4')} />}
                    </li>
                );
            })}
        </ol>
    );
}