import { useForm } from '@inertiajs/react';
import { FileWarning } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

type Props = { poId: number; poNumber: string; daysLate: number; dueDate: string };

/** Step 8.3c: "Request Notice to Terminate" with a pre-filled reason. The server checks permission and the past-grace rule. */
export default function RequestTerminationDialog({ poId, poNumber, daysLate, dueDate }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: `Delivery is ${daysLate} days past the due date (${dueDate}) and the grace period has ended.` });
    const formError = (form.errors as Record<string, string>).form;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`/purchase-orders/${poId}/termination/from-delay`, { preserveScroll: true, onSuccess: () => setOpen(false) });
    }

    return (
        <>
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                <FileWarning className="size-4" /> Request Notice to Terminate
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Request Notice to Terminate: PO {poNumber}</DialogTitle>
                            <DialogDescription>This starts a termination request in your name. It still has to be verified and go through the rest of the steps.</DialogDescription>
                        </DialogHeader>
                        {formError && <p className="text-sm text-destructive">{formError}</p>}
                        <div className="grid gap-2">
                            <Label htmlFor={`terminate-reason-${poId}`}>Reason</Label>
                            <textarea
                                id={`terminate-reason-${poId}`}
                                rows={4}
                                maxLength={1000}
                                value={form.data.reason}
                                onChange={(e) => form.setData('reason', e.target.value)}
                                className="border-input w-full rounded-md border bg-transparent px-3 py-2 text-sm"
                            />
                            <InputError message={form.errors.reason} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Send request
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
