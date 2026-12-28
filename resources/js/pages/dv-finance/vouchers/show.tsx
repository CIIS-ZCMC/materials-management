import { Head, Link, router } from '@inertiajs/react';
import { ClipboardCheck, Download, FileText, Plus, Printer, RefreshCw, Save, Send, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import FinanceCard from '@/components/dv-finance/finance-card';
import type { FinanceData } from '@/components/dv-finance/finance-card';
import FlowStrip from '@/components/dv-finance/flow-strip';
import type { FlowStep } from '@/components/dv-finance/flow-strip';
import { ActionLink, BackLink, brandButton, RecordHeader, SavedText, StickyBar, UnsavedText } from '@/components/dv-finance/record-header';
import { PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { useScrollToStep } from '@/components/purchase-orders/use-scroll-to-step';
import NextStepBanner from '@/components/purchase-orders/next-step-banner';
import type { NextStep } from '@/components/purchase-orders/next-step-banner';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { isFutureDate, todayLocal } from '@/lib/dates';

// Step 7.2: one Disbursement Voucher. Everything (amounts, the amount due, the buttons and the reasons) is worked out by the server
// (DvAmountRule, DvRule, DisbursementVoucherPolicy). While the DV is a Draft the form can be edited and saved; every save is audited.
// For React: `useState` keeps what is typed; nothing is sent to the server until "Save changes".
type Deduction = { kind: string; label: string; amount: string; source: string };
type Option = { value: string; label: string; retention_default?: boolean };

type Voucher = {
    id: number;
    number: string;
    number_year: number | null;
    status: { value: string; label: string };
    dv_date: string;
    fund_cluster: string | null;
    mode_of_payment: string | null;
    mode_other: string | null;
    payee: { name: string; address: string | null; tin: string | null };
    pr_no: string | null;
    po_no: string;
    ors_burs_no: string | null;
    responsibility_center: string | null;
    mfo_pap: string | null;
    particulars: string | null;
    remarks: string | null;
    tax_type: string;
    supply_type: string;
    gross: string;
    deductions: Deduction[];
    deductions_total: string;
    amount_due: string;
    accountant: { name: string | null; position: string | null };
    approver: { name: string | null; position: string | null };
    deliveries: { id: number; iar_number: string; invoice_no: string; amount: string; date_received: string }[];
    invoice_numbers: string[];
    iar_numbers: string[];
    deliveries_total: string;
    gross_matches_deliveries: boolean;
    purchase_order: { id: number; po_number: string; supplier: string | null };
    review_id: number;
    created_by: string | null;
    created_at: string;
    void: { reason: string | null; by: string | null; at: string | null } | null;
    transmittals: { id: number; date: string; remarks: string | null }[];
    printed_at: string | null;
    sent_to_finance_at: string | null;
    coa_email_pending: boolean;
    provisional: boolean;
    can: { edit: boolean; void: boolean; print: boolean; send: boolean; handover: boolean; receive: boolean; disburse: boolean; return: boolean; reopen: boolean };
    reasons: Record<string, string | null>;
    finance: FinanceData;
    options: { tax_types: Option[]; supply_types: Option[]; modes_of_payment: Option[] };
};

const selectClass = 'border-input h-9 w-full rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';
const textareaClass = 'border-input w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function Field({ label, id, error, children }: { label: string; id: string; error?: string; children: React.ReactNode }) {
    return (
        <div className="space-y-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {error && <p className="text-sm text-destructive">{error}</p>}
        </div>
    );
}

// A titled block inside a card, so a long form reads as a few short parts.
function Group({ title, hint, children }: { title: string; hint?: string; children: React.ReactNode }) {
    return (
        <div className="space-y-3 border-t pt-5 first:border-t-0 first:pt-0">
            <div>
                <h3 className="text-sm font-semibold">{title}</h3>
                {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
            </div>
            {children}
        </div>
    );
}

// The typed fields of the form, taken from what the server holds. Used at the start, after every successful save and on "Discard".
const formFrom = (v: Voucher) => ({
    dv_date: v.dv_date,
    fund_cluster: v.fund_cluster ?? '',
    mode_of_payment: v.mode_of_payment ?? '',
    mode_other: v.mode_other ?? '',
    payee_name: v.payee.name,
    payee_address: v.payee.address ?? '',
    payee_tin: v.payee.tin ?? '',
    ors_burs_no: v.ors_burs_no ?? '',
    responsibility_center: v.responsibility_center ?? '',
    mfo_pap: v.mfo_pap ?? '',
    particulars: v.particulars ?? '',
    remarks: v.remarks ?? '',
    tax_type: v.tax_type,
    supply_type: v.supply_type,
    gross: v.gross,
});

type FormState = ReturnType<typeof formFrom>;

const hasRetention = (rows: Deduction[]) => rows.some((d) => d.kind === 'retention');
const snapshot = (f: FormState, rows: Deduction[], retention: boolean) => JSON.stringify([f, rows.map((r) => [r.kind, r.label, r.amount]), retention]);

export default function VoucherShow({ voucher: v, next_step }: { voucher: Voucher; next_step: NextStep | null }) {
    useFlashToast(); // "DV V-26-0001 generated." and "DV saved." arrive as flash messages

    useScrollToStep(next_step);

    const base = `/dv-finance/vouchers/${v.id}`;
    const editable = v.can.edit;
    const voided = v.status.value === 'voided';

    const [f, setF] = useState<FormState>(() => formFrom(v));
    const [rows, setRows] = useState<Deduction[]>(v.deductions);
    const [withRetention, setWithRetention] = useState(hasRetention(v.deductions));
    const [notice, setNotice] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [voiding, setVoiding] = useState(false);
    const [voidReason, setVoidReason] = useState('');
    const [confirmingSend, setConfirmingSend] = useState(false);

    const set = (key: keyof FormState, value: string) => setF((current) => ({ ...current, [key]: value }));
    const setRow = (index: number, patch: Partial<Deduction>) => setRows((current) => current.map((r, i) => (i === index ? { ...r, ...patch, source: 'typed' } : r)));

    // Shown while editing: gross minus the rows as typed (the server recomputes and checks again on Save).
    const cents = (text: string) => Math.round((parseFloat(text) || 0) * 100);
    const liveDeductions = rows.reduce((sum, r) => sum + cents(r.amount), 0);
    const liveDue = ((cents(f.gross) - liveDeductions) / 100).toFixed(2);
    const money = (text: string) => formatPhp(text || '0');

    // Unsaved changes = what is typed differs from what the server holds.
    const dirty = editable && snapshot(f, rows, withRetention) !== snapshot(formFrom(v), v.deductions, hasRetention(v.deductions));

    // A future DV date shows at once and blocks both buttons that save.
    const futureDvDate = editable && isFutureDate(f.dv_date);

    const discard = () => {
        setF(formFrom(v));
        setRows(v.deductions);
        setWithRetention(hasRetention(v.deductions));
        setErrors({});
    };

    const visit = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setErrors({});
            setNotice(null);
        },
        onError: (e: Record<string, string>) => setErrors(e),
        onFinish: () => setBusy(false),
    };

    const save = (resuggest = false) =>
        router.put(
            base,
            { ...f, deductions: rows.map((r) => ({ kind: r.kind, label: r.label, amount: r.amount })), with_retention: withRetention, resuggest },
            {
                ...visit,
                onSuccess: (page) => {
                    const props = page.props as { voucher?: Voucher; flash?: { success?: string | null } };

                    // Show what the server stored, then say so in the bar at the bottom (the toast can be missed).
                    if (props.voucher) {
                        setF(formFrom(props.voucher));
                        setRows(props.voucher.deductions);
                        setWithRetention(hasRetention(props.voucher.deductions));
                    }

                    setNotice(props.flash?.success ?? 'DV saved.');
                },
            },
        );

    // Ticking "With retention" adds the suggested retention row (a percentage of the gross) and unticking removes it, so the
    // total deductions and the amount due follow at once. Every other row stays as typed. The server checks again on Save.
    const toggleRetention = (checked: boolean) => {
        setWithRetention(checked);

        if (!checked) {
            setRows((current) => current.filter((r) => r.kind !== 'retention'));

            return;
        }

        if (rows.some((r) => r.kind === 'retention')) {
            return;
        }

        const query = new URLSearchParams({ gross: f.gross, tax_type: f.tax_type, supply_type: f.supply_type, with_retention: '1' });

        fetch(`/dv-finance/preview?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : null))
            .then((data: { deductions: Deduction[] } | null) => {
                const added = (data?.deductions ?? []).filter((r) => r.kind === 'retention');

                if (added.length > 0) {
                    setRows((current) => (current.some((r) => r.kind === 'retention') ? current : [...added, ...current]));
                }
            });
    };

    const firstError = errors.form ?? Object.values(errors)[0];

    const steps: FlowStep[] = [
        { label: 'Deliveries', state: 'done', href: `/purchase-orders/${v.purchase_order.id}` },
        { label: `Payment review #${v.review_id}`, state: 'done', href: `/payment-reviews/${v.review_id}` },
        { label: `DV ${v.number}`, state: voided ? 'void' : 'current', viewing: true },
        { label: 'IAR transmittal', state: v.transmittals.length > 0 ? 'done' : 'todo' },
        { label: 'Finance', state: v.status.value === 'for_finance_processing' ? 'current' : 'todo' },
    ];

    return (
        <>
            <Head title={`DV ${v.number}`} />

            <div className="space-y-5 p-4">
                <BackLink href="/dv-finance/vouchers">Disbursement vouchers</BackLink>

                <RecordHeader
                    title={
                        <>
                            DV <span className="font-mono">{v.number}</span>
                        </>
                    }
                    subtitle={`PO ${v.purchase_order.po_number}${v.purchase_order.supplier ? ` · ${v.purchase_order.supplier}` : ''}`}
                    badges={<Badge variant={voided ? 'destructive' : 'secondary'}>{v.status.label}</Badge>}
                    actions={
                        <>
                            <ActionLink href={`/payment-reviews/${v.review_id}`} icon={ClipboardCheck}>
                                Payment review #{v.review_id}
                            </ActionLink>
                            <ActionLink href={`/purchase-orders/${v.purchase_order.id}`} icon={FileText}>
                                Open the PO
                            </ActionLink>
                        </>
                    }
                />

                <FlowStrip steps={steps} />

                <NextStepBanner step={next_step} />

                {v.provisional && <Notice tone="warning">{PROVISIONAL_NOTE} Tax rows and the accountant are suggestions until Accounting confirms them.</Notice>}
                {v.void && (
                    <Notice tone="danger">
                        Voided{v.void.at ? ` on ${v.void.at}` : ''}
                        {v.void.by ? ` by ${v.void.by}` : ''}. Reason: {v.void.reason}
                    </Notice>
                )}
                {firstError && <Notice tone="danger">{firstError}</Notice>}
                {!editable && v.reasons.edit && !voided && <Notice tone="info">{v.reasons.edit}</Notice>}

                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
                    {/* Main column: what is edited */}
                    <div className="min-w-0 space-y-5">
                        <SectionCard title="Voucher details" description="Header details of the DV. Edit them while the DV is a draft.">
                            <div className="space-y-5">
                                <Group title="Payee">
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <Field label="Payee" id="payee_name" error={errors.payee_name}>
                                            <Input id="payee_name" disabled={!editable} value={f.payee_name} onChange={(e) => set('payee_name', e.target.value)} />
                                        </Field>
                                        <Field label="Payee TIN" id="payee_tin">
                                            <Input id="payee_tin" disabled={!editable} value={f.payee_tin} onChange={(e) => set('payee_tin', e.target.value)} />
                                        </Field>
                                        <div className="md:col-span-2">
                                            <Field label="Payee address" id="payee_address">
                                                <Input id="payee_address" disabled={!editable} value={f.payee_address} onChange={(e) => set('payee_address', e.target.value)} />
                                            </Field>
                                        </div>
                                    </div>
                                </Group>

                                <Group title="Payment">
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <Field label="DV date" id="dv_date" error={futureDvDate ? 'The DV date cannot be in the future.' : errors.dv_date}>
                                            <Input id="dv_date" type="date" max={todayLocal()} disabled={!editable} aria-invalid={futureDvDate} value={f.dv_date} onChange={(e) => set('dv_date', e.target.value)} />
                                        </Field>
                                        <Field label="Fund cluster" id="fund_cluster" error={errors.fund_cluster}>
                                            <Input id="fund_cluster" disabled={!editable} value={f.fund_cluster} onChange={(e) => set('fund_cluster', e.target.value)} />
                                        </Field>
                                        <Field label="Mode of payment" id="mode_of_payment">
                                            <select id="mode_of_payment" className={selectClass} disabled={!editable} value={f.mode_of_payment} onChange={(e) => set('mode_of_payment', e.target.value)}>
                                                <option value="">Not chosen yet</option>
                                                {v.options.modes_of_payment.map((o) => (
                                                    <option key={o.value} value={o.value}>
                                                        {o.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </Field>
                                        {f.mode_of_payment === 'others' && (
                                            <Field label="Other mode (specify)" id="mode_other" error={errors.mode_other}>
                                                <Input id="mode_other" disabled={!editable} value={f.mode_other} onChange={(e) => set('mode_other', e.target.value)} />
                                            </Field>
                                        )}
                                    </div>
                                </Group>

                                <Group title="References" hint="PR, PO, invoice and IAR numbers come from the PO and its deliveries; they are not typed here.">
                                    <div className="flex flex-wrap gap-2 text-xs">
                                        <Badge variant="outline">PR no. {v.pr_no ?? '—'}</Badge>
                                        <Badge variant="outline">PO no. {v.po_no}</Badge>
                                        <Badge variant="outline">Invoices: {v.invoice_numbers.join(', ') || '—'}</Badge>
                                        <Badge variant="outline">IARs: {v.iar_numbers.join(', ') || '—'}</Badge>
                                    </div>
                                    <div className="grid gap-4 md:grid-cols-3">
                                        <Field label="ORS/BURS no." id="ors_burs_no">
                                            <Input id="ors_burs_no" disabled={!editable} value={f.ors_burs_no} onChange={(e) => set('ors_burs_no', e.target.value)} />
                                        </Field>
                                        <Field label="Responsibility center" id="responsibility_center">
                                            <Input id="responsibility_center" disabled={!editable} value={f.responsibility_center} onChange={(e) => set('responsibility_center', e.target.value)} />
                                        </Field>
                                        <Field label="MFO/PAP" id="mfo_pap">
                                            <Input id="mfo_pap" disabled={!editable} value={f.mfo_pap} onChange={(e) => set('mfo_pap', e.target.value)} />
                                        </Field>
                                    </div>
                                </Group>

                                <Group title="Particulars and remarks">
                                    <Field label="Particulars" id="particulars">
                                        <textarea id="particulars" className={textareaClass} rows={3} maxLength={2000} disabled={!editable} value={f.particulars} onChange={(e) => set('particulars', e.target.value)} />
                                    </Field>
                                    <Field label="Remarks" id="remarks">
                                        <Input id="remarks" maxLength={500} disabled={!editable} value={f.remarks} onChange={(e) => set('remarks', e.target.value)} />
                                    </Field>
                                </Group>
                            </div>
                        </SectionCard>

                        <SectionCard title="Amounts" description="Amount due = gross amount minus the deductions. The rows are suggestions; change any of them.">
                            <div className="space-y-5">
                                <div className="grid gap-4 md:grid-cols-3">
                                    <Field label="Tax type" id="tax_type" error={errors.tax_type}>
                                        <select id="tax_type" className={selectClass} disabled={!editable} value={f.tax_type} onChange={(e) => set('tax_type', e.target.value)}>
                                            {v.options.tax_types.map((o) => (
                                                <option key={o.value} value={o.value}>
                                                    {o.label}
                                                </option>
                                            ))}
                                        </select>
                                    </Field>
                                    <Field label="Type of supplies" id="supply_type" error={errors.supply_type}>
                                        <select id="supply_type" className={selectClass} disabled={!editable} value={f.supply_type} onChange={(e) => set('supply_type', e.target.value)}>
                                            {v.options.supply_types.map((o) => (
                                                <option key={o.value} value={o.value}>
                                                    {o.label}
                                                </option>
                                            ))}
                                        </select>
                                    </Field>
                                    <Field label="Gross amount (PHP)" id="gross" error={errors.gross}>
                                        <Input id="gross" inputMode="decimal" className="tabular-nums" disabled={!editable} value={f.gross} onChange={(e) => set('gross', e.target.value)} />
                                    </Field>
                                </div>

                                <div className="space-y-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <h3 className="text-sm font-semibold">Deductions</h3>
                                        <span className="text-xs text-muted-foreground tabular-nums">Total {editable ? money((liveDeductions / 100).toFixed(2)) : formatPhp(v.deductions_total)}</span>
                                    </div>

                                    {rows.length === 0 && <p className="rounded-lg border border-dashed px-3 py-4 text-center text-sm text-muted-foreground">No deductions.</p>}

                                    {/* Column titles, so it is clear what each box is (the placeholders disappear once something is typed). */}
                                    {rows.length > 0 && (
                                        <div className="hidden gap-2 px-[calc(0.5rem+1px)] text-xs font-medium text-muted-foreground sm:flex">
                                            <span className="min-w-48 flex-1">Deduction name</span>
                                            <span className="w-36">Amount (PHP)</span>
                                        </div>
                                    )}

                                    {rows.map((r, i) => (
                                        <div key={i} className="space-y-1">
                                            <div className="flex flex-wrap items-center gap-2 rounded-lg border bg-background p-2">
                                                <Input className="min-w-48 flex-1" aria-label="Deduction name" placeholder="Deduction name, e.g. Withholding tax" disabled={!editable} value={r.label} onChange={(e) => setRow(i, { label: e.target.value })} />
                                                <Input className="w-36 tabular-nums" aria-label="Amount (PHP)" placeholder="0.00" inputMode="decimal" disabled={!editable} value={r.amount} onChange={(e) => setRow(i, { amount: e.target.value })} />
                                                <Badge variant={r.source === 'suggested' ? 'secondary' : 'outline'}>{r.source === 'suggested' ? 'Suggested' : 'Typed'}</Badge>
                                                {editable && (
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="ghost"
                                                        className="text-muted-foreground hover:text-destructive"
                                                        aria-label={`Remove ${r.label || 'this deduction'}`}
                                                        onClick={() => setRows((current) => current.filter((_, k) => k !== i))}
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                )}
                                            </div>
                                            {errors[`deductions.${i}.label`] && <p className="text-sm text-destructive">{errors[`deductions.${i}.label`]}</p>}
                                            {errors[`deductions.${i}.amount`] && <p className="text-sm text-destructive">{errors[`deductions.${i}.amount`]}</p>}
                                        </div>
                                    ))}
                                    {errors.deductions && <p className="text-sm text-destructive">{errors.deductions}</p>}

                                    {editable && (
                                        <div className="flex flex-wrap items-center gap-2 pt-1">
                                            <Button type="button" variant="outline" onClick={() => setRows((current) => [...current, { kind: 'other', label: '', amount: '0.00', source: 'typed' }])}>
                                                <Plus className="size-4" /> Add a deduction
                                            </Button>
                                            <Button type="button" variant="outline" disabled={busy || futureDvDate} onClick={() => save(true)} title="Replace all rows with the suggested ones and save">
                                                <RefreshCw className="size-4" /> Re-suggest rows
                                            </Button>
                                            <label className="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm">
                                                <input type="checkbox" checked={withRetention} onChange={(e) => toggleRetention(e.target.checked)} /> With retention
                                            </label>
                                        </div>
                                    )}
                                </div>
                            </div>
                        </SectionCard>
                    </div>

                    {/* Side column: the result and the facts */}
                    <aside className="min-w-0 space-y-5">
                        <div className="rounded-xl border-2 border-[#0f8a3e]/30 bg-[#0f8a3e]/5 p-5 dark:border-[#f5e400]/30 dark:bg-[#f5e400]/5">
                            <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">Amount due</p>
                            <p className="mt-1 text-3xl font-semibold tabular-nums">{editable ? money(liveDue) : formatPhp(v.amount_due)}</p>
                            <dl className="mt-4 space-y-1.5 text-sm tabular-nums">
                                <div className="flex justify-between gap-2">
                                    <dt className="text-muted-foreground">Gross amount</dt>
                                    <dd>{money(f.gross)}</dd>
                                </div>
                                <div className="flex justify-between gap-2">
                                    <dt className="text-muted-foreground">Total deductions</dt>
                                    <dd>− {editable ? money((liveDeductions / 100).toFixed(2)) : formatPhp(v.deductions_total)}</dd>
                                </div>
                            </dl>
                            {!v.gross_matches_deliveries && <p className="mt-3 text-xs text-amber-700 dark:text-amber-400">The gross amount differs from the deliveries total ({formatPhp(v.deliveries_total)}).</p>}
                        </div>

                        <SectionCard title="Deliveries paid" description="Invoices and IARs come from the deliveries.">
                            <ul className="divide-y text-sm">
                                {v.deliveries.map((d) => (
                                    <li key={d.id}>
                                        <Link href={`/deliveries/${d.id}`} className="flex items-center justify-between gap-3 rounded-md py-2 transition-colors hover:bg-muted/50">
                                            <span className="min-w-0">
                                                <span className="block font-mono font-medium">IAR {d.iar_number}</span>
                                                <span className="block truncate text-xs text-muted-foreground">
                                                    Invoice {d.invoice_no} · {d.date_received}
                                                </span>
                                            </span>
                                            <span className="shrink-0 tabular-nums">{formatPhp(d.amount)}</span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2 flex justify-between border-t pt-2 text-sm font-medium tabular-nums">
                                <span>Deliveries total</span>
                                <span>{formatPhp(v.deliveries_total)}</span>
                            </p>
                        </SectionCard>

                        <SectionCard title="Signatories" description="Copied from the rules when the DV is saved (the accountant follows the amount).">
                            <dl className="space-y-3 text-sm">
                                <div>
                                    <dt className="text-xs text-muted-foreground">C. Certified</dt>
                                    <dd className="font-medium">{v.accountant.name ?? '—'}</dd>
                                    {v.accountant.position && <dd className="text-xs text-muted-foreground">{v.accountant.position}</dd>}
                                </div>
                                <div>
                                    <dt className="text-xs text-muted-foreground">D. Approved for payment</dt>
                                    <dd className="font-medium">{v.approver.name ?? '—'}</dd>
                                    {v.approver.position && <dd className="text-xs text-muted-foreground">{v.approver.position}</dd>}
                                </div>
                            </dl>
                        </SectionCard>

                        {!voided && (
                            <div
                                id="print-send"
                                className={`scroll-mt-4 rounded-xl ${next_step && ['finish_dv', 'send_dv'].includes(next_step.key) ? 'ring-2 ring-[#0f8a3e]/50 dark:ring-[#f5e400]/50' : ''}`}
                            >
                            <SectionCard title="Print and send" description="Print the DV, then send it to Finance processing.">
                                <div className="space-y-3 text-sm">
                                    <p className="text-muted-foreground">
                                        {v.printed_at ? `Printed ${v.printed_at}.` : 'Not printed yet.'}
                                        {v.sent_to_finance_at ? ` Sent to Finance processing ${v.sent_to_finance_at}.` : ''}
                                    </p>
                                    {dirty && v.can.print && <p className="text-xs text-amber-700 dark:text-amber-400">You have unsaved changes. Save first: the printout shows the saved DV.</p>}
                                    {v.can.print && !dirty ? (
                                        <div className="flex flex-wrap gap-2">
                                            <Button asChild type="button" variant="outline">
                                                <a href={`${base}/print`} target="_blank" rel="noreferrer" onClick={() => window.setTimeout(() => router.reload(), 3000)}>
                                                    <Printer className="size-4" /> Print DV
                                                </a>
                                            </Button>
                                            <Button asChild type="button" variant="outline">
                                                <a href={`${base}/print?download=1`} onClick={() => window.setTimeout(() => router.reload(), 3000)}>
                                                    <Download className="size-4" /> Download PDF
                                                </a>
                                            </Button>
                                        </div>
                                    ) : (
                                        v.reasons.print && <p className="text-xs text-muted-foreground">{v.reasons.print}</p>
                                    )}
                                    {v.can.send && !confirmingSend && (
                                        <Button type="button" className={brandButton} disabled={busy} onClick={() => setConfirmingSend(true)}>
                                            <Send className="size-4" /> Send to Finance processing
                                        </Button>
                                    )}
                                    {v.can.send && confirmingSend && (
                                        <div className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3">
                                            <p className="text-xs">After sending, this DV can no longer be edited or voided here. Continue?</p>
                                            <div className="flex flex-wrap gap-2">
                                                <Button type="button" className={brandButton} disabled={busy} onClick={() => router.post(`${base}/send`, {}, visit)}>
                                                    {busy ? 'Sending...' : 'Yes, send it'}
                                                </Button>
                                                <Button type="button" variant="ghost" disabled={busy} onClick={() => setConfirmingSend(false)}>
                                                    Cancel
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                    {!v.can.send && v.reasons.send && v.status.value === 'draft' && <p className="text-xs text-muted-foreground">{v.reasons.send}</p>}
                                    {/* Who does the handover: the Messenger, on this page, after the DV is sent. */}
                                    {(v.status.value === 'draft' || v.status.value === 'returned') && (
                                        <p className="rounded-md bg-muted/50 p-2 text-xs text-muted-foreground">
                                            Next after sending: the <span className="font-medium text-foreground">Messenger</span> hands the printed DV package to Finance and records the handover here (who received it, plus a signed copy).
                                        </p>
                                    )}
                                    {v.status.value === 'for_finance_processing' && v.finance.handovers.length === 0 && (
                                        <p className="rounded-md bg-muted/50 p-2 text-xs text-muted-foreground">
                                            Waiting for the <span className="font-medium text-foreground">Messenger</span> to hand the package to Finance and record the handover on this page. Only users with the Messenger job see that form.
                                        </p>
                                    )}
                                    {v.coa_email_pending && <p className="text-xs text-muted-foreground">Pending: email the DV files and the transmittal to COA (no email is sent yet).</p>}
                                </div>
                            </SectionCard>
                            </div>
                        )}

                        <div id="finance-card" className="scroll-mt-4">
                            <FinanceCard id={v.id} status={v.status.value} can={v.can} reasons={v.reasons} finance={v.finance} />
                        </div>

                        {v.transmittals.length > 0 && (
                            <SectionCard title="Transmittals" description="The IAR transmittals this DV is listed on.">
                                <ul className="space-y-3 text-sm">
                                    {v.transmittals.map((t) => (
                                        <li key={t.id} className="space-y-2 rounded-lg border p-3">
                                            <div className="min-w-0">
                                                <p className="font-medium">Transmittal of {t.date}</p>
                                                {t.remarks && <p className="break-words text-xs text-muted-foreground">{t.remarks}</p>}
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <Button asChild type="button" variant="outline" size="sm">
                                                    <a href={`/dv-finance/transmittals/${t.id}/print`} target="_blank" rel="noreferrer">
                                                        <Printer className="size-4" /> Print transmittal
                                                    </a>
                                                </Button>
                                                <Button asChild type="button" variant="outline" size="sm">
                                                    <a href={`/dv-finance/transmittals/${t.id}/print?download=1`}>
                                                        <Download className="size-4" /> Download PDF
                                                    </a>
                                                </Button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </SectionCard>
                        )}

                        {v.can.void && (
                            <div className="space-y-3 rounded-xl border border-destructive/30 p-5">
                                <div>
                                    <h3 className="text-sm font-semibold">Void this DV</h3>
                                    <p className="text-xs text-muted-foreground">For a wrong DV. It stays on record, its number is never used again, and its payment review and deliveries are free again.</p>
                                </div>
                                {!voiding ? (
                                    <Button type="button" variant="outline" className="border-destructive/40 text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={() => setVoiding(true)}>
                                        <Trash2 className="size-4" /> Void DV
                                    </Button>
                                ) : (
                                    <div className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4">
                                        <Label htmlFor="void-reason">Reason (required)</Label>
                                        <textarea id="void-reason" className={textareaClass} rows={3} maxLength={500} value={voidReason} onChange={(e) => setVoidReason(e.target.value)} />
                                        <div className="flex flex-wrap gap-2">
                                            <Button type="button" variant="destructive" disabled={busy || voidReason.trim().length < 5} onClick={() => router.post(`${base}/void`, { reason: voidReason.trim() }, visit)}>
                                                {busy ? 'Working...' : 'Void DV'}
                                            </Button>
                                            <Button type="button" variant="ghost" disabled={busy} onClick={() => setVoiding(false)}>
                                                Cancel
                                            </Button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                        {v.reasons.void && !v.can.void && !voided && <p className="text-sm text-muted-foreground">{v.reasons.void}</p>}

                        <p className="text-xs text-muted-foreground">
                            Generated by {v.created_by ?? '—'} on {v.created_at}.
                        </p>
                    </aside>
                </div>

                {editable && (dirty || notice) && (
                    <StickyBar>
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                            <span>
                                <span className="text-muted-foreground">Amount due </span>
                                <span className="font-semibold tabular-nums">{money(liveDue)}</span>
                            </span>
                            {dirty ? <UnsavedText /> : notice && <SavedText>{notice}</SavedText>}
                            {futureDvDate && <span className="text-sm text-destructive">Fix the DV date to save.</span>}
                        </div>
                        <div className="flex gap-2">
                            {dirty && (
                                <Button type="button" variant="ghost" disabled={busy} onClick={discard}>
                                    Discard
                                </Button>
                            )}
                            <Button type="button" className={cn(brandButton)} disabled={busy || !dirty || futureDvDate} onClick={() => save(false)}>
                                <Save className="size-4" />
                                {busy ? 'Saving...' : 'Save changes'}
                            </Button>
                        </div>
                    </StickyBar>
                )}
            </div>
        </>
    );
}

VoucherShow.layout = {
    breadcrumbs: [
        { title: 'DV & Finance', href: '/dv-finance' },
        { title: 'Disbursement vouchers', href: '/dv-finance/vouchers' },
    ],
};