import { Head, router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, FileText, Save, Undo2, Wallet, XCircle } from 'lucide-react';
import { useState } from 'react';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import FlowStrip from '@/components/dv-finance/flow-strip';
import ProcurementBlock from '@/components/payment-reviews/procurement-block';
import type { ProcurementData } from '@/components/payment-reviews/procurement-block';
import type { FlowStep } from '@/components/dv-finance/flow-strip';
import { ActionLink, BackLink, brandButton, RecordHeader, SavedText, StickyBar, UnsavedText } from '@/components/dv-finance/record-header';
import { PaymentStateBadge, PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import type { PaymentState } from '@/components/payment-reviews/payment-shared';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

// Step 7.1 and 7.2: one payment review. Everything shown here (the checks, the reasons, the state, the buttons) is worked out by the
// server (PaymentReadinessRule, PaymentReviewPolicy, DisbursementVoucherPolicy). Hiding a button is for convenience only.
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

type ChecklistItem = { key: string; label: string; required: boolean; state: 'ok' | 'missing' | 'na' | null; note: string | null; from_po: { state: string; by: string | null } | null };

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
    procurement: ProcurementData | null;
    override: { reason: string | null; by: string | null; at: string; waived: string[]; covers_now: boolean } | null;
    void: { reason: string | null; by: string | null; at: string | null } | null;
    can: { edit_checklist: boolean; override: boolean; void: boolean };
    reasons: { edit_checklist: string | null; override: string | null; void: string | null };
};

// The DV made from this review (if any) and whether the user may generate one now (DisbursementVoucherPolicy + DvRule).
type VoucherInfo = { id: number; number: string; status: { value: string; label: string } } | null;
type DvInfo = { can_generate: boolean; reason: string | null };

const SEVERITY_TEXT: Record<Check['severity'], string> = {
    block: 'Cannot be overridden',
    waivable: 'The MMS Head may override',
    warn: 'Information only',
};

const selectClass =
    'border-input h-9 rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass = 'w-full rounded-md border bg-background px-3 py-2 text-sm';

const MIN_REASON = 5;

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

// The most important box of the page: what happens next (open the DV, generate it, or why not yet).
function NextStep({ voucher, dv, base }: { voucher: VoucherInfo; dv: DvInfo; base: string }) {
    if (voucher) {
        return (
            <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border-2 border-[#0f8a3e]/40 bg-[#0f8a3e]/5 p-5 dark:border-[#f5e400]/40 dark:bg-[#f5e400]/5">
                <div className="flex items-start gap-3">
                    <Wallet className="mt-0.5 size-6 shrink-0 text-[#0f8a3e] dark:text-[#f5e400]" />
                    <div className="space-y-1">
                        <p className="flex flex-wrap items-center gap-2 font-semibold">
                            DV <span className="font-mono">{voucher.number}</span>
                            <Badge variant="secondary">{voucher.status.label}</Badge>
                        </p>
                        <p className="text-sm text-muted-foreground">This review is locked while the DV exists. Void the DV to change the review.</p>
                    </div>
                </div>
                <ActionLink href={`/dv-finance/vouchers/${voucher.id}`} icon={Wallet} primary>
                    Open the DV
                </ActionLink>
            </div>
        );
    }

    if (dv.can_generate) {
        return (
            <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border-2 border-[#0f8a3e]/40 bg-[#0f8a3e]/5 p-5 dark:border-[#f5e400]/40 dark:bg-[#f5e400]/5">
                <div className="flex items-start gap-3">
                    <CheckCircle2 className="mt-0.5 size-6 shrink-0 text-[#0f8a3e] dark:text-[#f5e400]" />
                    <div className="space-y-1">
                        <p className="font-semibold">Ready for the disbursement voucher</p>
                        <p className="text-sm text-muted-foreground">Every check passes (or the MMS Head has overridden the waivable ones). Generate the DV from this review.</p>
                    </div>
                </div>
                <ActionLink href={`${base}/dv/create`} icon={Wallet} primary>
                    Generate DV
                </ActionLink>
            </div>
        );
    }

    if (dv.reason) {
        return (
            <div className="flex items-start gap-3 rounded-xl border border-dashed p-5">
                <Wallet className="mt-0.5 size-6 shrink-0 text-muted-foreground" />
                <div className="space-y-1">
                    <p className="font-semibold">The DV cannot be generated yet</p>
                    <p className="text-sm text-muted-foreground">{dv.reason}</p>
                </div>
            </div>
        );
    }

    return null;
}

export default function PaymentReviewShow({ review, voucher, dv }: { review: Review; voucher: VoucherInfo; dv: DvInfo }) {
    useFlashToast(); // "Payment review #1 started...", "Supplier checklist saved.", "Override recorded."

    const base = `/payment-reviews/${review.id}`;
    const [marks, setMarks] = useState<Record<string, { state: string; note: string }>>(
        Object.fromEntries(review.checklist.items.map((item) => [item.key, { state: item.state ?? '', note: item.note ?? '' }])),
    );
    const [overrideReason, setOverrideReason] = useState('');
    const [voiding, setVoiding] = useState(false);
    const [voidReason, setVoidReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [changeReason, setChangeReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const visit = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setError(null);
            setNotice(null);
        },
        onSuccess: (page: { props: unknown }) => setNotice((page.props as { flash?: { success?: string | null } }).flash?.success ?? 'Done.'),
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

        router.put(`${base}/checklist`, { items, reason: changeReason.trim() || null }, visit);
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

    // Step 4.8b: changing what came from the PO checklist needs a reason (the server checks too).
    const needsReason = review.checklist.items.some((item) => item.from_po && (marks[item.key]?.state ?? '') !== (item.state ?? ''));
    const markedCount = review.checklist.items.filter((item) => marks[item.key]?.state).length;
    const requiredBlank = review.checklist.items.filter((item) => item.required && !marks[item.key]?.state).length;
    const changed = review.checklist.items.some((item) => (marks[item.key]?.state ?? '') !== (item.state ?? '') || (marks[item.key]?.note ?? '') !== (item.note ?? ''));

    const open = review.status.value === 'open';
    const voided = review.status.value === 'void' || review.void !== null;

    // Failing checks first, so what needs attention is at the top.
    const checks = [...review.checks].sort((a, b) => Number(a.passed) - Number(b.passed));
    const passing = review.checks.filter((c) => c.passed).length;

    const steps: FlowStep[] = [
        { label: 'Deliveries', state: 'done', href: `/purchase-orders/${review.purchase_order.id}` },
        { label: `Payment review #${review.id}`, state: voided ? 'void' : voucher ? 'done' : 'current', viewing: true },
        { label: voucher ? `DV ${voucher.number}` : 'DV', state: voucher ? 'current' : 'todo', href: voucher ? `/dv-finance/vouchers/${voucher.id}` : undefined },
        { label: 'IAR transmittal', state: 'todo' },
        { label: 'Finance', state: 'todo' },
    ];

    const showBar = (review.can.edit_checklist && changed) || notice !== null;

    return (
        <>
            <Head title={`Payment review #${review.id}`} />

            <div className="space-y-5 p-4">
                <BackLink href="/dv-finance?tab=open">Payment reviews</BackLink>

                <RecordHeader
                    title={`Payment review #${review.id}`}
                    subtitle={`PO ${review.purchase_order.po_number}${review.purchase_order.supplier ? ` · ${review.purchase_order.supplier}` : ''}`}
                    badges={open ? <PaymentStateBadge state={review.state} /> : <Badge variant="outline">{review.status.label}</Badge>}
                    actions={
                        <>
                            {voucher && (
                                <ActionLink href={`/dv-finance/vouchers/${voucher.id}`} icon={Wallet} primary>
                                    Open the DV
                                </ActionLink>
                            )}
                            <ActionLink href={`/purchase-orders/${review.purchase_order.id}`} icon={FileText}>
                                Open the PO
                            </ActionLink>
                        </>
                    }
                />

                <FlowStrip steps={steps} />

                {review.provisional && <Notice tone="warning">{PROVISIONAL_NOTE}</Notice>}
                {review.void && (
                    <Notice tone="danger">
                        This review was voided: {review.void.reason ?? 'no reason was recorded'} · {review.void.by ?? '—'} · {review.void.at ?? '—'}
                    </Notice>
                )}
                {error && <Notice tone="danger">{error}</Notice>}

                {open && <NextStep voucher={voucher} dv={dv} base={base} />}

                <p className="text-xs text-muted-foreground">
                    Started by {review.created_by ?? '—'} on {review.created_at}. Nothing here changes the PO or its deliveries.
                </p>

                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    {/* Main column: the work (the supplier checklist) */}
                    <div className="min-w-0 space-y-5">
                        <ProcurementBlock data={review.procurement} canEdit={review.can.edit_checklist} url={`${base}/checklist`} />

                        <SectionCard
                            title="Supplier document checklist"
                            description="Mark each item OK, Missing or N/A. A required item that is Missing or not marked fails the check. Items marked if applicable never fail it."
                            actions={
                                review.can.edit_checklist && (
                                    <Button type="button" className={cn(brandButton)} disabled={busy || !changed} onClick={saveChecklist}>
                                        <Save className="size-4" />
                                        {busy ? 'Saving...' : 'Save checklist'}
                                    </Button>
                                )
                            }
                        >
                            <div className="space-y-4">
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
                                            Mark &quot;if applicable&quot; N/A
                                        </Button>
                                        <Button type="button" size="sm" variant="ghost" disabled={!changed} onClick={undoChanges}>
                                            <Undo2 className="size-4" /> Undo
                                        </Button>
                                    </div>
                                )}

                                <p className="text-sm text-muted-foreground">
                                    {markedCount} of {review.checklist.items.length} marked
                                    {requiredBlank > 0 ? `, ${requiredBlank} required not marked yet.` : ', every required item is marked.'}
                                </p>

                                {needsReason && (
                                    <div className="space-y-1.5 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3">
                                        <Label htmlFor="checklist-reason">Why are you changing what the PO checklist said? (required)</Label>
                                        <Input id="checklist-reason" maxLength={500} value={changeReason} onChange={(e) => setChangeReason(e.target.value)} />
                                    </div>
                                )}

                                <ul className="space-y-2">
                                    {review.checklist.items.map((item) => {
                                        const state = marks[item.key]?.state ?? '';

                                        return (
                                            <li
                                                key={item.key}
                                                className={cn(
                                                    'grid gap-2 rounded-lg border border-l-4 bg-background p-3 sm:grid-cols-[1fr_9rem_1fr] sm:items-center',
                                                    state === 'ok' && 'border-l-green-600',
                                                    state === 'missing' && 'border-l-destructive',
                                                    state === 'na' && 'border-l-muted-foreground/40',
                                                    state === '' && (item.required ? 'border-l-amber-500' : 'border-l-transparent'),
                                                )}
                                            >
                                                <Label htmlFor={`state-${item.key}`} className="break-words">
                                                    {item.label}
                                                    <span className="ml-1 text-xs font-normal text-muted-foreground">{item.required ? '(required)' : '(if applicable)'}</span>
                                                    {item.from_po && (
                                                        <span className="block text-xs font-normal text-muted-foreground">
                                                            From the PO checklist, marked by {item.from_po.by ?? 'unknown'}
                                                            {item.from_po.state === 'missing' ? '. Marked with comments there, so it starts as Missing.' : ''}
                                                        </span>
                                                    )}
                                                </Label>
                                                <select
                                                    id={`state-${item.key}`}
                                                    className={selectClass}
                                                    disabled={!review.can.edit_checklist}
                                                    value={state}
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
                                        );
                                    })}
                                </ul>
                            </div>
                        </SectionCard>
                    </div>

                    {/* Side column: the result and the facts */}
                    <aside className="min-w-0 space-y-5">
                        <SectionCard title="Readiness checks" description={`${passing} of ${review.checks.length} pass. Worked out again every time this page opens.`}>
                            <ul className="space-y-2">
                                {checks.map((check) => (
                                    <li key={check.key} className={cn('flex gap-3 rounded-lg border bg-background p-3', !check.passed && check.severity !== 'warn' && 'border-destructive/40 bg-destructive/5')}>
                                        <CheckIcon check={check} />
                                        <div className="min-w-0 flex-1 space-y-1">
                                            <p className="text-sm font-medium">{check.label}</p>
                                            {!check.passed && <Badge variant="outline">{SEVERITY_TEXT[check.severity]}</Badge>}
                                            {!check.passed && check.reason && <p className="text-sm break-words text-muted-foreground">{check.reason}</p>}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        <SectionCard title="Deliveries" description="Open the PO to see a delivery's documents and quantities.">
                            <ul className="divide-y text-sm">
                                {review.deliveries.map((d) => (
                                    <li key={d.id} className="flex items-start justify-between gap-3 py-2">
                                        <div className="min-w-0">
                                            <p className="font-mono font-medium">IAR {d.iar_number}</p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                Invoice {d.invoice_no} · {d.date_received} · Fund {d.fund_cluster}
                                            </p>
                                        </div>
                                        <div className="shrink-0 space-y-1 text-right">
                                            <p className="tabular-nums">{formatPhp(d.amount)}</p>
                                            <Badge variant={d.status.value === 'complete' ? 'secondary' : 'outline'}>{d.status.label}</Badge>
                                        </div>
                                    </li>
                                ))}
                                {review.deliveries.length === 0 && <li className="py-2 text-muted-foreground">No deliveries.</li>}
                            </ul>
                        </SectionCard>

                        {/* MMS Head override */}
                        {(review.override || review.can.override || review.reasons.override) && (
                            <SectionCard title="MMS Head override" description="Waives only the checks that fail today and are marked as waivable. It never waives a check that cannot be overridden.">
                                <div className="space-y-3">
                                    {review.override && (
                                        <div className="space-y-1 rounded-lg border bg-background p-3 text-sm">
                                            <p className="font-medium">
                                                Recorded by {review.override.by ?? '—'} on {review.override.at}
                                            </p>
                                            <p className="break-words">Reason: {review.override.reason}</p>
                                            <p className="text-muted-foreground">Waived: {review.override.waived.join(', ') || '—'}</p>
                                            {open && !review.override.covers_now && <p className="text-amber-700 dark:text-amber-400">A check that fails now was not part of this override. Record a new one.</p>}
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
                                                className={cn(brandButton)}
                                                disabled={busy || overrideReason.trim().length < MIN_REASON}
                                                onClick={() => router.post(`${base}/override`, { reason: overrideReason.trim() }, { ...visit, onSuccess: (page) => { visit.onSuccess(page); setOverrideReason(''); } })}
                                            >
                                                {busy ? 'Working...' : 'Record override'}
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            </SectionCard>
                        )}

                        {/* Void */}
                        {review.can.void && (
                            <div className="space-y-3 rounded-xl border border-destructive/30 p-5">
                                <div>
                                    <h3 className="text-sm font-semibold">Void this review</h3>
                                    <p className="text-xs text-muted-foreground">For a wrong set of deliveries. The review stays on record and its deliveries become free again.</p>
                                </div>
                                {!voiding ? (
                                    <Button type="button" variant="outline" className="border-destructive/40 text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={() => setVoiding(true)}>
                                        Void review
                                    </Button>
                                ) : (
                                    <div className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4">
                                        <Label htmlFor="void-reason">Reason (required)</Label>
                                        <textarea id="void-reason" className={textareaClass} rows={3} maxLength={500} value={voidReason} onChange={(e) => setVoidReason(e.target.value)} />
                                        <div className="flex flex-wrap gap-2">
                                            <Button type="button" variant="destructive" disabled={busy || voidReason.trim().length < MIN_REASON} onClick={() => router.post(`${base}/void`, { reason: voidReason.trim() }, visit)}>
                                                {busy ? 'Working...' : 'Void review'}
                                            </Button>
                                            <Button type="button" variant="ghost" disabled={busy} onClick={() => setVoiding(false)}>
                                                Cancel
                                            </Button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                        {review.reasons.void && !review.can.void && <p className="text-sm text-muted-foreground">{review.reasons.void}</p>}
                    </aside>
                </div>

                {showBar && (
                    <StickyBar>
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                            {review.can.edit_checklist && changed ? <UnsavedText /> : notice && <SavedText>{notice}</SavedText>}
                            {review.can.edit_checklist && changed && (
                                <span className="text-sm text-muted-foreground">
                                    {markedCount} of {review.checklist.items.length} marked
                                </span>
                            )}
                        </div>
                        {review.can.edit_checklist && changed && (
                            <div className="flex gap-2">
                                <Button type="button" variant="ghost" disabled={busy} onClick={undoChanges}>
                                    Undo
                                </Button>
                                <Button type="button" className={cn(brandButton)} disabled={busy} onClick={saveChecklist}>
                                    <Save className="size-4" />
                                    {busy ? 'Saving...' : 'Save checklist'}
                                </Button>
                            </div>
                        )}
                    </StickyBar>
                )}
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