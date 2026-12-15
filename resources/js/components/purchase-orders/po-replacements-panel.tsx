import { router, useForm } from '@inertiajs/react';
import { ClipboardCheck, Eye, FileText, PackageCheck, PackageX, Printer, Send, Truck, Undo2, X } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import InputError from '@/components/input-error';
import PoDocumentUploadForm from '@/components/purchase-orders/po-document-upload-form';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

// Step 8.2a (Flow B): the Replacements tab of the PO page. The server (ReplacementRequestService::panel) sends the requests and
// what this person may press; this file only draws them. The server checks everything again (ReplacementRule).
// A replacement request never changes the delivered quantity or the payment (R3).
// Step 8.2b adds: complete and print the (provisional) Pull-Out Form, upload its signed copy, record that the supplier retrieved the
// item, and record the replacement received.

export type ReplacementDocument = {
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

export type ReplacementItemRow = {
    id: number;
    iar_number: string | null;
    description: string | null;
    quantity: string;
    remarks: string | null;
    status: { value: string; label: string };
    replaced_on: string | null;
    source_voided: boolean;
};

export type ReplacementRow = {
    id: number;
    stage: { value: string; label: string };
    reason: string;
    supplier_contacted_on: string | null;
    supplier_contact_note: string | null;
    recorded_by: string | null;
    recorded_at: string | null;
    notice_requested_by: string | null;
    notice_requested_at: string | null;
    withdrawn_by: string | null;
    withdrawn_at: string | null;
    withdrawal_reason: string | null;
    has_letter: boolean;
    pull_out_completed_by: string | null;
    pull_out_completed_at: string | null;
    supplier_retrieved_on: string | null;
    received_on: string | null;
    received_remarks: string | null;
    min_retrieved_on: string | null;
    min_received_on: string | null;
    items: ReplacementItemRow[];
    documents: ReplacementDocument[];
    can_request_notice: boolean;
    // The file types this person may add right now (the letter and/or the signed Pull-Out Form).
    uploadable_types: { key: string; label: string }[];
    can_void_document: boolean;
    can_withdraw: boolean;
    can_complete_pull_out: boolean;
    can_record_retrieved: boolean;
    can_record_received: boolean;
    print_url: string | null;
};

export type ReplacementLine = { id: number; iar_number: string; description: string; delivered_on: string; delivered: string; reserved: string; available: string };

export type ReplacementsData = {
    can_raise: boolean;
    raise_reason: string | null;
    lines: ReplacementLine[];
    open: ReplacementRow[];
    past: ReplacementRow[];
    summary: { open: number; needs_notice: number; needs_letter: number; needs_pull_out: number; needs_retrieved: number; needs_received: number };
    pull_out_required: boolean;
    reason_min: number;
    reason_max: number;
    today: string;
    provisional: boolean;
    reinspection_required: boolean;
    document_types: { key: string; label: string }[];
    max_file_mb: string;
    max_files: number;
    max_total_mb: number;
    accept: string;
};

type Props = { poId: number; poNumber: string; data: ReplacementsData };

const TEXTAREA =
    'border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

function FormError({ message }: { message?: string }) {
    return message ? <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{message}</p> : null;
}

// New request: the reason, the supplier contact and the delivered rows (with a quantity each) that must be replaced.
function RaiseForm({ poId, data, onClose }: { poId: number; data: ReplacementsData; onClose: () => void }) {
    const form = useForm({ reason: '', supplier_contacted_on: data.today, supplier_contact_note: '', lines: [] as { delivery_item_id: number; quantity: string; remarks: string }[] });
    // Chosen rows: id -> quantity and remarks typed by the person.
    const [chosen, setChosen] = useState<Record<number, { quantity: string; remarks: string }>>({});
    const picked = data.lines.filter((l) => chosen[l.id] !== undefined);
    const errors = form.errors as Record<string, string | undefined>;

    function toggle(line: ReplacementLine, on: boolean) {
        setChosen((current) => {
            const next = { ...current };

            if (on) {
                next[line.id] = { quantity: line.available, remarks: '' };
            } else {
                delete next[line.id];
            }

            return next;
        });
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((d) => ({ ...d, lines: picked.map((l) => ({ delivery_item_id: l.id, quantity: chosen[l.id].quantity, remarks: chosen[l.id].remarks })) }));
        form.post(`/purchase-orders/${poId}/replacements`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setChosen({});
                onClose();
            },
        });
    }

    return (
        <form onSubmit={submit} className="space-y-4 rounded-md border p-4">
            <h3 className="text-base font-medium">New replacement request</h3>
            <FormError message={errors.form} />
            <div className="grid gap-2">
                <Label htmlFor="rep-reason">What is wrong with the delivered items?</Label>
                <textarea id="rep-reason" rows={3} maxLength={data.reason_max} className={TEXTAREA} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} required />
                <InputError message={errors.reason} />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="rep-contacted">Date MMS contacted the supplier</Label>
                    <Input id="rep-contacted" type="date" max={data.today} value={form.data.supplier_contacted_on} onChange={(e) => form.setData('supplier_contacted_on', e.target.value)} required />
                    <InputError message={errors.supplier_contacted_on} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="rep-note">Contact note (optional)</Label>
                    <textarea id="rep-note" rows={2} maxLength={data.reason_max} className={TEXTAREA} value={form.data.supplier_contact_note} onChange={(e) => form.setData('supplier_contact_note', e.target.value)} />
                    <InputError message={errors.supplier_contact_note} />
                </div>
            </div>

            <div className="space-y-2">
                <p className="text-sm font-medium">Delivered items to replace</p>
                <InputError message={errors.lines} />
                <ul className="space-y-2">
                    {data.lines.map((line) => {
                        const index = picked.findIndex((p) => p.id === line.id);
                        const row = chosen[line.id];

                        return (
                            <li key={line.id} className="space-y-2 rounded-md border px-3 py-2 text-sm">
                                <label className="flex items-start gap-2">
                                    <input type="checkbox" className="mt-1" checked={row !== undefined} onChange={(e) => toggle(line, e.target.checked)} />
                                    <span className="min-w-0 break-words">
                                        <span className="font-medium">{line.description}</span> · IAR {line.iar_number} · delivered {line.delivered_on}
                                        <span className="block text-xs text-muted-foreground">
                                            Delivered {line.delivered}
                                            {line.reserved !== '0' ? `, already for replacement ${line.reserved}` : ''} · up to {line.available} can be replaced
                                        </span>
                                    </span>
                                </label>
                                {row !== undefined && (
                                    <div className="grid gap-2 sm:grid-cols-[10rem_1fr]">
                                        <div className="grid gap-1">
                                            <Label htmlFor={`rep-qty-${line.id}`}>Quantity</Label>
                                            <Input id={`rep-qty-${line.id}`} inputMode="decimal" value={row.quantity} onChange={(e) => setChosen({ ...chosen, [line.id]: { ...row, quantity: e.target.value } })} />
                                            <InputError message={errors[`lines.${index}.quantity`] ?? errors[`lines.${index}.delivery_item_id`]} />
                                        </div>
                                        <div className="grid gap-1">
                                            <Label htmlFor={`rep-rem-${line.id}`}>Remarks (optional)</Label>
                                            <Input id={`rep-rem-${line.id}`} maxLength={300} value={row.remarks} onChange={(e) => setChosen({ ...chosen, [line.id]: { ...row, remarks: e.target.value } })} />
                                        </div>
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            </div>

            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={onClose}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing || picked.length === 0}>
                    Record replacement request
                </Button>
            </div>
        </form>
    );
}

// A reason dialog (withdraw) or a confirmation (advance notice).
function WithdrawButton({ url }: { url: string }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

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
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                <Undo2 className="size-4" /> Withdraw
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
                            <DialogTitle>Withdraw this replacement request?</DialogTitle>
                            <DialogDescription>The items go back to normal and can be put on a new request. Nothing about delivery or payment changes.</DialogDescription>
                        </DialogHeader>
                        <FormError message={(form.errors as Record<string, string | undefined>).form} />
                        <div className="grid gap-2">
                            <Label htmlFor="rep-withdraw">Reason</Label>
                            <textarea id="rep-withdraw" rows={3} maxLength={1000} className={TEXTAREA} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} required />
                            <InputError message={form.errors.reason} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={form.processing}>
                                Withdraw request
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

function NoticeButton({ url, poNumber }: { url: string; poNumber: string }) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    function send() {
        setProcessing(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onError: (errors) => toast.error(errors.form ?? Object.values(errors)[0] ?? 'The advance notice could not be requested.'),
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
                <Send className="size-4" /> Request advance notice
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={`Request the advance notice for PO ${poNumber}?`}
                description="This records that the supplier must be notified from OMCC about the replacement. No email is sent yet. Upload the Advance Notice Letter afterwards."
                confirmLabel="Request advance notice"
                processing={processing}
                onConfirm={send}
            />
        </>
    );
}

// "Complete the Pull-Out Form": a confirmation, then the form can be printed.
function PullOutButton({ url }: { url: string }) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    function send() {
        setProcessing(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onError: (errors) => toast.error(errors.form ?? Object.values(errors)[0] ?? 'The Pull-Out Form could not be completed.'),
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
                <ClipboardCheck className="size-4" /> Complete Pull-Out Form
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Complete the Pull-Out Form?"
                description="This records that the form was prepared. You can then print it, have it signed by the supplier's representative and upload the signed copy."
                confirmLabel="Complete form"
                processing={processing}
                onConfirm={send}
            />
        </>
    );
}

// A date (and, for "received", remarks) in a small dialog: "Supplier retrieved" and "Replacement received".
function DateButton({
    url,
    field,
    label,
    title,
    description,
    min,
    max,
    withRemarks = false,
    icon,
}: {
    url: string;
    field: string;
    label: string;
    title: string;
    description: string;
    min: string | null;
    max: string;
    withRemarks?: boolean;
    icon: 'truck' | 'package';
}) {
    const [open, setOpen] = useState(false);
    const form = useForm({ date: max, remarks: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const Icon = icon === 'truck' ? Truck : PackageCheck;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((d) => ({ [field]: d.date, ...(withRemarks ? { remarks: d.remarks } : {}) }));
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
                <Icon className="size-4" /> {label}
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
                            <DialogTitle>{title}</DialogTitle>
                            <DialogDescription>{description}</DialogDescription>
                        </DialogHeader>
                        <FormError message={errors.form} />
                        <div className="grid gap-2">
                            <Label htmlFor={`rep-${field}`}>Date</Label>
                            <Input id={`rep-${field}`} type="date" min={min ?? undefined} max={max} value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} required />
                            <InputError message={errors[field]} />
                        </div>
                        {withRemarks && (
                            <div className="grid gap-2">
                                <Label htmlFor={`rep-${field}-remarks`}>Remarks (optional)</Label>
                                <textarea id={`rep-${field}-remarks`} rows={3} maxLength={1000} className={TEXTAREA} value={form.data.remarks} onChange={(e) => form.setData('remarks', e.target.value)} />
                                <InputError message={errors.remarks} />
                            </div>
                        )}
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Save
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

function Documents({ base, r, data }: { base: string; r: ReplacementRow; data: ReplacementsData }) {
    const [voiding, setVoiding] = useState<ReplacementDocument | null>(null);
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
                <FileText className="size-4" /> Letter and signed Pull-Out Form
                {r.stage.value !== 'withdrawn' && r.stage.value !== 'received' && r.notice_requested_at && !r.has_letter && <Badge variant="outline">Letter not uploaded</Badge>}
            </h4>

            {r.documents.length === 0 ? (
                <p className="text-sm text-muted-foreground">No letter yet.</p>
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

            {r.uploadable_types.map((type) => (
                <PoDocumentUploadForm
                    key={`${r.id}-${type.key}`}
                    postUrl={`${base}/documents`}
                    types={[type]}
                    lockedType={type.key}
                    accept={data.accept}
                    maxMb={data.max_file_mb}
                    maxFiles={data.max_files}
                    maxTotalMb={data.max_total_mb}
                    isDraft={false}
                    embedded
                    showOrderHint={false}
                />
            ))}
            {r.stage.value === 'open' && <p className="text-xs text-muted-foreground">The letter can be uploaded after the advance notice is requested.</p>}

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
                            <DialogDescription>The file stays in the history but no longer counts. You can then upload another letter.</DialogDescription>
                        </DialogHeader>
                        <FormError message={(voidForm.errors as Record<string, string | undefined>).form} />
                        <div className="grid gap-2">
                            <Label htmlFor="rep-void-reason">Reason</Label>
                            <textarea id="rep-void-reason" rows={3} maxLength={500} className={TEXTAREA} value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} required />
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

function RequestCard({ poId, poNumber, r, data }: { poId: number; poNumber: string; r: ReplacementRow; data: ReplacementsData }) {
    const base = `/purchase-orders/${poId}/replacements/${r.id}`;
    const ended = r.stage.value === 'withdrawn';

    return (
        <article className="space-y-4 rounded-md border p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="flex items-center gap-2 text-base font-medium">
                    <PackageX className="size-4" /> Replacement request #{r.id}
                    <Badge variant={ended ? 'outline' : 'secondary'}>{r.stage.label}</Badge>
                </h3>
                <div className="flex flex-wrap gap-2">
                    {r.can_request_notice && <NoticeButton url={`${base}/request-notice`} poNumber={poNumber} />}
                    {r.can_complete_pull_out && <PullOutButton url={`${base}/pull-out`} />}
                    {r.print_url && (
                        <Button asChild size="sm" variant="outline">
                            <a href={r.print_url} target="_blank" rel="noreferrer">
                                <Printer className="size-4" /> Print Pull-Out Form
                            </a>
                        </Button>
                    )}
                    {r.can_record_retrieved && (
                        <DateButton
                            url={`${base}/retrieved`}
                            field="retrieved_on"
                            label="Supplier retrieved"
                            title="The supplier retrieved the item"
                            description="Enter the date the supplier took the item back."
                            min={r.min_retrieved_on}
                            max={data.today}
                            icon="truck"
                        />
                    )}
                    {r.can_record_received && (
                        <DateButton
                            url={`${base}/received`}
                            field="received_on"
                            label="Replacement received"
                            title="The replacement was received"
                            description="Enter the date the replacement arrived. The items of this request will be marked as replaced. Delivery and payment are not changed."
                            min={r.min_received_on}
                            max={data.today}
                            withRemarks
                            icon="package"
                        />
                    )}
                    {r.can_withdraw && <WithdrawButton url={`${base}/withdraw`} />}
                </div>
            </div>

            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt className="text-xs text-muted-foreground">Reason</dt>
                    <dd className="mt-0.5 break-words">{r.reason}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Supplier contacted</dt>
                    <dd className="mt-0.5 break-words">
                        {r.supplier_contacted_on}
                        {r.supplier_contact_note ? ` · ${r.supplier_contact_note}` : ''}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Recorded</dt>
                    <dd className="mt-0.5">
                        {r.recorded_by ?? '—'} · {r.recorded_at}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Advance notice</dt>
                    <dd className="mt-0.5">{r.notice_requested_at ? `Requested by ${r.notice_requested_by ?? '—'} · ${r.notice_requested_at}` : 'Not requested yet'}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Pull-Out Form</dt>
                    <dd className="mt-0.5">
                        {!data.pull_out_required ? 'Not used (switched off)' : r.pull_out_completed_at ? `Completed by ${r.pull_out_completed_by ?? '—'} · ${r.pull_out_completed_at}` : 'Not completed yet'}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Supplier retrieved the item</dt>
                    <dd className="mt-0.5">{r.supplier_retrieved_on ?? 'Not yet'}</dd>
                </div>
                <div className="sm:col-span-2">
                    <dt className="text-xs text-muted-foreground">Replacement received</dt>
                    <dd className="mt-0.5 break-words">{r.received_on ? `${r.received_on}${r.received_remarks ? ` · ${r.received_remarks}` : ''}` : 'Not yet'}</dd>
                </div>
                {ended && (
                    <div className="sm:col-span-2">
                        <dt className="text-xs text-muted-foreground">Withdrawn</dt>
                        <dd className="mt-0.5 break-words">
                            {r.withdrawn_by ?? '—'} · {r.withdrawn_at} · {r.withdrawal_reason}
                        </dd>
                    </div>
                )}
            </dl>

            <section className="space-y-2">
                <h4 className="text-sm font-medium">Items</h4>
                <ul className="space-y-2 text-sm">
                    {r.items.map((i) => (
                        <li key={i.id} className="rounded-md border px-3 py-2">
                            <p className="break-words">
                                <span className="font-medium">{i.description ?? 'Item'}</span> · IAR {i.iar_number ?? '—'} · quantity {i.quantity}{' '}
                                <Badge variant={i.status.value === 'replaced' ? 'default' : 'outline'}>{ended ? 'Withdrawn' : i.status.label}</Badge>
                            </p>
                            {i.remarks && <p className="text-xs text-muted-foreground">{i.remarks}</p>}
                            {i.source_voided && <p className="text-xs text-amber-700">The delivered row was voided after this request was made. Check it before going on.</p>}
                        </li>
                    ))}
                </ul>
            </section>

            <Documents base={base} r={r} data={data} />
        </article>
    );
}

export default function PoReplacementsPanel({ poId, poNumber, data }: Props) {
    const [raising, setRaising] = useState(false);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm text-muted-foreground">
                    Delivered items that must be replaced by the supplier. A replacement request does not change the delivered quantity or the payment.
                    {data.provisional ? ' (Rules are provisional until MMS confirms them.)' : ''}
                </p>
                {data.can_raise && !raising && <Button onClick={() => setRaising(true)}>New replacement request</Button>}
            </div>

            {!data.can_raise && data.raise_reason && <p className="text-sm text-muted-foreground">{data.raise_reason}</p>}
            {raising && data.can_raise && <RaiseForm poId={poId} data={data} onClose={() => setRaising(false)} />}

            {data.open.length === 0 && data.past.length === 0 && !raising && <p className="text-sm text-muted-foreground">No replacement requests on this PO.</p>}

            {data.open.map((r) => (
                <RequestCard key={r.id} poId={poId} poNumber={poNumber} r={r} data={data} />
            ))}

            {data.past.length > 0 && (
                <section className="space-y-3">
                    <h3 className="text-sm font-medium text-muted-foreground">Finished or withdrawn</h3>
                    {data.past.map((r) => (
                        <RequestCard key={r.id} poId={poId} poNumber={poNumber} r={r} data={data} />
                    ))}
                </section>
            )}
        </div>
    );
}
