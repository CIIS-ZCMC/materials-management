import { Badge } from '@/components/ui/badge';

// Step 7.1. The server works out every state and every reason (PaymentReadinessRule); these pages only draw what they are told.

export type StateValue = 'ready' | 'needs_override' | 'ready_with_override' | 'blocked';

export type PaymentState = { value: StateValue; label: string };

export const PROVISIONAL_NOTE = 'Checks and the checklist are provisional, pending MMS confirmation.';

// What the PO page gets as purchaseOrder.payment (PaymentReviewService::panel).
export type PoPaymentData = {
    can_start: boolean;
    blocked_reason: string | null;
    can_view: boolean;
    provisional: boolean;
    reviews: { id: number; state: PaymentState; deliveries: number; created_at: string | null }[];
    // Step 7.2: the DVs of this PO.
    vouchers?: { id: number; number: string; status: { value: string; label: string } }[];
};

export function PaymentStateBadge({ state }: { state: PaymentState }) {
    const variant = state.value === 'ready' || state.value === 'ready_with_override' ? 'secondary' : state.value === 'blocked' ? 'destructive' : 'outline';

    return <Badge variant={variant}>{state.label}</Badge>;
}
