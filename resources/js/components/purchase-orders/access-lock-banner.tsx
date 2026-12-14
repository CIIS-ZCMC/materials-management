import { Lock, LockOpen } from 'lucide-react';
import ReopenAccessDialog from '@/components/purchase-orders/reopen-access-dialog';

// Step 8.3b: the grace-period lock of the PO page. The server (App\Support\DeliveryRule::graceLockReason) decides; this only draws it.
export type PoAccess = {
    locked: boolean;
    reason: string | null;
    can_reopen: boolean;
    reopen_days: number;
    reopened_until: string | null;
    reopened_by: string | null;
    reopened_reason: string | null;
};

export default function AccessLockBanner({ access, poId, poNumber }: { access: PoAccess; poId: number; poNumber: string }) {
    if (access.locked) {
        return (
            <div role="status" className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-destructive/40 bg-destructive/5 p-4">
                <div className="flex min-w-0 items-start gap-3">
                    <Lock className="mt-0.5 size-5 shrink-0 text-destructive" />
                    <div className="min-w-0 space-y-0.5">
                        <p className="font-semibold">Locked after the grace period</p>
                        <p className="text-sm break-words text-muted-foreground">
                            {access.reason} Documents, property papers and payment of earlier deliveries are not affected.
                        </p>
                    </div>
                </div>
                {access.can_reopen && <ReopenAccessDialog poId={poId} poNumber={poNumber} days={access.reopen_days} />}
            </div>
        );
    }

    if (access.reopened_until) {
        return (
            <div role="status" className="flex items-start gap-3 rounded-xl border border-dashed bg-muted/30 p-4">
                <LockOpen className="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                <div className="min-w-0 space-y-0.5">
                    <p className="font-semibold">Reopened until {access.reopened_until}</p>
                    <p className="text-sm break-words text-muted-foreground">
                        {access.reopened_by ? `${access.reopened_by}: ` : ''}
                        {access.reopened_reason}
                    </p>
                </div>
            </div>
        );
    }

    return null;
}
