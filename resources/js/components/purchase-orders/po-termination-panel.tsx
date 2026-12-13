import { router, useForm } from '@inertiajs/react';
import { Ban, CheckCircle2, Eye, FileText, Gavel, Scale, Send, Undo2, X } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { toast } from 'sonner';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PoDocumentUploadForm from '@/components/purchase-orders/po-document-upload-form';

// Step 8.1b adds: send to Legal, the request's files (Notice of Termination and others) and Finalize (Cancelled or Terminated).
// Step 8.1a (Flow A): the Termination tab of the PO page. The server (TerminationRequestService::panel) sends the requests and
// what this person may press; this file only draws them. The server checks everything again (TerminationRule).

type Option = { value: string; label: string };

export type TerminationDocument = {
    id: number;
    type: string;
    type_key: string;
    original_name: string;
    status: string;
    void_reason: string | null;
    uploaded_by: string | null;
    uploaded_at: string | null;
    url: string | null;
};

export type TerminationRow = {
    id: number;
    stage: { value: string; label: string };
    origin: string;
    proposed_kind: Option | null;
    requester_name: string;
    requester_office: string | null;
    requested_on: string | null;
    reason: string;
    support_note: string | null;
    recorded_by: string | null;
    recorded_at: string | null;
    verified_by: string | null;
    verified_at: string | null;
    verification_note: string | null;
    sent_by: string | null;
    sent_at: string | null;
    authority: string | null;
    decision: Option | null;
    decided_on: string | null;
    decision_reference: string | null;
    decision_note: string | null;
    decided_by: string | null;
    decided_at: string | null;
    withdrawn_by: string | null;
    withdrawn_at: string | null;
    withdrawal_reason: string | null;
    legal_requested_by: string | null;
    legal_requested_at: string | null;
    notice_received_on: string | null;
    outcome: Option | null;
    finalized_by: string | null;
    finalized_at: string | null;
    has_notice: boolean;
    documents: TerminationDocument[];
    can_send_to_legal: boolean;
    can_upload: boolean;
    can_upload_notice: boolean;
    can_void_document: boolean;
    can_finalize: boolean;
    finalize_reason: string | null;
    can_verify: boolean;
    can_send: boolean;
    can_decide: boolean;
    can_withdraw: boolean;
};

export type TerminationData = {
    can_raise: boolean;
    raise_reason: string | null;
    open: TerminationRow | null;
    past: TerminationRow[];
    authorities: Option[];
    kinds: Option[];
    reason_min: number;
    reason_max: number;
    today: string;
    provisional: boolean;
    deliveries_paused: boolean;
    deliveries_paused_reason: string | null;
    require_notice: boolean;
    document_types: { key: string; label: string }[];
    max_file_mb: string;
    max_files: number;
    max_total_mb: number;
    accept: string;
    // Set while the PO is Cancelled or Terminated: whether it is closed, and what is left to do.
    ended: { status: string; closed: boolean; note: string } | null;
};

type Props = { poId: number; poNumber: string; data: TerminationData };

const TEXTAREA =
    'border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]';
const SELECT = 'border-input h-9 w-full rounded-md border bg-transparent px-3 text-sm shadow-xs';

// The four steps of a request, in order. "done" up to the current stage.
const STEPS = ['received', 'verified', 'for_approval', 'approved', 'with_legal', 'finalized'] as const;
const STEP_LABELS: Record<(typeof STEPS)[number], string> = {
    received: 'Received',
    verified: 'Verified by MMS',
    for_approval: 'Sent for approval',
    approved: 'Approved',
    with_legal: 'With Legal',
    finalized: 'Finalized',
};

function stepIndex(stage: string): number {
    const index = STEPS.indexOf(stage as (typeof STEPS)[number]);

    return index === -1 ? STEPS.length - 1 : index;
}

function FormError({ message }: { message?: string }) {
    return message ? <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{message}</p> : null;
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 min-w-0 text-sm break-words">{children}</dd>
        </div>
    );
}

function stageVariant(stage: string): 'default' | 'secondary' | 'destructive' | 'outline' {
    if (stage === 'approved' || stage === 'with_legal') return 'destructive';
    if (stage === 'disapproved' || stage === 'withdrawn') return 'outline';
    if (stage === 'finalized') return 'default';

    return 'secondary';
}

// The details of one request (used for the open one and for the past ones).
function RequestDetails({ r }: { r: TerminationRow }) {
    return (
        <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
            <Field label="Requested by (end-user)">
                {r.requester_name}
                {r.requester_office ? ` · ${r.requester_office}` : ''}
            </Field>
            <Field label="Request received on">{r.requested_on ?? '—'}</Field>
            <Field label="Reason">{r.reason}</Field>
            <Field label="Proposed outcome">{r.proposed_kind?.label ?? 'Not decided yet'}</Field>
            {r.support_note && <Field label="Report or supporting information">{r.support_note}</Field>}
            <Field label="Recorded by">
                {r.recorded_by ?? '—'} · {r.recorded_at}
            </Field>
            {r.verified_at && (
                <Field label="Verified by MMS">
                    {r.verified_by ?? '—'} · {r.verified_at}
                    {r.verification_note && <span className="block text-muted-foreground">{r.verification_note}</span>}
                </Field>
            )}
            {r.sent_at && (
                <Field label="Sent for approval">
                    {r.sent_by ?? '—'} · {r.sent_at}
                </Field>
            )}
            {r.decision && (
                <Field label={`Decision: ${r.decision.label}`}>
                    {r.authority} on {r.decided_on}
                    {r.decision_reference ? ` (ref. ${r.decision_reference})` : ''}
                    {r.decision_note && <span className="block">{r.decision_note}</span>}
                    <span className="block text-xs text-muted-foreground">
                        Recorded by {r.decided_by ?? '—'} · {r.decided_at}
                    </span>
                </Field>
            )}
            {r.legal_requested_at && (
                <Field label="Sent to Legal">
                    {r.legal_requested_by ?? '—'} · {r.legal_requested_at}
                </Field>
            )}
            {r.finalized_at && (
                <Field label={`Finalized: ${r.outcome?.label ?? '—'}`}>
                    Notice of Termination received on {r.notice_received_on ?? '—'}
                    <span className="block text-xs text-muted-foreground">
                        Finalized by {r.finalized_by ?? '—'} · {r.finalized_at}
                    </span>
                </Field>
            )}
            {r.withdrawn_at && (
                <Field label="Withdrawn">
                    {r.withdrawn_by ?? '—'} · {r.withdrawn_at}
                    {r.withdrawal_reason && <span className="block">{r.withdrawal_reason}</span>}
                </Field>
            )}
        </dl>
    );
}

// Small strip: Received -> Verified -> Sent for approval -> Approved -> With Legal -> Finalized.
function StageStrip({ stage }: { stage: string }) {
    const current = stepIndex(stage);

    return (
        <ol className="flex flex-wrap gap-2 text-xs">
            {STEPS.map((key, index) => (
                <li
                    key={key}
                    className={`rounded-full border px-2.5 py-1 ${index < current ? 'border-primary/40 bg-primary/10' : index === current ? 'border-amber-500 bg-amber-500/15 font-medium' : 'text-muted-foreground'}`}
                >
                    {index + 1}. {STEP_LABELS[key]}
                </li>
            ))}
        </ol>
    );
}

// "Recommend termination": the end-user's request, typed in by MMS (cancel.initiate).
function RaiseDialog({ poId, poNumber, data }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({ requester_name: '', requester_office: '', requested_on: data.today, reason: '', support_note: '', proposed_kind: '' });
    const { errors } = form;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`/purchase-orders/${poId}/termination`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    }

    return (
        <>
            <Button size="sm" variant="destructive" onClick={() => setOpen(true)}>
                <Ban className="size-4" /> Recommend termination
            </Button>
            <Dialog open={open} onOpenChange={(next) => {
                    setOpen(next);

                    if (!next) {
                        form.clearErrors();
                    }
                }}>
                <DialogContent className="max-h-[90vh] overflow-y-auto">
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Recommendation to Terminate: PO {poNumber}</DialogTitle>
                            <DialogDescription>
                                Record the end-user's request for a Notice of Termination. Nothing changes on the PO yet: you verify the request and send it for approval next.
                            </DialogDescription>
                        </DialogHeader>
                        <FormError message={(errors as Record<string, string>).form} />
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="requester_name">End-user (name)</Label>
                                <Input id="requester_name" maxLength={150} value={form.data.requester_name} onChange={(e) => form.setData('requester_name', e.target.value)} />
                                <InputError message={errors.requester_name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="requester_office">Office (optional)</Label>
                                <Input id="requester_office" maxLength={150} value={form.data.requester_office} onChange={(e) => form.setData('requester_office', e.target.value)} />
                                <InputError message={errors.requester_office} />
                            </div>
                        </div>
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="requested_on">Request received on</Label>
                                <Input id="requested_on" type="date" max={data.today} value={form.data.requested_on} onChange={(e) => form.setData('requested_on', e.target.value)} />
                                <InputError message={errors.requested_on} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="proposed_kind">Proposed outcome (optional)</Label>
                                <select id="proposed_kind" className={SELECT} value={form.data.proposed_kind} onChange={(e) => form.setData('proposed_kind', e.target.value)}>
                                    <option value="">Not decided yet</option>
                                    {data.kinds.map((k) => (
                                        <option key={k.value} value={k.value}>
                                            {k.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.proposed_kind} />
                            </div>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="reason">Reason</Label>
                            <textarea id="reason" rows={3} maxLength={data.reason_max} className={TEXTAREA} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} placeholder="For example: supplier failed to deliver after the grace period" />
                            <InputError message={errors.reason} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="support_note">Report or supporting information (optional)</Label>
                            <textarea id="support_note" rows={2} maxLength={data.reason_max} className={TEXTAREA} value={form.data.support_note} onChange={(e) => form.setData('support_note', e.target.value)} />
                            <InputError message={errors.support_note} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Record request
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

// One text field + submit: used for Verify (optional note) and Withdraw (reason required).
function NoteDialog({
    url,
    field,
    title,
    description,
    label,
    button,
    required,
    destructive,
    icon,
    maxLength,
}: {
    url: string;
    field: 'verification_note' | 'reason';
    title: string;
    description: string;
    label: string;
    button: string;
    required: boolean;
    destructive?: boolean;
    icon: ReactNode;
    maxLength: number;
}) {
    const [open, setOpen] = useState(false);
    const form = useForm<Record<string, string>>({ [field]: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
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
            <Button size="sm" variant={destructive ? 'outline' : 'default'} onClick={() => setOpen(true)}>
                {icon} {button}
            </Button>
            <Dialog open={open} onOpenChange={(next) => {
                    setOpen(next);

                    if (!next) {
                        form.clearErrors();
                    }
                }}>
                <DialogContent>
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>{title}</DialogTitle>
                            <DialogDescription>{description}</DialogDescription>
                        </DialogHeader>
                        <FormError message={form.errors.form} />
                        <div className="grid gap-2">
                            <Label htmlFor={`note-${field}`}>{label}</Label>
                            <textarea id={`note-${field}`} rows={3} maxLength={maxLength} className={TEXTAREA} value={form.data[field]} onChange={(e) => form.setData(field, e.target.value)} required={required} />
                            <InputError message={form.errors[field]} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant={destructive ? 'destructive' : 'default'} disabled={form.processing}>
                                {button}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

// "Send for approval": a confirmation only. The request's reason becomes the reason of the PO status change.
function SendButton({ url, poNumber }: { url: string; poNumber: string }) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    function send() {
        setProcessing(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onError: (errors) => toast.error(errors.form ?? Object.values(errors)[0] ?? 'The request could not be sent.'),
                onFinish: () => {
                    setProcessing(false);
                    setOpen(false);
                },
            },
        );
    }

    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                <Send className="size-4" /> Send for approval
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={`Send PO ${poNumber} for termination approval?`}
                description="The PO becomes For termination approval and stops accepting deliveries until the decision is recorded. A disapproval or a withdrawal returns it to Verified."
                confirmLabel="Send for approval"
                destructive
                processing={processing}
                onConfirm={send}
            />
        </>
    );
}

// The approving authority's decision, recorded by MMS (cancel.finalize).
function DecisionDialog({ url, data, requestedOn }: { url: string; data: TerminationData; requestedOn: string | null }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ decision: 'approved', authority: '', authority_other: '', decided_on: data.today, decision_reference: '', decision_note: '' });
    const { errors } = form;
    const approved = form.data.decision === 'approved';

    function submit(event: FormEvent) {
        event.preventDefault();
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
            <Button size="sm" onClick={() => setOpen(true)}>
                <Gavel className="size-4" /> Record decision
            </Button>
            <Dialog open={open} onOpenChange={(next) => {
                    setOpen(next);

                    if (!next) {
                        form.clearErrors();
                    }
                }}>
                <DialogContent className="max-h-[90vh] overflow-y-auto">
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Record the approving authority's decision</DialogTitle>
                            <DialogDescription>
                                Approved: the PO becomes For termination (Legal and the Notice come next). Disapproved: the PO goes back to Verified and this request ends.
                            </DialogDescription>
                        </DialogHeader>
                        <FormError message={(errors as Record<string, string>).form} />
                        <div className="flex flex-wrap gap-4 text-sm">
                            {(['approved', 'disapproved'] as const).map((value) => (
                                <label key={value} className="flex items-center gap-2">
                                    <input type="radio" name="decision" value={value} checked={form.data.decision === value} onChange={() => form.setData('decision', value)} />
                                    {value === 'approved' ? 'Approved' : 'Disapproved'}
                                </label>
                            ))}
                        </div>
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="authority">Approving authority</Label>
                                <select id="authority" className={SELECT} value={form.data.authority} onChange={(e) => form.setData('authority', e.target.value)}>
                                    <option value="">Choose…</option>
                                    {data.authorities.map((a) => (
                                        <option key={a.value} value={a.value}>
                                            {a.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.authority} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="decided_on">Decided on</Label>
                                <Input id="decided_on" type="date" min={requestedOn ?? undefined} max={data.today} value={form.data.decided_on} onChange={(e) => form.setData('decided_on', e.target.value)} />
                                <InputError message={errors.decided_on} />
                            </div>
                        </div>
                        {form.data.authority === 'other' && (
                            <div className="grid gap-2">
                                <Label htmlFor="authority_other">Name or office of the authority</Label>
                                <Input id="authority_other" maxLength={150} value={form.data.authority_other} onChange={(e) => form.setData('authority_other', e.target.value)} />
                                <InputError message={errors.authority_other} />
                            </div>
                        )}
                        <div className="grid gap-2">
                            <Label htmlFor="decision_reference">Reference (memo or document no., optional)</Label>
                            <Input id="decision_reference" maxLength={150} value={form.data.decision_reference} onChange={(e) => form.setData('decision_reference', e.target.value)} />
                            <InputError message={errors.decision_reference} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="decision_note">{approved ? 'Note (optional)' : 'Reason for the disapproval'}</Label>
                            <textarea id="decision_note" rows={3} maxLength={data.reason_max} className={TEXTAREA} value={form.data.decision_note} onChange={(e) => form.setData('decision_note', e.target.value)} />
                            <InputError message={errors.decision_note} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant={approved ? 'destructive' : 'default'} disabled={form.processing}>
                                {approved ? 'Record approval' : 'Record disapproval'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

// "Send to Legal": a confirmation only. No email is sent from here: the system records the time and the event.
function SendToLegalButton({ url, poNumber }: { url: string; poNumber: string }) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    function send() {
        setProcessing(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onError: (errors) => toast.error(errors.form ?? Object.values(errors)[0] ?? 'The request could not be sent to Legal.'),
                onFinish: () => {
                    setProcessing(false);
                    setOpen(false);
                },
            },
        );
    }

    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                <Scale className="size-4" /> Send to Legal
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={`Send PO ${poNumber} to the Legal Office?`}
                description="This asks Legal to prepare the Notice of Termination. When it arrives, upload it here and finalize the termination."
                confirmLabel="Send to Legal"
                processing={processing}
                onConfirm={send}
            />
        </>
    );
}

// The files of one request. Upload (cancel.* holders; the Notice only after Legal was asked), View, and Void with a reason.
function DocumentsSection({ base, r, data }: { base: string; r: TerminationRow; data: TerminationData }) {
    const types = data.document_types.filter((t) => r.can_upload_notice || t.key !== 'notice_of_termination');
    const [voiding, setVoiding] = useState<TerminationDocument | null>(null);
    // The file shown in a frame under its row (null = none). Only one is open at a time, like the PO Documents tab.
    const [previewId, setPreviewId] = useState<number | null>(null);
    const voidForm = useForm({ reason: '' });

    function submitVoid(event: FormEvent) {
        event.preventDefault();

        if (!voiding) {
            return;
        }

        voidForm.post(`${base}/documents/${voiding.id}/void`, {
            preserveScroll: true,
            onSuccess: () => {
                voidForm.reset();
                setVoiding(null);
            },
        });
    }

    return (
        <section className="space-y-3">
            <h4 className="flex items-center gap-2 text-sm font-medium">
                <FileText className="size-4" /> Documents
                {data.require_notice && !r.has_notice && <Badge variant="outline">Notice of Termination not uploaded</Badge>}
            </h4>

            {r.documents.length === 0 ? (
                <p className="text-sm text-muted-foreground">No documents yet.</p>
            ) : (
                <ul className="space-y-2 text-sm">
                    {r.documents.map((d) => {
                        const isOpen = d.url !== null && previewId === d.id;

                        return (
                            <li key={d.id} className={`space-y-3 rounded-md border px-3 py-2 ${isOpen ? 'border-primary/60' : ''}`}>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className={`break-words ${d.status === 'active' ? '' : 'text-muted-foreground line-through'}`}>
                                            <span className="font-medium">{d.type}</span> · {d.original_name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {d.uploaded_by ?? '—'} · {d.uploaded_at}
                                            {d.void_reason ? ` · Voided: ${d.void_reason}` : ''}
                                        </p>
                                    </div>
                                    <div className="flex gap-2">
                                        {d.url && (
                                            <Button size="sm" variant={isOpen ? 'default' : 'outline'} onClick={() => setPreviewId(isOpen ? null : d.id)}>
                                                <Eye className="size-4" /> {isOpen ? 'Hide' : 'View'}
                                            </Button>
                                        )}
                                        {r.can_void_document && d.status === 'active' && (
                                            <Button size="sm" variant="outline" onClick={() => setVoiding(d)}>
                                                Void
                                            </Button>
                                        )}
                                    </div>
                                </div>
                                {isOpen && d.url && (
                                    <div className="space-y-2">
                                        <div className="flex flex-wrap justify-end gap-2">
                                            <Button asChild size="sm" variant="outline">
                                                <a href={d.url} target="_blank" rel="noreferrer">
                                                    Open in new tab
                                                </a>
                                            </Button>
                                            <Button size="sm" variant="ghost" onClick={() => setPreviewId(null)}>
                                                <X className="size-4" /> Close
                                            </Button>
                                        </div>
                                        <iframe key={d.id} src={d.url} title={`File ${d.original_name}`} className="h-[70vh] w-full rounded-md border bg-muted" />
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}

            {r.can_upload && (
                <div className="space-y-2">
                    <PoDocumentUploadForm
                        key={r.id}
                        postUrl={`${base}/documents`}
                        types={types}
                        accept={data.accept}
                        maxMb={data.max_file_mb}
                        maxFiles={data.max_files}
                        maxTotalMb={data.max_total_mb}
                        isDraft={false}
                        embedded
                        showOrderHint={false}
                    />
                    {!r.can_upload_notice && <p className="text-xs text-muted-foreground">The Notice of Termination can be uploaded after the request is sent to Legal.</p>}
                </div>
            )}

            <Dialog
                open={voiding !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setVoiding(null);
                        voidForm.clearErrors();
                    }
                }}
            >
                <DialogContent>
                    <form onSubmit={submitVoid} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Void {voiding?.original_name}?</DialogTitle>
                            <DialogDescription>The file stays in the history but no longer counts (a voided Notice of Termination does not allow finalizing).</DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-2">
                            <Label htmlFor="void-reason">Reason</Label>
                            <textarea id="void-reason" rows={3} maxLength={500} className={TEXTAREA} value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} required />
                            <InputError message={voidForm.errors.reason} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setVoiding(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={voidForm.processing}>
                                Void file
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}

// Finalize: the PO becomes Cancelled or Terminated. The date the Notice was received is typed here (not in the future, not before the decision).
function FinalizeDialog({ url, poNumber, data, r }: { url: string; poNumber: string; data: TerminationData; r: TerminationRow }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ outcome: r.proposed_kind?.value ?? '', notice_received_on: data.today, reason: '' });
    const { errors } = form;

    function submit(event: FormEvent) {
        event.preventDefault();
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
            <Button size="sm" variant="destructive" onClick={() => setOpen(true)}>
                <Ban className="size-4" /> Finalize
            </Button>
            <Dialog open={open} onOpenChange={(next) => {
                    setOpen(next);

                    if (!next) {
                        form.clearErrors();
                    }
                }}>
                <DialogContent className="max-h-[90vh] overflow-y-auto">
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Finalize the termination of PO {poNumber}</DialogTitle>
                            <DialogDescription>
                                The PO becomes Cancelled or Terminated and stays that way. It closes at once if nothing was delivered; otherwise it stays open until the deliveries already received are paid.
                            </DialogDescription>
                        </DialogHeader>
                        <FormError message={(errors as Record<string, string>).form} />
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="outcome">Outcome</Label>
                                <select id="outcome" className={SELECT} value={form.data.outcome} onChange={(e) => form.setData('outcome', e.target.value)}>
                                    <option value="">Choose…</option>
                                    {data.kinds.map((k) => (
                                        <option key={k.value} value={k.value}>
                                            {k.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.outcome} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="notice_received_on">Notice of Termination received on</Label>
                                <Input id="notice_received_on" type="date" min={r.decided_on ?? undefined} max={data.today} value={form.data.notice_received_on} onChange={(e) => form.setData('notice_received_on', e.target.value)} />
                                <InputError message={errors.notice_received_on} />
                            </div>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="finalize-reason">Reason</Label>
                            <textarea id="finalize-reason" rows={3} maxLength={data.reason_max} className={TEXTAREA} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                            <InputError message={errors.reason} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={form.processing}>
                                Finalize
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

export default function PoTerminationPanel({ poId, poNumber, data }: Props) {
    const open = data.open;
    const base = open ? `/purchase-orders/${poId}/termination/${open.id}` : '';

    return (
        <div className="space-y-6">
            {data.deliveries_paused && (
                <p className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
                    {data.deliveries_paused_reason ??
                        'While this PO is in the termination process it does not accept new deliveries or delivered quantities. A disapproval or a withdrawal returns it to Verified.'}
                </p>
            )}

            {data.ended && (
                <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm">
                    This PO is {data.ended.status}. It accepts no new deliveries. {data.ended.note}
                </p>
            )}

            {open ? (
                <section className="space-y-4 rounded-md border p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-base font-medium">
                            Termination request #{open.id} <Badge variant={stageVariant(open.stage.value)}>{open.stage.label}</Badge>
                        </h3>
                        <div className="flex flex-wrap gap-2">
                            {open.can_verify && (
                                <NoteDialog
                                    url={`${base}/verify`}
                                    field="verification_note"
                                    title="Verify the termination request"
                                    description="Confirm that MMS checked the report or supporting information. Add a note if useful."
                                    label="Verification note (optional)"
                                    button="Verify"
                                    required={false}
                                    icon={<CheckCircle2 className="size-4" />}
                                    maxLength={data.reason_max}
                                />
                            )}
                            {open.can_send && <SendButton url={`${base}/send-for-approval`} poNumber={poNumber} />}
                            {open.can_send_to_legal && <SendToLegalButton url={`${base}/send-to-legal`} poNumber={poNumber} />}
                            {open.can_finalize && <FinalizeDialog url={`${base}/finalize`} poNumber={poNumber} data={data} r={open} />}
                            {open.can_decide && <DecisionDialog url={`${base}/decision`} data={data} requestedOn={open.requested_on} />}
                            {open.can_withdraw && (
                                <NoteDialog
                                    url={`${base}/withdraw`}
                                    field="reason"
                                    title="Withdraw the termination request"
                                    description="The request ends. If it was already sent for approval, the PO goes back to Verified. The history keeps it."
                                    label="Reason"
                                    button="Withdraw"
                                    required
                                    destructive
                                    icon={<Undo2 className="size-4" />}
                                    maxLength={data.reason_max}
                                />
                            )}
                        </div>
                    </div>
                    <StageStrip stage={open.stage.value} />
                    {open.stage.value === 'approved' && (
                        <p className="text-sm text-muted-foreground">Approved. Send the request to the Legal Office next, so it can prepare the Notice of Termination.</p>
                    )}
                    {open.stage.value === 'with_legal' && (
                        <p className="text-sm text-muted-foreground">
                            With the Legal Office. Upload the Notice of Termination when it arrives, then finalize.
                            {open.finalize_reason && <span className="mt-1 block font-medium text-foreground">{open.finalize_reason}</span>}
                        </p>
                    )}
                    <RequestDetails r={open} />
                    {(open.documents.length > 0 || open.can_upload) && <DocumentsSection base={base} r={open} data={data} />}
                </section>
            ) : (
                <section className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-4">
                    <p className="text-sm text-muted-foreground">No open termination request on this PO.</p>
                    {data.can_raise && <RaiseDialog poId={poId} poNumber={poNumber} data={data} />}
                </section>
            )}

            {data.raise_reason && <p className="text-sm text-muted-foreground">{data.raise_reason}</p>}

            {data.past.length > 0 && (
                <section className="space-y-3">
                    <h3 className="text-base font-medium">Earlier requests</h3>
                    {data.past.map((r) => (
                        <div key={r.id} className="space-y-3 rounded-md border p-4">
                            <p className="text-sm font-medium">
                                Request #{r.id} <Badge variant={stageVariant(r.stage.value)}>{r.stage.label}</Badge>
                            </p>
                            <RequestDetails r={r} />
                            {r.documents.length > 0 && <DocumentsSection base={`/purchase-orders/${poId}/termination/${r.id}`} r={r} data={data} />}
                        </div>
                    ))}
                </section>
            )}

            {data.provisional && <p className="text-xs text-muted-foreground">Provisional rules: the order of the steps and who records the decision are still to be confirmed with MMS.</p>}
        </div>
    );
}
