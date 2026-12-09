import { useEffect, useRef } from 'react';
import type { NextStep } from '@/components/purchase-orders/next-step-banner';

// When the next step CHANGES while the person is on the page (e.g. the last file was uploaded, so "Upload the documents" becomes
// "Mark complete"), scroll to the section the new step points at (an href like "#documents"). It does nothing on the first
// render, so opening a page never jumps. The server decides the step; this only moves the page.
export function useScrollToStep(step: NextStep | null) {
    const last = useRef<string | null>(step?.key ?? null);

    useEffect(() => {
        const key = step?.key ?? null;

        if (key !== last.current && step?.tone === 'action' && step.href?.startsWith('#')) {
            window.setTimeout(() => document.getElementById((step.href as string).slice(1))?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 150);
        }

        last.current = key;
    }, [step]);
}

// A ring around the section the step points at, so the eye finds it after the scroll.
export function stepRing(step: NextStep | null, anchor: string): string {
    return step?.tone === 'action' && step.href === `#${anchor}` ? 'rounded-xl ring-2 ring-[#0f8a3e]/50 dark:ring-[#f5e400]/50' : '';
}
