import { useForm } from '@inertiajs/react';
import { Check, Send, Undo2 } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useId, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import InputError from '@/components/input-error';
import { SubmitBlocked } from '@/components/purchase-orders/po-submit-button';
import { useAccess } from '@/hooks/use-access';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

export type ReviewFlags = {
    can_verify: boolean;
    can_escalate: boolean;
    can_send_back: boolean;
};

type Props = {
    poId: number;
    poNumber: string;
    dueDate: string | null;
    review: ReviewFlags;
    // The files that go to the Reviewer (active ones), shown before "Submit to Reviewer" again.
    files: { id: number; type: string; original_name: string }[];
    checklistNote: string | null;
    // Step 4.8e part 5: required papers that stop Submit (empty when the gate is off).
    blockedPapers?: string[];
    // Step 4.8i: papers that are not identified or marked With Comments, for the Reviewer to tick when sending back.
    paperChoices?: PaperChoice[];
};

export type PaperChoice = { key: string; label: string; why: string };

type ReasonDialogProps = {
    url: string;
    icon: LucideIcon;
    triggerLabel: string;
    title: string;
    description: string;
    fieldLabel: string;
    placeholder: string;
    requiredMessage: string;
    submitLabel: string;
    // 0 = the box may be left empty. The server checks the same minimum.
    minLength?: number;
    primary?: boolean;
    // Shows the optional "What needs correcting?" tick boxes (sent as "needs").
    askNeeds?: boolean;
    // Tick boxes for the papers to fix (sent as "papers").
    papers?: PaperChoice[];
    // Extra content above the fields.
    children?: ReactNode;
};

const NEEDS = [
    { key: 'details', label: 'PO details' },
    { key: 'documents', label: 'Documents (wrong or missing file)' },
];

/**
 * A button that opens a modal with one text box, then posts it as "reason".
 * Used for "Send back to Procurement" (reason required) and "Submit to Reviewer" again (note optional).
 * The server does the real checks (permission, PO status); the empty-box check here only saves a round trip.
 */
function ReasonDialog({ url, icon: Icon, triggerLabel, title, description, fieldLabel, placeholder, requiredMessage, submitLabel, minLength = 0, primary = false, askNeeds = false, papers = [], children }: ReasonDialogProps) {
    // React state: is the modal open. Changing it re-draws the page, no reload.
    const [open, setOpen] = useState(false);
    const fieldId = useId();

    // useForm keeps the text, the errors and the "sending" flag in one object.
    const form = useForm({ reason: '', needs: [] as string[], papers: [] as { key: string; note: string }[] });
    const { errors } = form;
    const formError = Object.entries(errors).find(([key]) => key === 'form')?.[1];

    function submit(event: FormEvent) {
        event.preventDefault();
        form.clearErrors();

        if (form.data.reason.trim().length < minLength) {
            form.setError('reason', requiredMessage);

            return;
        }

        form.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    }

    return (
        <>
            <Button size="sm" variant={primary ? 'default' : 'outline'} onClick={() => setOpen(true)}>
                <Icon className="size-4" /> {triggerLabel}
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
                <DialogContent className="max-h-[90vh] overflow-y-auto">
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>{title}</DialogTitle>
                            <DialogDescription>{description}</DialogDescription>
                        </DialogHeader>

                        {formError && <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{formError}</p>}

                        {children}

                        {askNeeds && (
                            <fieldset className="grid gap-2">
                                <legend className="mb-2 text-sm font-medium">What needs correcting? (optional)</legend>
                                {NEEDS.map(({ key, label }) => (
                                    <div key={key} className="flex items-center gap-2">
                                        <Checkbox
                                            id={`${fieldId}-${key}`}
                                            checked={form.data.needs.includes(key)}
                                            onCheckedChange={(checked) =>
                                                form.setData('needs', checked === true ? [...form.data.needs, key] : form.data.needs.filter((n) => n !== key))
                                            }
                                        />
                                        <Label htmlFor={`${fieldId}-${key}`} className="font-normal">
                                            {label}
                                        </Label>
                                    </div>
                                ))}
                            </fieldset>
                        )}

                        {papers.length > 0 && (
                            <fieldset className="grid gap-2">
                                <legend className="mb-1 text-sm font-medium">Which papers must Procurement fix? (optional)</legend>
                                <p className="text-xs text-muted-foreground">Listed: saved checklist marks only. Papers not identified yet, or with comments.</p>
                                <div className="grid max-h-60 gap-2 overflow-y-auto rounded-md border p-2">
                                    {papers.map((paper) => {
                                        const ticked = form.data.papers.find((p) => p.key === paper.key);

                                        return (
                                            <div key={paper.key} className="grid gap-1">
                                                <div className="flex items-start gap-2">
                                                    <Checkbox
                                                        id={`${fieldId}-paper-${paper.key}`}
                                                        checked={ticked !== undefined}
                                                        onCheckedChange={(checked) =>
                                                            form.setData('papers', checked === true ? [...form.data.papers, { key: paper.key, note: '' }] : form.data.papers.filter((p) => p.key !== paper.key))
                                                        }
                                                    />
                                                    <Label htmlFor={`${fieldId}-paper-${paper.key}`} className="font-normal">
                                                        {paper.label}
                                                        <span className="block text-xs text-muted-foreground">{paper.why}</span>
                                                    </Label>
                                                </div>
                                                {ticked && (
                                                    <input
                                                        aria-label={`Note for ${paper.label}`}
                                                        placeholder="Note for this paper (optional)"
                                                        maxLength={200}
                                                        value={ticked.note}
                                                        onChange={(e) => form.setData('papers', form.data.papers.map((p) => (p.key === paper.key ? { ...p, note: e.target.value } : p)))}
                                                        className="ml-6 h-8 rounded-md border bg-background px-2 text-sm"
                                                    />
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </fieldset>
                        )}

                        <div className="grid gap-2">
                            <Label htmlFor={fieldId}>{fieldLabel}</Label>
                            <textarea
                                id={fieldId}
                                rows={4}
                                maxLength={500}
                                value={form.data.reason}
                                onChange={(e) => form.setData('reason', e.target.value)}
                                className="border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                placeholder={placeholder}
                            />
                            <InputError message={errors.reason} />
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {submitLabel}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * The review buttons on the PO detail page: Verify (confirm dialog), "Send back to Procurement" (modal with a reason)
 * and "Submit to Reviewer" again (modal with an optional note). The server decides which of them are allowed
 * (`review` flags); a button the person may not use is simply not drawn.
 */
export default function PoReviewActions({ poId, poNumber, dueDate, review, files, checklistNote, blockedPapers = [], paperChoices = [] }: Props) {
    const [verifyOpen, setVerifyOpen] = useState(false);
    const { can } = useAccess();

    // No fields here, so useForm({}) is just a way to post and to get errors back.
    const verifyForm = useForm({});
    const verifyError = (Object.values(verifyForm.errors) as string[])[0];

    function verify() {
        verifyForm.post(`/purchase-orders/${poId}/verify`, {
            preserveScroll: true,
            onFinish: () => setVerifyOpen(false),
        });
    }

    // Verifying locks the details, so a PO without a due date can never get one afterwards.
    const verifyDescription = dueDate
        ? 'The PO moves to Verified. Its details can no longer be edited, and deliveries and extensions can be recorded. This cannot be undone.'
        : 'Warning: this PO has no due date (no emailed date or no delivery term). Once verified, its details can no longer be edited, so a due date cannot be added later and no extension can be recorded. The PO moves to Verified and this cannot be undone.';

    return (
        <>
            {review.can_verify && (
                <Button size="sm" onClick={() => setVerifyOpen(true)}>
                    <Check className="size-4" /> Verify
                </Button>
            )}

            {review.can_escalate && (
                <ReasonDialog
                    url={`/purchase-orders/${poId}/escalate`}
                    icon={Undo2}
                    triggerLabel="Send back to Procurement"
                    title={`Send PO ${poNumber} back to Procurement`}
                    description="Say what is wrong. Procurement corrects it and submits it to you again."
                    fieldLabel="Reason"
                    placeholder="For example: wrong supplier, item quantity does not match the PO"
                    requiredMessage="Enter the reason (at least 5 characters)."
                    submitLabel="Send back"
                    minLength={5}
                    askNeeds
                    papers={paperChoices}
                />
            )}

            {review.can_send_back && blockedPapers.length > 0 && <SubmitBlocked papers={blockedPapers} />}

            {review.can_send_back && blockedPapers.length === 0 && (
                <>
                    {/* Admin backup: holds po.edit but does not upload PO files. */}
                    {!can('po.upload-files') && <span className="text-xs text-muted-foreground">Backup: Procurement normally does this</span>}
                    <ReasonDialog
                        url={`/purchase-orders/${poId}/send-back`}
                        icon={Send}
                        triggerLabel="Submit to Reviewer"
                        title={`Submit PO ${poNumber} to the Reviewer again`}
                        description="Make your corrections first (Edit or the Documents tab). The PO then returns to the PO Reviewer."
                        fieldLabel="Note for the Reviewer (optional)"
                        placeholder="For example: corrected the supplier and the quantity"
                        requiredMessage=""
                        submitLabel="Submit"
                        primary
                    >
                        {checklistNote && <p className="text-sm text-muted-foreground">{checklistNote}</p>}
                        <div className="grid gap-1 rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
                            <p className="font-medium">Files that will be sent ({files.length})</p>
                            <ul className="max-h-32 overflow-y-auto">
                                {files.map((file) => (
                                    <li key={file.id} className="break-words">
                                        {file.type}: {file.original_name}
                                    </li>
                                ))}
                            </ul>
                            <p className="text-muted-foreground">Wrong file still listed? Cancel, then Void it on the Documents tab.</p>
                        </div>
                    </ReasonDialog>
                </>
            )}

            {verifyError && <p className="basis-full text-right text-sm text-destructive">{verifyError}</p>}

            <ConfirmDialog
                open={verifyOpen}
                onOpenChange={setVerifyOpen}
                title={`Verify PO ${poNumber}?`}
                description={verifyDescription}
                confirmLabel="Verify"
                onConfirm={verify}
            />
        </>
    );
}