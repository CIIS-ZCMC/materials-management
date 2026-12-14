import { useForm } from '@inertiajs/react';
import { LockOpen } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

type Props = {
    poId: number;
    poNumber: string;
    days: number; // how long a reopen lasts (config mms.delivery.reopen_days)
    returnTo?: 'delays'; // press it on the Delays page and you come back to that page
    size?: 'sm' | 'default';
};

/**
 * Step 8.3b: the "Reopen PO" button and its dialog (a reason is required). Used on the PO page banner and on the Delays page.
 * The server does the real checks (po.reopen, and that the PO is really locked); the checks here only save a round trip.
 * React note: useState keeps "is the dialog open"; useForm keeps the reason, the errors and the "sending" flag together.
 */
export default function ReopenAccessDialog({ poId, poNumber, days, returnTo, size = 'sm' }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm<{ reason: string; return_to: string }>({ reason: '', return_to: returnTo ?? '' });
    const formError = (form.errors as Record<string, string>).form;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.clearErrors();

        if (form.data.reason.trim().length < 10) {
            form.setError('reason', 'The reason needs at least 10 characters.');

            return;
        }

        form.post(`/purchase-orders/${poId}/reopen-access`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('reason');
                setOpen(false);
            },
        });
    }

    return (
        <>
            <Button size={size} onClick={() => setOpen(true)}>
                <LockOpen className="size-4" /> Reopen PO
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => {
                    setOpen(next);

                    if (!next) {
                        form.clearErrors();
                    }
                }}
            >
                <DialogContent>
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Reopen PO {poNumber}</DialogTitle>
                            <DialogDescription>
                                MMS can record deliveries and delivered quantities again for {days} calendar days from today. After that the PO locks again
                                unless it is fully delivered, extended or reopened. The reason and your name are saved in the history and the audit log.
                            </DialogDescription>
                        </DialogHeader>

                        {formError && <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{formError}</p>}

                        <div className="grid gap-2">
                            <Label htmlFor={`reopen-reason-${poId}`}>Reason</Label>
                            <textarea
                                id={`reopen-reason-${poId}`}
                                rows={3}
                                maxLength={500}
                                value={form.data.reason}
                                onChange={(e) => form.setData('reason', e.target.value)}
                                className="border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                placeholder="For example: supplier confirmed delivery on Friday, goods are at the warehouse gate"
                            />
                            <InputError message={form.errors.reason} />
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Reopen PO
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
