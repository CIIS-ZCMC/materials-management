import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, CheckCircle2, XCircle } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { PaymentStateBadge, PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import type { PaymentState } from '@/components/payment-reviews/payment-shared';
import { formatPhp } from '@/components/purchase-orders/po-format';
import ResponsiveList from '@/components/responsive-list';
import type { ListColumn } from '@/components/responsive-list';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

// Step 7.1: one payment review. Everything shown here (the checks, the reasons, the state, the buttons) is worked out by the server
// (PaymentReadinessRule and PaymentReviewPolicy). Hiding a button is for convenience only.
type DeliveryRow = {
    id: number;
    iar_number: string;
    invoice_no: string;
    status: { value: string; label: string };
    amount: string;
    date_received: string;
    fund_cluster: string;
};

type Check = { key: string; label: string; severity: 'block' | 'waivable' | 'warn'; passed: boolean; reason: string | null };

type ChecklistItem = { key: string; label: string; required: boolean; state: 'ok' | 'missing' | 'na' | null; note: string | null };

type Review = {
    id: number;
    status: { value: string; label: string };
    state: PaymentState;
    provisional: boolean;
    rule_provisional: boolean;
    purchase_order: { id: number; po_number: string; supplier: string | null; status: string };
    created_by: string | null;
    created_at: string;
    deliveries: DeliveryRow[];
    checks: Check[];
    checklist: {
        sample: boolean;
        form: { label: string; form_no: string | null; revision: string | null; effectivity: string | null; mode: string | null; fallback: boolean };
        items: ChecklistItem[];
    };
    override: { reason: string | null; by: string | null; at: string; waived: string[]; covers_now: boolean } | null;
    void: { reason: string | null; by: string | null; at: string | null } | null;
    can: { edit_checklist: boolean; override: boolean; void: boolean };
    reasons: { edit_checklist: string | null; override: string | null; void: string | null };
};

const SEVERITY_TEXT: Record<Check['severity'], string> = {
    block: 'Cannot be overridden',
    waivable: 'The MMS Head may override',
    warn: 'Information only',
};

const selectClass =
    'border-input h-9 rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass = 'w-full rounded-md border bg-background px-3 py-2 text-sm';

const MIN_REASON = 5;

const deliveryColumns: ListColumn<DeliveryRow>[] = [
    { key: 'iar_number', header: 'IAR no.', card: 'title', className: 'tabular-nums', cell: (d) => d.iar_number },
    { key: 'status', header: 'Status', card: 'badge', cell: (d) => <Badge variant={d.status.value === 'complete' ? 'secondary' : 'outline'}>{d.status.label}</Badge> },
    { key: 'invoice_no', header: 'Invoice no.', card: 'summary', cell: (d) => d.invoice_no },
    { key: 'date_received', header: 'Date received', className: 'tabular-nums', cell: (d) => d.date_received },
    { key: 'amount', header: 'Amount', className: 'tabular-nums', cell: (d) => formatPhp(d.amount) },
    { key: 'fund_cluster', header: 'Fund cluster', cell: (d) => d.fund_cluster },
];

function CheckIcon({ check }: { check: Check }) {
    if (check.passed) {
        return <CheckCircle2 className="mt-0.5 size-5 shrink-0 text-green-600" aria-label="Passes" />;
    }

    return check.severity === 'warn' ? (
        <AlertTriangle className="mt-0.5 size-5 shrink-0 text-amber-600" aria-label="Warning" />
    ) : (
        <XCircle className="mt-0.5 size-5 shrink-0 text-destructive" aria-label="Fails" />
    );
}

// Step 7.2: the DV made from this review (if any) and whether the user may generate one now (DisbursementVoucherPolicy + DvRule).
type VoucherInfo = { id: number; number: string; status: { value: string; label: string } } | null;
type DvInfo = { can_generate: boolean; reason: string | null };

export default function PaymentReviewShow({ review, voucher, dv }: { review: Review; voucher: VoucherInfo; dv: DvInfo }) {
    const base = `/payment-reviews/${review.id}`;
    const [marks, setMarks] = useState<Record<string, { state: string; note: string }>>(
        Object.fromEntries(review.checklist.items.map((item) => [item.key, { state: item.state ?? '', note: item.note ?? '' }])),
    );
    const [overrideReason, setOverrideReason] = useState('');
    const [voiding, setVoiding] = useState(false);
    const [voidReason, setVoidReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const visit = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setError(null);
        },
        onError: (errors: Record<string, string>) => setError(errors.form ?? errors.reason ?? Object.values(errors)[0] ?? 'The action could not be completed.'),
        onFinish: () => setBusy(false),
    };

    function saveChecklist() {
        // Only the items the reviewer has marked are sent; an item left blank stays "not marked yet".
        const items = review.checklist.items
            .filter((item) => marks[item.key]?.state)
            .map((item) => ({ key: item.key, state: marks[item.key].state, note: marks[item.key].note.trim() || null }));

        if (items.length === 0) {
            setError('Mark at least one item first.');

            return;
        }

        router.put(`${base}/checklist`, { items }, visit);
    }

    // Quick fill (browser only, nothing is saved until "Save checklist"): fill what is still blank, then change the few exceptions.
    function fillBlank(filter: (item: ChecklistItem) => boolean, state: 'ok' | 'na') {
        setMarks((current) =>
            Object.fromEntries(
                review.checklist.items.map((item) => {
                    const mark = current[item.key] ?? { state: '', note: '' };

                    return [item.key, !mark.state && filter(item) ? { ...mark, state } : mark];
                }),
            ),
        );
        setError(null);
    }

    function undoChanges() {
        setMarks(Object.fromEntries(review.checklist.items.map((item) => [item.key, { state: item.state ?? '', note: item.note ?? '' }])));
        setError(null);
    }

    const markedCount = review.checklist.items.filter((item) => marks[item.key]?.state).length;
    const requiredBlank = review.checklist.items.filter((item) => item.required && !marks[item.key]?.state).length;
    const changed = review.checklist.items.some((item) => (marks[item.key]?.state ?? '') !== (item.state ?? '') || (marks[item.key]?.note ?? '') !== (item.note ?? ''));

    const open = review.status.value === 'open';

    return (
        <>
            <Head title={`Payment review #${review.id}`} />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href="/dv-finance?tab=open">
                        <ArrowLeft className="size-4" /> Payment reviews
                    </Link>
                </Button>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title={`Payment review #${review.id}`}
                        description={`PO ${review.purchase_order.po_number}${review.purchase_order.supplier ? ` · ${review.purchase_order.supplier}` : ''}`}
                    />
                    <div className="flex flex-wrap items-center gap-2">
                        {open ? <PaymentStateBadge state={review.state} /> : <Badge variant="outline">{review.status.label}</Badge>}
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/purchase-orders/${review.purchase_order.id}`}>Open the PO</Link>
                        </Button>
                    </div>
                </div>

                {review.provisional && <Notice tone="warning">{PROVISIONAL_NOTE}</Notice>}

                {/* Step 7.2: the Disbursement Voucher */}
                {open && (voucher || dv.can_generate || dv.reason) && (
                    <SectionCard title="Disbursement voucher" description="The DV is generated from this review once every check passes (or the MMS Head has overridden the waivable ones).">
                        {voucher ? (
                            <div className="flex flex-wrap items-center gap-3 text-sm">
                                <span>
                                    DV <span className="font-mono font-medium">{voucher.number}</span> <Badge variant="outline">{voucher.status.label}</Badge>
                                </span>
                                <Button asChild size="sm" variant="outline">
                                    <Link href={`/dv-finance/vouchers/${voucher.id}`}>Open the DV</Link>
                                </Button>
                                <span className="text-muted-foreground">This review is locked while the DV exists. Void the DV to change the review.</span>
                            </div>
                        ) : dv.can_generate ? (
                            <Button asChild size="sm">
                                <Link href={`${base}/dv/create`}>Generate DV</Link>
                            </Button>
                        ) : (
                            dv.reason && <p className="text-sm text-muted-foreground">{dv.reason}</p>
                        )}
                    </SectionCard>
                )}
                {review.void && (
                    <Notice tone="danger">
                        This review was voided: {review.void.reason ?? 'no reason was recorded'} · {review.void.by ?? '—'} · {review.void.at ?? '—'}
                    </Notice>
                )}
                {error && <Notice tone="danger">{error}</Notice>}

                <p className="text-xs text-muted-foreground">
                    Started by {review.created_by ?? '—'} on {review.created_at}. Nothing here changes the PO or its deliveries, and no DV exists yet.
                </p>

                {/* 1. The checks */}
                <SectionCard title="Readiness checks" description="Worked out again every time this page opens.">
                    <ul className="space-y-2">
                        {review.checks.map((check) => (
                            <li key={check.key} className="flex gap-3 rounded-lg border bg-background p-3">
                                <CheckIcon check={check} />
                                <div className="min-w-0 flex-1 space-y-0.5">
                                    <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                        {check.label}
                                        <Badge variant="outline">{SEVERITY_TEXT[check.severity]}</Badge>
                                    </p>
                                    {!check.passed && check.reason && <p className="text-sm break-words text-muted-foreground">{check.reason}</p>}
                                </div>
                            </li>
                        ))}
                    </ul>
                </SectionCard>

                {/* 2. Deliveries */}
                <SectionCard title="Deliveries" description="Open the PO to see a delivery's documents and quantities.">
                    <ResponsiveList columns={deliveryColumns} rows={review.deliveries} rowKey={(d) => d.id} emptyMessage="No deliveries." />
                </SectionCard>

                {/* 3. Supplier document checklist */}
                <SectionCard
                    title="Supplier document checklist"
                    description="Mark each item OK, Missing or N/A. A required item that is Missing or not marked fails the check above. Items marked if applicable never fail it."
                    actions={
                        review.can.edit_checklist && (
                            <Button type="button" size="sm" disabled={busy} onClick={saveChecklist}>
                                {busy ? 'Saving...' : 'Save checklist'}
                            </Button>
                        )
                    }
                >
                    <p className="text-sm font-medium">
                        {review.checklist.form.label}
                        {review.checklist.form.form_no && (
                            <span className="ml-2 font-normal text-muted-foreground">
                                {review.checklist.form.form_no}
                                {review.checklist.form.revision ? `, Rev. ${review.checklist.form.revision}` : ''}
                                {review.checklist.form.effectivity ? `, effective ${review.checklist.form.effectivity}` : ''}
                            </span>
                        )}
                    </p>
                    {review.checklist.form.fallback && (
                        <Notice tone="warning">
                            {review.checklist.form.mode
                                ? `The PO's mode of procurement ("${review.checklist.form.mode}") has no checklist of its own yet, so this list is used.`
                                : 'The PO has no mode of procurement, so this list is used. Set the mode on the PO and start a new review to get the right list.'}
                        </Notice>
                    )}
                    {review.checklist.sample && <Notice tone="info">The lists were read from the office forms and are pending MMS confirmation.</Notice>}
                    {review.reasons.edit_checklist && <p className="text-sm text-muted-foreground">{review.reasons.edit_checklist}</p>}

                    {review.can.edit_checklist && (
                        <div className="flex flex-wrap items-center gap-2 rounded-lg border border-dashed bg-muted/30 p-3">
                            <span className="text-sm text-muted-foreground">Quick fill (only items not marked yet):</span>
                            <Button type="button" size="sm" variant="outline" onClick={() => fillBlank(() => true, 'ok')}>
                                Mark all OK
                            </Button>
                            <Button type="button" size="sm" variant="outline" onClick={() => fillBlank((item) => item.required, 'ok')}>
                                Mark required OK
                            </Button>
                            <Button type="button" size="sm" variant="outline" onClick={() => fillBlank((item) => !item.required, 'na')}>
                                Mark "if applicable" N/A
                            </Button>
                            <Button type="button" size="sm" variant="ghost" disabled={!changed} onClick={undoChanges}>
                                Undo unsaved changes
                            </Button>
                        </div>
                    )}
                    <p className="text-sm text-muted-foreground">
                        {markedCount} of {review.checklist.items.length} marked
                        {requiredBlank > 0 ? `, ${requiredBlank} required not marked yet` : ', every required item is marked'}
                        {changed ? '. You have unsaved changes: press Save checklist.' : '.'}
                    </p>

                    <ul className="space-y-2">
                        {review.checklist.items.map((item) => (
                            <li key={item.key} className="grid gap-2 rounded-lg border bg-background p-3 sm:grid-cols-[1fr_9rem_1fr] sm:items-center">
                                <Label htmlFor={`state-${item.key}`} className="break-words">
                                    {item.label}
                                    <span className="ml-1 text-xs font-normal text-muted-foreground">{item.required ? '(required)' : '(if applicable)'}</span>
                                </Label>
                                <select
                                    id={`state-${item.key}`}
                                    className={selectClass}
                                    disabled={!review.can.edit_checklist}
                                    value={marks[item.key]?.state ?? ''}
                                    onChange={(e) => setMarks({ ...marks, [item.key]: { ...marks[item.key], state: e.target.value } })}
                                >
                                    <option value="">Not marked</option>
                                    <option value="ok">OK</option>
                                    <option value="missing">Missing</option>
                                    <option value="na">N/A</option>
                                </select>
                                <Input
                                    aria-label={`Note for ${item.label}`}
                                    placeholder="Note (optional)"
                                    maxLength={500}
                                    disabled={!review.can.edit_checklist}
                                    value={marks[item.key]?.note ?? ''}
                                    onChange={(e) => setMarks({ ...marks, [item.key]: { ...marks[item.key], note: e.target.value } })}
                                />
                            </li>
                        ))}
                    </ul>
                </SectionCard>

                {/* 4. Override (MMS Head) */}
                {(review.override || review.can.override || review.reasons.override) && (
                    <SectionCard title="MMS Head override" description="Waives only the checks that fail today and are marked as waivable. It never waives a check that cannot be overridden.">
                        {review.override && (
                            <div className="space-y-1 rounded-lg border bg-background p-3 text-sm">
                                <p className="font-medium">
                                    Recorded by {review.override.by ?? '—'} on {review.override.at}
                                </p>
                                <p className="break-words">Reason: {review.override.reason}</p>
                                <p className="text-muted-foreground">Waived: {review.override.waived.join(', ') || '—'}</p>
                                {open && !review.override.covers_now && (
                                    <p className="text-amber-700 dark:text-amber-400">A check that fails now was not part of this override. Record a new one.</p>
                                )}
                            </div>
                        )}

                        {review.reasons.override && <p className="text-sm text-muted-foreground">{review.reasons.override}</p>}

                        {review.can.override && (
                            <div className="space-y-2">
                                <Label htmlFor="override-reason">Reason (required)</Label>
                                <textarea
                                    id="override-reason"
                                    className={textareaClass}
                                    rows={3}
                                    maxLength={500}
                                    value={overrideReason}
                                    onChange={(e) => setOverrideReason(e.target.value)}
                                    placeholder="Why may payment go ahead although these checks fail?"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={busy || overrideReason.trim().length < MIN_REASON}
                                    onClick={() => router.post(`${base}/override`, { reason: overrideReason.trim() }, { ...visit, onSuccess: () => setOverrideReason('') })}
                                >
                                    {busy ? 'Working...' : 'Record override'}
                                </Button>
                            </div>
                        )}
                    </SectionCard>
                )}

                {/* 5. Void */}
                {review.can.void && (
                    <SectionCard title="Void this review" description="For a wrong set of deliveries. The review stays on record and its deliveries become free again.">
                        {!voiding ? (
                            <Button type="button" size="sm" variant="outline" onClick={() => setVoiding(true)}>
                                Void review
                            </Button>
                        ) : (
                            <div className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4">
                                <Label htmlFor="void-reason">Reason (required)</Label>
                                <textarea id="void-reason" className={textareaClass} rows={3} maxLength={500} value={voidReason} onChange={(e) => setVoidReason(e.target.value)} />
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="destructive"
                                        disabled={busy || voidReason.trim().length < MIN_REASON}
                                        onClick={() => router.post(`${base}/void`, { reason: voidReason.trim() }, visit)}
                                    >
                                        {busy ? 'Working...' : 'Void review'}
                                    </Button>
                                    <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setVoiding(false)}>
                                        Cancel
                                    </Button>
                                </div>
                            </div>
                        )}
                    </SectionCard>
                )}
                {review.reasons.void && !review.can.void && <p className="text-sm text-muted-foreground">{review.reasons.void}</p>}
            </div>
        </>
    );
}

PaymentReviewShow.layout = {
    breadcrumbs: [
        { title: 'DV & Finance', href: '/dv-finance' },
        { title: 'Payment review', href: '#' },
    ],
};
