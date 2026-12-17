import type { FlowStep } from '@/components/dv-finance/flow-strip';

// The progress bar of the PO page: Submitted, Verified, Delivery, Property docs, Payment review, DV, IAR transmittal, Finance.
// The server sends only facts (`journey`, worked out on every request, never saved); this file turns them into steps.
// A step is done / current (the first step that is not done = what comes next) / todo, or alert (needs attention) or void (the PO ended).
export type PoJourney = {
    progress: 'not_delivered' | 'partial' | 'full' | null;
    // Delivered lines and how many still wait for an equipment decision or a PAR / Sub-PAR / ICS (can_open: the person may open those pages).
    property: { total: number; pending: number; can_open: boolean };
    review: { id: number | null } | null;
    // Step 7.3b: the DV the PO is waiting on (the latest one that is not paid yet, else the latest). id and number are null when the person may not
    // read DVs; handovers = recorded handovers to Finance, received = Finance confirmed receipt.
    dv: {
        id: number | null;
        number: string | null;
        status: string;
        transmitted: boolean;
        printed: boolean;
        handovers: number;
        received: boolean;
        return_reason: string | null;
    } | null;
};

type Input = {
    status: { value: string; label: string };
    journey: PoJourney;
    // true when the person may open payment reviews; without it the review step is not a link (the DV step links when the server sent a DV id)
    canOpenPayment: boolean;
    onOpenDeliveries: () => void;
};

const VERIFIED_OR_LATER = ['verified', 'for_termination_approval', 'for_termination', 'cancelled', 'terminated'];
const DV_SENT = ['for_finance_processing', 'received_by_finance', 'payment_disbursed'];

export function buildPoSteps({ status, journey, canOpenPayment, onOpenDeliveries }: Input): FlowStep[] {
    const { progress, property, review, dv } = journey;
    const s = status.value;

    const deliveryLabel =
        progress === 'full' ? 'Fully delivered' : progress === 'partial' ? 'Partially delivered' : progress === 'not_delivered' ? 'Awaiting delivery' : 'Delivery';

    // Step 7.3b: Finance's part of the DV, from the DV facts. A handover or Finance's receipt both prove the package went to Finance.
    const paid = dv?.status === 'payment_disbursed';
    const withFinance = !!dv && (dv.handovers > 0 || dv.received || paid);
    const toHandOver = dv?.status === 'for_finance_processing' && !withFinance;
    const financeLabel = paid
        ? 'Finance: paid'
        : dv?.status === 'received_by_finance'
          ? 'Finance: payment pending'
          : dv?.status === 'for_finance_processing' && withFinance
            ? 'Finance: waiting for receipt'
            : 'Finance';

    const steps: FlowStep[] = [
        { label: 'Submitted', state: s !== 'draft' ? 'done' : 'todo' },
        { label: 'Verified', state: VERIFIED_OR_LATER.includes(s) ? 'done' : 'todo' },
        { label: deliveryLabel, state: progress === 'full' ? 'done' : 'todo', onClick: onOpenDeliveries },
        // Property documents are a soft step: done when every delivered line is settled (a PO with no equipment is settled by its
        // "not equipment" decisions), or once a review or DV exists (the MMS Head may override pending ones), and never before something was delivered.
        {
            label: property.pending > 0 ? `Property docs (${property.pending} pending)` : 'Property docs',
            state: review || dv || (property.total > 0 && property.pending === 0) ? 'done' : 'todo',
            href: property.can_open && property.total > 0 ? `/property-documents?tab=${property.pending > 0 ? 'pending' : 'done'}` : undefined,
        },
        {
            label: review?.id ? `Payment review #${review.id}` : 'Payment review',
            state: review || dv ? 'done' : 'todo',
            href: canOpenPayment && review?.id ? `/payment-reviews/${review.id}` : undefined,
        },
        {
            label: dv?.number ? `DV ${dv.number}` : 'DV',
            state: dv && DV_SENT.includes(dv.status) ? 'done' : 'todo',
            href: dv?.id ? `/dv-finance/vouchers/${dv.id}` : undefined,
        },
        { label: toHandOver ? 'IAR transmittal (to hand over)' : 'IAR transmittal', state: withFinance ? 'done' : 'todo' },
        { label: financeLabel, state: paid ? 'done' : 'todo' },
    ];

    // Problems: show the step that is stuck, and do not claim anything later.
    const stopAt = (index: number, label: string, state: 'alert' | 'void') => {
        steps[index] = { ...steps[index], label, state };
        for (let i = index + 1; i < steps.length; i++) {
            steps[i] = { ...steps[i], state: 'todo' };
        }
    };

    if (s === 'escalated') {
        stopAt(1, 'Returned to Procurement', 'alert');

        return steps;
    }

    if (s === 'for_termination_approval' || s === 'for_termination') {
        stopAt(2, status.label, 'alert');

        return steps;
    }

    if (s === 'cancelled' || s === 'terminated') {
        stopAt(2, status.label, 'void');

        return steps;
    }

    if (dv?.status === 'returned') {
        stopAt(5, dv.number ? `DV ${dv.number} returned` : 'DV returned', 'alert');

        return steps;
    }

    // No problem: the first step that is not done is what comes next.
    const next = steps.findIndex((step) => step.state === 'todo');

    if (next !== -1) {
        steps[next] = { ...steps[next], state: 'current' };
    }

    return steps;
}