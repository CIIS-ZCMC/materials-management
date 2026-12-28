import { router } from '@inertiajs/react';
import { Banknote, CheckCircle2, FileText, FileUp, Image, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { brandButton } from '@/components/dv-finance/record-header';
import { PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import { Notice, SectionCard } from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isFutureDate, todayLocal } from '@/lib/dates';

// Step 7.3a: handover, Finance receipt, payment and return, on the DV page. The server decides every button (DvRule and the Policy);
// this card only shows what it is told. Nothing here changes a status by itself: each button posts to its own route.
export type FinanceData = {
    handovers: { id: number; handed_at: string; received_by_name: string; remarks: string | null; recorded_by: string | null; proof: { kind: string | null; name: string | null; url: string } | null }[];
    received: { at: string; by: string | null } | null;
    payment: { at: string; by: string | null; check_ada_no: string | null; payment_date: string | null; bank_name_account: string | null; or_no: string | null; or_date: string | null; jev_no: string | null } | null;
    returned: { at: string; by: string | null; reason: string | null } | null;
    required: string[];
    photo_enabled: boolean;
};

type Props = {
    id: number;
    status: string;
    can: Record<string, boolean>;
    reasons: Record<string, string | null>;
    finance: FinanceData;
};

const textareaClass = 'w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

function nowLocal(): string {
    const d = new Date();
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());

    return d.toISOString().slice(0, 16);
}

function Err({ text }: { text?: string }) {
    return text ? <p className="mt-1 text-xs text-destructive">{text}</p> : null;
}

export default function FinanceCard({ id, can, reasons, status, finance }: Props) {
    const base = `/dv-finance/vouchers/${id}`;
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [handover, setHandover] = useState({ handed_at: nowLocal(), received_by_name: '', remarks: '', proof_kind: 'scan' });
    const [proof, setProof] = useState<File | null>(null);
    const [pay, setPay] = useState({ check_ada_no: '', payment_date: '', bank_name_account: '', or_no: '', or_date: '', jev_no: '' });
    const [reason, setReason] = useState('');

    const visit = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setErrors({});
        },
        onFinish: () => setBusy(false),
        onError: (e: Record<string, string>) => setErrors(e),
    };
    const futureDate = {
        payment_date: isFutureDate(pay.payment_date) ? 'The date of payment cannot be in the future.' : '',
        or_date: isFutureDate(pay.or_date) ? 'The OR date cannot be in the future.' : '',
    } as Record<string, string>;
    const hasFutureDate = !!(futureDate.payment_date || futureDate.or_date);
    const req = (key: string) => finance.required.includes(key);
    const star = (key: string) => (req(key) ? ' *' : '');

    // Only the five Finance-step buttons count: a draft DV that can merely be edited has nothing to show here.
    const mine = ['handover', 'receive', 'disburse', 'return', 'reopen'].some((key) => can[key]);
    const nothingToShow = finance.handovers.length === 0 && !finance.received && !finance.payment && !finance.returned && !mine;

    if (nothingToShow) {
        return null;
    }

    return (
        <SectionCard title="Finance" description="Handover to Finance, receipt, payment or return.">
            <div className="space-y-4 text-sm">
                <Notice tone="warning">{PROVISIONAL_NOTE}</Notice>
                {errors.form && <p className="text-xs text-destructive">{errors.form}</p>}

                {finance.returned && (
                    <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3">
                        <p className="font-medium">Returned by Finance {finance.returned.at}</p>
                        <p className="mt-1 text-muted-foreground">{finance.returned.reason}</p>
                        {finance.returned.by && <p className="mt-1 text-xs text-muted-foreground">By {finance.returned.by}</p>}
                    </div>
                )}
                {can.reopen && (
                    <Button type="button" className={brandButton} disabled={busy} onClick={() => router.post(`${base}/reopen`, {}, visit)}>
                        <Undo2 className="size-4" /> Reopen as draft to fix it
                    </Button>
                )}
                {!can.reopen && reasons.reopen && status === 'returned' && <p className="text-xs text-muted-foreground">{reasons.reopen}</p>}

                {finance.handovers.length > 0 && (
                    <div>
                        <p className="mb-1 font-medium">Handovers</p>
                        <ul className="space-y-2">
                            {finance.handovers.map((h) => (
                                <li key={h.id} className="rounded-lg bg-muted/50 p-2">
                                    <p>
                                        {h.handed_at} · received by <span className="font-medium">{h.received_by_name}</span>
                                    </p>
                                    {h.remarks && <p className="text-muted-foreground">{h.remarks}</p>}
                                    <p className="text-xs text-muted-foreground">Recorded by {h.recorded_by ?? 'unknown'}</p>
                                    {h.proof && (
                                        <Button asChild size="sm" variant="outline" className="mt-2">
                                            <a href={h.proof.url} target="_blank" rel="noreferrer">
                                                {h.proof.kind === 'photo' ? <Image className="size-4" /> : <FileText className="size-4" />}
                                                {h.proof.kind === 'photo' ? 'View photo' : 'View signed copy'}
                                            </a>
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {can.handover && (
                    <div className="space-y-2 rounded-lg border p-3">
                        <p className="flex items-center gap-2 font-medium">
                            <FileUp className="size-4" /> Record the handover
                        </p>
                        <div>
                            <Label htmlFor="handed_at">Date and time</Label>
                            <Input id="handed_at" type="datetime-local" max={nowLocal()} value={handover.handed_at} onChange={(e) => setHandover({ ...handover, handed_at: e.target.value })} />
                            <Err text={errors.handed_at} />
                        </div>
                        <div>
                            <Label htmlFor="received_by_name">Received at Finance by</Label>
                            <Input id="received_by_name" maxLength={150} value={handover.received_by_name} onChange={(e) => setHandover({ ...handover, received_by_name: e.target.value })} />
                            <Err text={errors.received_by_name} />
                        </div>
                        <div>
                            <Label htmlFor="handover_remarks">Remarks (optional)</Label>
                            <Input id="handover_remarks" maxLength={500} value={handover.remarks} onChange={(e) => setHandover({ ...handover, remarks: e.target.value })} />
                        </div>
                        <div>
                            <Label htmlFor="proof">Proof (optional): signed copy{finance.photo_enabled ? ' or photo' : ''}</Label>
                            {finance.photo_enabled && (
                                <select className="mb-1 w-full rounded-md border bg-background px-2 py-1 text-sm" value={handover.proof_kind} onChange={(e) => setHandover({ ...handover, proof_kind: e.target.value })}>
                                    <option value="scan">Scan of the signed copy</option>
                                    <option value="photo">Photo</option>
                                </select>
                            )}
                            <Input id="proof" type="file" accept=".pdf,.jpg,.jpeg,.png" capture={finance.photo_enabled && handover.proof_kind === 'photo' ? 'environment' : undefined} onChange={(e) => setProof(e.target.files?.[0] ?? null)} />
                            <Err text={errors.proof} />
                        </div>
                        <Button
                            type="button"
                            className={brandButton}
                            disabled={busy || handover.received_by_name.trim().length < 2}
                            onClick={() => router.post(`${base}/handover`, { ...handover, ...(proof ? { proof } : {}) }, { ...visit, forceFormData: true, onSuccess: () => { setProof(null); setHandover({ ...handover, received_by_name: '', remarks: '' }); } })}
                        >
                            {busy ? 'Saving...' : 'Record handover'}
                        </Button>
                    </div>
                )}

                {finance.received && (
                    <p className="flex items-center gap-2">
                        <CheckCircle2 className="size-4 text-[#0f8a3e]" /> Received by Finance {finance.received.at}
                        {finance.received.by ? ` (${finance.received.by})` : ''}
                    </p>
                )}
                {can.receive && (
                    <Button type="button" className={brandButton} disabled={busy} onClick={() => router.post(`${base}/receive`, {}, visit)}>
                        <CheckCircle2 className="size-4" /> Confirm receipt
                    </Button>
                )}

                {can.disburse && (
                    <div className="space-y-2 rounded-lg border p-3">
                        <p className="flex items-center gap-2 font-medium">
                            <Banknote className="size-4" /> Mark payment disbursed
                        </p>
                        {(
                            [
                                ['check_ada_no', 'Check / ADA No.', 'text'],
                                ['payment_date', 'Date of payment', 'date'],
                                ['bank_name_account', 'Bank name and account number', 'text'],
                                ['or_no', 'Official Receipt No.', 'text'],
                                ['or_date', 'OR date', 'date'],
                                ['jev_no', 'JEV No.', 'text'],
                            ] as const
                        ).map(([key, label, type]) => (
                            <div key={key}>
                                <Label htmlFor={key}>
                                    {label}
                                    {star(key)}
                                </Label>
                                <Input id={key} type={type} max={type === 'date' ? todayLocal() : undefined} maxLength={255} aria-invalid={!!futureDate[key]} value={pay[key]} onChange={(e) => setPay({ ...pay, [key]: e.target.value })} />
                                <Err text={futureDate[key] || errors[key]} />
                            </div>
                        ))}
                        <Button type="button" className={brandButton} disabled={busy || hasFutureDate} onClick={() => router.post(`${base}/disburse`, pay, visit)}>
                            {busy ? 'Saving...' : 'Mark payment disbursed'}
                        </Button>
                    </div>
                )}

                {finance.payment && (
                    <div className="rounded-lg bg-muted/50 p-3">
                        <p className="font-medium">Payment disbursed {finance.payment.at}</p>
                        <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                            {[
                                ['Check / ADA No.', finance.payment.check_ada_no],
                                ['Date of payment', finance.payment.payment_date],
                                ['Bank and account', finance.payment.bank_name_account],
                                ['OR No.', finance.payment.or_no],
                                ['OR date', finance.payment.or_date],
                                ['JEV No.', finance.payment.jev_no],
                            ].map(([k, v]) => (
                                <div key={k as string} className="contents">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd>{v ?? '-'}</dd>
                                </div>
                            ))}
                        </dl>
                        {finance.payment.by && <p className="mt-1 text-xs text-muted-foreground">By {finance.payment.by}</p>}
                    </div>
                )}

                {can.return && (
                    <div className="space-y-2 rounded-lg border border-amber-500/40 p-3">
                        <p className="font-medium">Return to the DV Processor</p>
                        <textarea className={textareaClass} rows={3} maxLength={500} placeholder="What needs to be fixed (5 to 500 characters)" value={reason} onChange={(e) => setReason(e.target.value)} />
                        <Err text={errors.reason} />
                        <Button type="button" variant="destructive" disabled={busy || reason.trim().length < 5} onClick={() => router.post(`${base}/return`, { reason: reason.trim() }, visit)}>
                            {busy ? 'Working...' : 'Return DV'}
                        </Button>
                    </div>
                )}
            </div>
        </SectionCard>
    );
}