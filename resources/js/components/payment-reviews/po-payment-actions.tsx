import { Link } from '@inertiajs/react';
import { ClipboardCheck } from 'lucide-react';
import { PaymentStateBadge } from '@/components/payment-reviews/payment-shared';
import type { PoPaymentData } from '@/components/payment-reviews/payment-shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

// Header of the PO page (step 7.1): "Payment review" for the DV Processor, and a link to each open review for people who may read them.
// The server decides can_start and can_view; hiding a button is for convenience only (the Policy is the real protection).
export default function PoPaymentActions({ poId, payment }: { poId: number; payment: PoPaymentData }) {
    const vouchers = payment.vouchers ?? [];

    if (!payment.can_start && !(payment.can_view && payment.reviews.length > 0) && vouchers.length === 0) {
        return null;
    }

    return (
        <>
            {payment.can_start && (
                <Button asChild size="sm" variant="outline">
                    <Link href={`/payment-reviews/create?purchase_order=${poId}`}>
                        <ClipboardCheck className="size-4" /> Payment review
                    </Link>
                </Button>
            )}

            {payment.can_view &&
                payment.reviews.map((review) => (
                    <Link
                        key={review.id}
                        href={`/payment-reviews/${review.id}`}
                        className="inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs underline-offset-4 hover:underline"
                    >
                        Review #{review.id} <PaymentStateBadge state={review.state} />
                    </Link>
                ))}

            {vouchers.map((v) => (
                <Link key={v.id} href={`/dv-finance/vouchers/${v.id}`} className="inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs underline-offset-4 hover:underline">
                    DV {v.number} <Badge variant="outline">{v.status.label}</Badge>
                </Link>
            ))}
        </>
    );
}
