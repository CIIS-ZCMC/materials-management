import { fromServer, LABEL_CLASS, lineLabel, toThousandths, valueCents } from '@/components/deliveries/delivery-amount-live';
import InputError from '@/components/input-error';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

export type NewDeliveryItems = {
    tolerance_cents: number;
    lines: { po_item_id: number; description: string; unit: string | null; ordered: string; delivered: string; undelivered: string; unit_price_cents: number }[];
};
export type LineEntry = { quantity: string; over_delivery: boolean; over_delivery_reason: string };

type Props = {
    items: NewDeliveryItems;
    entries: Record<number, LineEntry>;
    amount: string;
    allEntered: boolean;
    remark: string;
    /** PO line ids in the order they were sent, so "lines.1.quantity" finds its row again. */
    sentIds: number[];
    errors: Record<string, string | undefined>;
    onEntries: (entries: Record<number, LineEntry>) => void;
    onAllEntered: (value: boolean) => void;
    onRemark: (value: string) => void;
};

const blank: LineEntry = { quantity: '', over_delivery: false, over_delivery_reason: '' };

// The quantities on "Record delivery". Optional: they can still be entered later on the delivery page. The server checks everything again.
export default function DeliveryLinesFields({ items, entries, amount, allEntered, remark, sentIds, errors, onEntries, onAllEntered, onRemark }: Props) {
    const set = (id: number, change: Partial<LineEntry>) => onEntries({ ...entries, [id]: { ...blank, ...entries[id], ...change } });
    const error = (id: number, field: string) => (sentIds.includes(id) ? errors[`lines.${sentIds.indexOf(id)}.${field}`] : undefined);

    let total = 0;

    for (const line of items.lines) {
        total += valueCents(toThousandths(entries[line.po_item_id]?.quantity ?? '') ?? 0, line.unit_price_cents);
    }

    const amountCents = Math.round(Number(amount.replace(/[,\s₱]|^PHP/gi, '')) * 100) || 0;
    const difference = total - amountCents;
    const matches = Math.abs(difference) <= items.tolerance_cents;

    const fillRemaining = () =>
        onEntries(
            Object.fromEntries(
                items.lines.filter((l) => fromServer(l.undelivered) > 0).map((l) => [l.po_item_id, { ...blank, quantity: l.undelivered }]),
            ),
        );

    return (
        <fieldset className="space-y-3 rounded-lg border p-4">
            <legend className="px-1 text-sm font-semibold">Delivered items (optional)</legend>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm text-muted-foreground">Enter what arrived on this IAR. Leave a line blank if none of it came.</p>
                <Button type="button" variant="outline" size="sm" onClick={fillRemaining}>
                    Fill all remaining
                </Button>
            </div>
            <InputError message={errors.lines} />

            {items.lines.map((line) => {
                const entry = entries[line.po_item_id] ?? blank;
                const ordered = fromServer(line.ordered);
                const after = fromServer(line.delivered) + (toThousandths(entry.quantity) ?? 0);
                const label = lineLabel(ordered, after);

                return (
                    <div key={line.po_item_id} className="space-y-2 rounded-md border p-3">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0 flex-1 basis-56">
                                <p className="text-sm font-medium break-words">{line.description}</p>
                                <p className="text-xs text-muted-foreground">
                                    Ordered {line.ordered} {line.unit} · delivered before {line.delivered} · {formatPhp(line.unit_price_cents / 100)} each
                                </p>
                                <span className={`mt-1 inline-block rounded-full border px-2 py-0.5 text-xs ${LABEL_CLASS[label.tone]}`}>{label.text}</span>
                            </div>
                            <Input
                                className="w-32 text-right tabular-nums"
                                inputMode="decimal"
                                aria-label={`Quantity delivered: ${line.description}`}
                                placeholder="Qty"
                                value={entry.quantity}
                                onChange={(e) => set(line.po_item_id, { quantity: e.target.value })}
                            />
                        </div>
                        <InputError message={error(line.po_item_id, 'quantity') ?? error(line.po_item_id, 'po_item_id')} />
                        {after > ordered && toThousandths(entry.quantity) !== null && (
                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                <label className="flex items-center gap-2">
                                    <input type="checkbox" checked={entry.over_delivery} onChange={(e) => set(line.po_item_id, { over_delivery: e.target.checked })} />
                                    Record as over-delivery
                                </label>
                                <Input
                                    className="min-w-0 flex-1 basis-56"
                                    placeholder="Reason for the over-delivery"
                                    value={entry.over_delivery_reason}
                                    onChange={(e) => set(line.po_item_id, { over_delivery_reason: e.target.value })}
                                />
                                <InputError message={error(line.po_item_id, 'over_delivery_reason')} />
                            </div>
                        )}
                    </div>
                );
            })}

            {total > 0 && (
                <p
                    role="status"
                    className={`rounded-md border px-3 py-2 text-sm font-medium ${matches ? 'border-green-600 bg-green-500/10' : 'border-amber-500 bg-amber-500/10'}`}
                >
                    Items entered: {formatPhp(total / 100)}.{' '}
                    {amountCents === 0
                        ? 'Type the invoice amount to compare.'
                        : matches
                          ? 'Matches the invoice amount.'
                          : `${difference > 0 ? 'Exceeds' : 'Short of'} the invoice amount by ${formatPhp(Math.abs(difference) / 100)}.`}
                </p>
            )}

            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={allEntered} onChange={(e) => onAllEntered(e.target.checked)} />
                These are all the items of this IAR
            </label>
            {allEntered && amountCents > 0 && !matches && (
                <div className="space-y-1">
                    <Input aria-label="Remark on the amount" placeholder="Remark: why the amount differs (5 to 500 characters)" maxLength={500} value={remark} onChange={(e) => onRemark(e.target.value)} />
                </div>
            )}
            <InputError message={errors.amount_remark} />
        </fieldset>
    );
}
