import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

// Step 7.2: one Disbursement Voucher. Everything (amounts, the amount due, the buttons and the reasons) is worked out by the server
// (DvAmountRule, DvRule, DisbursementVoucherPolicy). While the DV is a Draft the form below can be edited and saved; every save is
// audited. For React: `useState` keeps what is typed; nothing is sent to the server until "Save".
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
    provisional: boolean;
    can: { edit: boolean; void: boolean };
    reasons: { edit: string | null; void: string | null };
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

export default function VoucherShow({ voucher: v }: { voucher: Voucher }) {
    const base = `/dv-finance/vouchers/${v.id}`;
    const editable = v.can.edit;

    const [f, setF] = useState({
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
    const [rows, setRows] = useState<Deduction[]>(v.deductions);
    const [withRetention, setWithRetention] = useState(v.deductions.some((d) => d.kind === 'retention'));
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [voiding, setVoiding] = useState(false);
    const [voidReason, setVoidReason] = useState('');

    const set = (key: keyof typeof f, value: string) => setF((current) => ({ ...current, [key]: value }));
    const setRow = (index: number, patch: Partial<Deduction>) => setRows((current) => current.map((r, i) => (i === index ? { ...r, ...patch, source: 'typed' } : r)));

    // Shown while editing: gross minus the rows as typed (the server recomputes and checks again on Save).
    const cents = (text: string) => Math.round((parseFloat(text) || 0) * 100);
    const liveDeductions = rows.reduce((sum, r) => sum + cents(r.amount), 0);
    const liveDue = ((cents(f.gross) - liveDeductions) / 100).toFixed(2);

    const visit = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setErrors({});
        },
        onError: (e: Record<string, string>) => setErrors(e),
        onFinish: () => setBusy(false),
    };

    const save = (resuggest = false) =>
        router.put(base, { ...f, deductions: rows.map((r) => ({ kind: r.kind, label: r.label, amount: r.amount })), with_retention: withRetention, resuggest }, visit);

    const firstError = errors.form ?? Object.values(errors)[0];
    const money = (text: string) => formatPhp(text || '0');

    return (
        <>
            <Head title={`DV ${v.number}`} />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href="/dv-finance/vouchers">
                        <ArrowLeft className="size-4" /> Disbursement vouchers
                    </Link>
                </Button>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading title={`DV ${v.number}`} description={`PO ${v.purchase_order.po_number}${v.purchase_order.supplier ? ` · ${v.purchase_order.supplier}` : ''}`} />
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant={v.status.value === 'voided' ? 'destructive' : 'outline'}>{v.status.label}</Badge>
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/payment-reviews/${v.review_id}`}>Payment review #{v.review_id}</Link>
                        </Button>
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/purchase-orders/${v.purchase_order.id}`}>Open the PO</Link>
                        </Button>
                    </div>
                </div>

                {v.provisional && <Notice tone="warning">{PROVISIONAL_NOTE} Tax rows and the accountant are suggestions until Accounting confirms them.</Notice>}
                {v.void && (
                    <Notice tone="danger">
                        Voided{v.void.at ? ` on ${v.void.at}` : ''}
                        {v.void.by ? ` by ${v.void.by}` : ''}. Reason: {v.void.reason}
                    </Notice>
                )}
                {firstError && <Notice tone="danger">{firstError}</Notice>}
                {!editable && v.reasons.edit && v.status.value !== 'voided' && <p className="text-sm text-muted-foreground">{v.reasons.edit}</p>}

                <SectionCard title="Deliveries paid" description="Invoices and IARs come from the deliveries (they are not typed here).">
                    <ul className="space-y-1 text-sm">
                        {v.deliveries.map((d) => (
                            <li key={d.id} className="flex flex-wrap justify-between gap-2">
                                <Link href={`/deliveries/${d.id}`} className="underline-offset-4 hover:underline">
                                    IAR <span className="font-mono">{d.iar_number}</span> · Invoice {d.invoice_no} · {d.date_received}
                                </Link>
                                <span className="tabular-nums">{formatPhp(d.amount)}</span>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-2 text-right text-sm tabular-nums">
                        Deliveries total: {formatPhp(v.deliveries_total)}
                        {!v.gross_matches_deliveries && <span className="ml-2 text-amber-600">differs from the gross amount below</span>}
                    </p>
                </SectionCard>

                <SectionCard title="Voucher" description="Header details of the DV. Edit them while the DV is a draft.">
                    <div className="grid gap-4 md:grid-cols-2">
                        <Field label="DV date" id="dv_date" error={errors.dv_date}>
                            <Input id="dv_date" type="date" disabled={!editable} value={f.dv_date} onChange={(e) => set('dv_date', e.target.value)} />
                        </Field>
                        <Field label="Fund cluster" id="fund_cluster" error={errors.fund_cluster}>
                            <Input id="fund_cluster" disabled={!editable} value={f.fund_cluster} onChange={(e) => set('fund_cluster', e.target.value)} />
                        </Field>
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
                        <Field label="ORS/BURS no." id="ors_burs_no">
                            <Input id="ors_burs_no" disabled={!editable} value={f.ors_burs_no} onChange={(e) => set('ors_burs_no', e.target.value)} />
                        </Field>
                        <Field label="Responsibility center" id="responsibility_center">
                            <Input id="responsibility_center" disabled={!editable} value={f.responsibility_center} onChange={(e) => set('responsibility_center', e.target.value)} />
                        </Field>
                        <Field label="MFO/PAP" id="mfo_pap">
                            <Input id="mfo_pap" disabled={!editable} value={f.mfo_pap} onChange={(e) => set('mfo_pap', e.target.value)} />
                        </Field>
                        <div className="text-sm text-muted-foreground md:col-span-2">
                            PR no. {v.pr_no ?? '—'} · PO no. {v.po_no} · Invoices: {v.invoice_numbers.join(', ') || '—'} · IARs: {v.iar_numbers.join(', ') || '—'}
                        </div>
                        <div className="md:col-span-2">
                            <Field label="Particulars" id="particulars">
                                <textarea id="particulars" className={textareaClass} rows={3} maxLength={2000} disabled={!editable} value={f.particulars} onChange={(e) => set('particulars', e.target.value)} />
                            </Field>
                        </div>
                        <div className="md:col-span-2">
                            <Field label="Remarks" id="remarks">
                                <Input id="remarks" maxLength={500} disabled={!editable} value={f.remarks} onChange={(e) => set('remarks', e.target.value)} />
                            </Field>
                        </div>
                    </div>
                </SectionCard>

                <SectionCard title="Amounts" description="Amount due = gross amount minus the deductions. The rows are suggestions; change any of them.">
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
                            <Input id="gross" inputMode="decimal" disabled={!editable} value={f.gross} onChange={(e) => set('gross', e.target.value)} />
                        </Field>
                    </div>

                    <div className="mt-4 space-y-2">
                        {rows.length === 0 && <p className="text-sm text-muted-foreground">No deductions.</p>}
                        {rows.map((r, i) => (
                            <div key={i} className="flex flex-wrap items-center gap-2">
                                <Input className="min-w-48 flex-1" aria-label="Deduction" disabled={!editable} value={r.label} onChange={(e) => setRow(i, { label: e.target.value })} />
                                <Input className="w-36 tabular-nums" aria-label="Amount" inputMode="decimal" disabled={!editable} value={r.amount} onChange={(e) => setRow(i, { amount: e.target.value })} />
                                <Badge variant="outline">{r.source === 'suggested' ? 'Suggested' : 'Typed'}</Badge>
                                {editable && (
                                    <Button type="button" size="sm" variant="ghost" onClick={() => setRows((current) => current.filter((_, k) => k !== i))}>
                                        Remove
                                    </Button>
                                )}
                                {errors[`deductions.${i}.label`] && <span className="text-sm text-destructive">{errors[`deductions.${i}.label`]}</span>}
                                {errors[`deductions.${i}.amount`] && <span className="text-sm text-destructive">{errors[`deductions.${i}.amount`]}</span>}
                            </div>
                        ))}
                        {errors.deductions && <p className="text-sm text-destructive">{errors.deductions}</p>}
                        {editable && (
                            <div className="flex flex-wrap items-center gap-2 pt-1">
                                <Button type="button" size="sm" variant="outline" onClick={() => setRows((current) => [...current, { kind: 'other', label: '', amount: '0.00', source: 'typed' }])}>
                                    Add a deduction
                                </Button>
                                <label className="flex items-center gap-2 text-sm">
                                    <input type="checkbox" checked={withRetention} onChange={(e) => setWithRetention(e.target.checked)} /> With retention
                                </label>
                                <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => save(true)}>
                                    Re-suggest all rows and save
                                </Button>
                            </div>
                        )}
                    </div>

                    <div className="mt-4 space-y-1 text-sm tabular-nums">
                        <div className="flex justify-between">
                            <span>Gross amount</span>
                            <span>{money(f.gross)}</span>
                        </div>
                        <div className="flex justify-between">
                            <span>Total deductions</span>
                            <span>{editable ? money((liveDeductions / 100).toFixed(2)) : formatPhp(v.deductions_total)}</span>
                        </div>
                        <div className="flex justify-between border-t pt-1 font-semibold">
                            <span>Amount due</span>
                            <span>{editable ? money(liveDue) : formatPhp(v.amount_due)}</span>
                        </div>
                    </div>
                </SectionCard>

                <SectionCard title="Signatories" description="Copied from the rules when the DV is saved (the accountant follows the amount).">
                    <p className="text-sm">C. Certified: {v.accountant.name ?? '—'}{v.accountant.position ? `, ${v.accountant.position}` : ''}</p>
                    <p className="text-sm">D. Approved for payment: {v.approver.name ?? '—'}{v.approver.position ? `, ${v.approver.position}` : ''}</p>
                </SectionCard>

                {editable && (
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" disabled={busy} onClick={() => save(false)}>
                            {busy ? 'Working...' : 'Save'}
                        </Button>
                    </div>
                )}

                {v.transmittals.length > 0 && (
                    <SectionCard title="Transmittals" description="The IAR transmittals this DV is listed on.">
                        <ul className="space-y-1 text-sm">
                            {v.transmittals.map((t) => (
                                <li key={t.id}>
                                    {t.date}
                                    {t.remarks ? ` · ${t.remarks}` : ''}
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}

                {v.can.void && (
                    <SectionCard title="Void this DV" description="For a wrong DV. It stays on record, its number is never used again, and its payment review and deliveries are free again.">
                        {!voiding ? (
                            <Button type="button" size="sm" variant="outline" onClick={() => setVoiding(true)}>
                                Void DV
                            </Button>
                        ) : (
                            <div className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4">
                                <Label htmlFor="void-reason">Reason (required)</Label>
                                <textarea id="void-reason" className={textareaClass} rows={3} maxLength={500} value={voidReason} onChange={(e) => setVoidReason(e.target.value)} />
                                <div className="flex flex-wrap gap-2">
                                    <Button type="button" size="sm" variant="destructive" disabled={busy || voidReason.trim().length < 5} onClick={() => router.post(`${base}/void`, { reason: voidReason.trim() }, visit)}>
                                        {busy ? 'Working...' : 'Void DV'}
                                    </Button>
                                    <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setVoiding(false)}>
                                        Cancel
                                    </Button>
                                </div>
                            </div>
                        )}
                    </SectionCard>
                )}
                {v.reasons.void && !v.can.void && v.status.value !== 'voided' && <p className="text-sm text-muted-foreground">{v.reasons.void}</p>}

                <p className="text-xs text-muted-foreground">
                    Generated by {v.created_by ?? '—'} on {v.created_at}.
                </p>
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
