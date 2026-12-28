import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import { PaymentStateBadge, PROVISIONAL_NOTE } from '@/components/payment-reviews/payment-shared';
import type { PaymentState } from '@/components/payment-reviews/payment-shared';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { Notice, SectionCard } from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isFutureDate, todayLocal } from '@/lib/dates';

// Step 7.2: "Generate DV" for a ready payment review. The server works out the amounts (DvAmountRule); this page only asks for the
// choices and shows a PREVIEW of the suggested deductions. Nothing is saved until "Generate DV". In plain terms for React: `useState`
// holds what is typed in each box, and `useEffect` asks the server for a new preview whenever the tax type, supply type or retention changes.
type Option = { value: string; label: string; retention_default?: boolean };

type Props = {
    review: { id: number; state: PaymentState };
    purchase_order: { id: number; po_number: string; supplier: string | null };
    deliveries: { id: number; iar_number: string; invoice_no: string; amount: string; date_received: string; fund_cluster: string }[];
    gross: string;
    defaults: { dv_date: string; dv_number: string; fund_cluster: string };
    options: { tax_types: Option[]; supply_types: Option[]; number_example: string };
    provisional: boolean;
};

type Preview = { deductions: { kind: string; label: string; amount: string }[]; amount_due: string; accountant: { name: string | null; position: string | null } };

const selectClass = 'border-input h-9 w-full rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function DvCreate({ review, purchase_order: po, deliveries, gross, defaults, options, provisional }: Props) {
    const [taxType, setTaxType] = useState('');
    const [supplyType, setSupplyType] = useState('');
    const [withRetention, setWithRetention] = useState(false);
    const [dvNumber, setDvNumber] = useState(defaults.dv_number);
    const [dvDate, setDvDate] = useState(defaults.dv_date);
    const [fundCluster, setFundCluster] = useState(defaults.fund_cluster);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    function chooseSupply(value: string) {
        setSupplyType(value);
        setWithRetention(options.supply_types.find((s) => s.value === value)?.retention_default ?? false);
    }

    useEffect(() => {
        if (!taxType || !supplyType) {
            setPreview(null);

            return;
        }

        const query = new URLSearchParams({ gross, tax_type: taxType, supply_type: supplyType, with_retention: withRetention ? '1' : '0' });
        let cancelled = false;

        fetch(`/dv-finance/preview?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : null))
            .then((data) => !cancelled && setPreview(data));

        return () => {
            cancelled = true;
        };
    }, [gross, taxType, supplyType, withRetention]);

    function submit() {
        router.post(
            `/payment-reviews/${review.id}/dv`,
            { tax_type: taxType, supply_type: supplyType, with_retention: withRetention, dv_number: dvNumber, dv_date: dvDate, fund_cluster: fundCluster },
            {
                onStart: () => {
                    setBusy(true);
                    setErrors({});
                },
                onError: (e: Record<string, string>) => setErrors(e),
                onFinish: () => setBusy(false),
            },
        );
    }

    const firstError = errors.form ?? Object.values(errors)[0];
    // Worked out again on every keystroke, so the message shows while typing and goes away once the date is fixed.
    const dvDateError = isFutureDate(dvDate) ? 'The DV date cannot be in the future.' : errors.dv_date;

    return (
        <>
            <Head title={`Generate DV for PO ${po.po_number}`} />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href={`/payment-reviews/${review.id}`}>
                        <ArrowLeft className="size-4" /> Payment review #{review.id}
                    </Link>
                </Button>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading title="Generate DV" description={`PO ${po.po_number}${po.supplier ? ` · ${po.supplier}` : ''}`} />
                    <PaymentStateBadge state={review.state} />
                </div>

                {provisional && <Notice tone="warning">{PROVISIONAL_NOTE} The tax rates and the accountant rule are suggestions: check each one on the DV.</Notice>}
                {firstError && <Notice tone="danger">{firstError}</Notice>}

                <SectionCard title="What the DV pays" description="The deliveries of this review. The gross amount is the total of their typed Amounts.">
                    <ul className="space-y-1 text-sm">
                        {deliveries.map((d) => (
                            <li key={d.id} className="flex flex-wrap justify-between gap-2">
                                <span>
                                    IAR <span className="font-mono">{d.iar_number}</span> · Invoice {d.invoice_no} · {d.date_received}
                                </span>
                                <span className="tabular-nums">{formatPhp(d.amount)}</span>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-2 text-right text-sm font-semibold tabular-nums">Gross: {formatPhp(gross)}</p>
                </SectionCard>

                <SectionCard title="Choices" description="The tax type and the type of supplies decide the suggested deductions. You can change every row on the DV afterwards.">
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="tax-type">Tax type of the supplier</Label>
                            <select id="tax-type" className={selectClass} value={taxType} onChange={(e) => setTaxType(e.target.value)}>
                                <option value="">Choose…</option>
                                {options.tax_types.map((o) => (
                                    <option key={o.value} value={o.value}>
                                        {o.label}
                                    </option>
                                ))}
                            </select>
                            {errors.tax_type && <p className="text-sm text-destructive">{errors.tax_type}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="supply-type">Type of supplies</Label>
                            <select id="supply-type" className={selectClass} value={supplyType} onChange={(e) => chooseSupply(e.target.value)}>
                                <option value="">Choose…</option>
                                {options.supply_types.map((o) => (
                                    <option key={o.value} value={o.value}>
                                        {o.label}
                                    </option>
                                ))}
                            </select>
                            {errors.supply_type && <p className="text-sm text-destructive">{errors.supply_type}</p>}
                        </div>
                        <label className="flex items-center gap-2 text-sm md:col-span-2">
                            <input type="checkbox" checked={withRetention} onChange={(e) => setWithRetention(e.target.checked)} />
                            With retention (starts ticked for equipment types)
                        </label>
                        <div className="space-y-2">
                            <Label htmlFor="dv-number">DV number</Label>
                            <Input id="dv-number" className="font-mono" value={dvNumber} onChange={(e) => setDvNumber(e.target.value)} />
                            <p className="text-xs text-muted-foreground">The next free number, like {options.number_example}. You may type another; a used or voided number is refused.</p>
                            {errors.dv_number && <p className="text-sm text-destructive">{errors.dv_number}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="dv-date">DV date</Label>
                            <Input id="dv-date" type="date" max={todayLocal()} aria-invalid={!!dvDateError} value={dvDate} onChange={(e) => setDvDate(e.target.value)} />
                            {dvDateError && <p className="text-sm text-destructive">{dvDateError}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="fund-cluster">Fund cluster</Label>
                            <Input id="fund-cluster" value={fundCluster} onChange={(e) => setFundCluster(e.target.value)} />
                        </div>
                    </div>
                </SectionCard>

                <SectionCard title="Preview" description="Suggested deductions. Nothing is saved yet.">
                    {!preview ? (
                        <p className="text-sm text-muted-foreground">Choose the tax type and the type of supplies to see the deductions.</p>
                    ) : (
                        <div className="space-y-1 text-sm tabular-nums">
                            <div className="flex justify-between">
                                <span>Gross amount</span>
                                <span>{formatPhp(gross)}</span>
                            </div>
                            {preview.deductions.length === 0 && <p className="text-muted-foreground">No deductions are suggested.</p>}
                            {preview.deductions.map((d, i) => (
                                <div key={i} className="flex justify-between">
                                    <span>Less: {d.label}</span>
                                    <span>{formatPhp(d.amount)}</span>
                                </div>
                            ))}
                            <div className="flex justify-between border-t pt-1 font-semibold">
                                <span>Amount due</span>
                                <span>{formatPhp(preview.amount_due)}</span>
                            </div>
                            <p className="pt-1 text-xs text-muted-foreground">C. Certified: {preview.accountant.name ?? '—'}{preview.accountant.position ? `, ${preview.accountant.position}` : ''}</p>
                        </div>
                    )}
                </SectionCard>

                <div className="flex flex-wrap gap-2">
                    <Button type="button" disabled={busy || !taxType || !supplyType || !dvNumber.trim() || isFutureDate(dvDate)} onClick={submit}>
                        {busy ? 'Working...' : 'Generate DV'}
                    </Button>
                    <Button asChild variant="outline">
                        <Link href={`/payment-reviews/${review.id}`}>Cancel</Link>
                    </Button>
                </div>
            </div>
        </>
    );
}
