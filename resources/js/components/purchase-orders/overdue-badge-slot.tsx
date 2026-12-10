import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';

/**
 * Step 8.3a: the overdue badge next to a due date (PO list table and card, PO page Details tab).
 *
 * The server decides everything (App\Support\PoTiming, the same function as the dashboard and the Delays page):
 * `timing` is null while the PO is on time, not verified, closed or fully delivered, and then nothing is drawn.
 * The file kept its old name so the three places that already used it only had to pass the prop.
 */
export type PoTimingBadge = {
    value: 'overdue' | 'past_grace' | string;
    label: string;
    days_late: number;
};

export default function OverdueBadgeSlot({ timing, className }: { timing?: PoTimingBadge | null; className?: string }) {
    if (!timing) {
        return null;
    }

    const pastGrace = timing.value === 'past_grace';
    const days = `${timing.days_late} ${timing.days_late === 1 ? 'day' : 'days'}`;

    return (
        <Badge
            data-slot="overdue-badge"
            variant={pastGrace ? 'destructive' : 'outline'}
            className={cn(
                'ml-2 align-middle whitespace-nowrap',
                !pastGrace && 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-300',
                className,
            )}
            title={pastGrace ? `Past the grace period: ${days} after the due date` : `${days} after the due date`}
        >
            {pastGrace ? `Past grace · ${days}` : `Overdue ${days}`}
        </Badge>
    );
}
