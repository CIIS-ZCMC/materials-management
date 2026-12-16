import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import {
    fromServer,
    LABEL_CLASS,
    lineLabel,
    REMARK_MAX,
    REMARK_MIN,
    remarkRequiredMessage,
    show,
    toThousandths,
    valueCents,
} from '@/components/deliveries/delivery-amount-live';
import type { ItemSheet } from '@/components/deliveries/delivery-types';
import Heading from '@/components/heading';
import { formatPhp } from '@/components/purchase-orders/po-format';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

// Step 6.1: the PO Reviewer's delivery update. Tick the PO lines that arrived on this IAR, type the quantity delivered for each,
// and save them all at once (one save, all or nothing). The numbers on the right of each line are worked out
// in your browser while you type, so you can see the running total before saving; the server works them out again on save.
//
// Step 6.4: each ticked line shows a label while you type (Exceeds ordered / Fully delivered / Partially delivered), and the page
// checks the value of the delivered items against the typed Amount (the invoice figure). That is a CHECK: the Amount is never
// changed here. Tick "These are all the items on this IAR" when everything on the paper IAR is entered; if the value still
// differs from the Amount beyond the tolerance, a remark is required and you confirm before saving. The server checks it again.
//
// React state (useState) in this page:
//   entries  what is typed for every line: ticked or not, quantity, over-delivery tick and its reason
//   picked   the ids of the lines sent in the last save (the server reports errors by position, "lines.0.quantity")
//   errors   the server's messages, busy: a request is running
//   allLines, remark, confirmOpen   the "all items entered" tick, the remark on the amount, the confirmation dialog
type Props = {
    delivery: { id: number; iar_number: string; date_received: string; purchase_order: { id: number; po_number: string; supplier: string | null } };
    sheet: ItemSheet;
};

type Entry = { selected: boolean; quantity: string; over: boolean; reason: string };

// Step 6.1b: one delivery = one IAR = one quantity per PO line. A line that already has a quantity on this IAR cannot be ticked.
// The server refuses it too, with the same sentence.
const TAKEN_MESSAGE = 'This line already has a quantity on this IAR. Void it and enter it again, or record a new delivery with a new IAR.';

const INPUT = 'w-full rounded-md border bg-background px-3 py-2 text-sm tabular-nums';

// Quantities are compared as whole thousandths, like the server does (so 0.1 + 0.2 is exactly 0.3):
// toThousandths, fromServer, show and valueCents live in delivery-amount-live.ts.

export default function DeliveryItemsCreate({ delivery, sheet }: Props) {
    const [entries, setEntries] = useState<Record<number, Entry>>(() => {
        const initial: Record<number, Entry> = {};

        sheet.lines.forEach((line) => {
            initial[line.po_item_id] = { selected: false, quantity: '', over: false, reason: '' };
        });

        return initial;
    });
    const [picked, setPicked] = useState<number[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [allLines, setAllLines] = useState(false);
    const [remark, setRemark] = useState(sheet.amount.remark ?? '');
    const [confirmOpen, setConfirmOpen] = useState(false);

    // Step 6.1c: every line already has a quantity on this IAR, so nothing can be saved here (the server would refuse it too).
    const allTaken = sheet.lines.length > 0 && sheet.lines.every((line) => line.entered_here !== null);

    const chosen = sheet.lines.filter((line) => entries[line.po_item_id].selected && line.entered_here === null);

    function change(id: number, patch: Partial<Entry>) {
        setEntries((current) => ({ ...current, [id]: { ...current[id], ...patch } }));
    }

    function lineError(id: number, field: string): string | undefined {
        const index = picked.indexOf(id);

        return index < 0 ? undefined : errors[`lines.${index}.${field}`];
    }

    // What one ticked line would be after saving.
    function figures(id: number, ordered: string, delivered: string) {
        const entry = entries[id];
        const now = toThousandths(entry.quantity);
        const before = fromServer(delivered);
        const orderedK = fromServer(ordered);
        const after = before + (now ?? 0);

        return { now, before, orderedK, after, over: now !== null && after > orderedK, undelivered: Math.max(0, orderedK - after) };
    }

    const linesValid = chosen.every((line) => {
        const entry = entries[line.po_item_id];
        const f = figures(line.po_item_id, line.ordered, line.delivered);

        return f.now !== null && (!f.over || (entry.over && entry.reason.trim().length >= 5));
    });

    // Step 6.4: value of the delivery = rows already active on this IAR + the lines being typed (same rounding as the server).
    const typedCents = sheet.amount.typed_cents;
    const enteredCents = sheet.amount.entered_value_cents;
    const typingCents = chosen.reduce((sum, line) => {
        const now = figures(line.po_item_id, line.ordered, line.delivered).now;

        return now === null ? sum : sum + valueCents(now, line.unit_price_cents);
    }, 0);
    const hasValue = enteredCents !== null || chosen.some((line) => figures(line.po_item_id, line.ordered, line.delivered).now !== null);
    const liveValue = (enteredCents ?? 0) + typingCents;
    const difference = typedCents - liveValue;
    const beyond = hasValue && Math.abs(difference) > sheet.amount.tolerance_cents;
    const remarkRequired = allLines && beyond;
    const remarkText = remark.trim();
    const remarkOk = remarkText.length >= REMARK_MIN && remarkText.length <= REMARK_MAX;
    // No new line, but the lines entered earlier still differ from the invoice amount: a remark alone can be saved.
    const remarkOnly = chosen.length === 0 && allLines && enteredCents !== null && beyond;

    const canSave = !busy && (chosen.length > 0 || remarkOnly) && linesValid && (!remarkRequired || remarkOk);

    // Asks for the confirmation first when a remark is going to be saved; otherwise saves at once.
    function save() {
        if (remarkRequired) {
            setConfirmOpen(true);

            return;
        }

        send();
    }

    function send() {
        const ids = chosen.map((line) => line.po_item_id);

        setConfirmOpen(false);
        setPicked(ids);

        router.post(
            `/deliveries/${delivery.id}/items`,
            {
                all_lines_entered: allLines,
                amount_remark: remarkRequired ? remarkText : '',
                lines: chosen.map((line) => {
                    const entry = entries[line.po_item_id];
                    const f = figures(line.po_item_id, line.ordered, line.delivered);

                    return {
                        po_item_id: line.po_item_id,
                        quantity: entry.quantity.trim(),
                        over_delivery: f.over && entry.over,
                        over_delivery_reason: f.over && entry.over ? entry.reason.trim() : '',
                    };
                }),
            },
            {
                preserveScroll: true,
                onStart: () => {
                    setBusy(true);
                    setErrors({});
                },
                onError: (serverErrors: Record<string, string>) => setErrors(serverErrors),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <>
            <Head title={`Delivered items, IAR ${delivery.iar_number}`} />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href={`/deliveries/${delivery.id}`}>
                        <ArrowLeft className="size-4" /> Back to delivery {delivery.iar_number}
                    </Link>
                </Button>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title="Update delivered items"
                        description={`IAR ${delivery.iar_number} · PO ${delivery.purchase_order.po_number}${delivery.purchase_order.supplier ? ` · ${delivery.purchase_order.supplier}` : ''}`}
                    />
                    <Badge variant="secondary">PO progress: {sheet.progress.label}</Badge>
                </div>

                <p className="text-sm text-muted-foreground">
                    Tick each PO line that arrived on this IAR and type the quantity delivered. Quantities may have up to 3 decimals (for example 2.5). A quantity above what was ordered
                    needs the over-delivery tick and a reason. If one line cannot be saved, none of them is.
                </p>

                <div className="rounded-md border bg-muted/40 px-3 py-2 text-sm">
                    <p>
                        Delivery date: <span className="font-medium tabular-nums">{sheet.date_received}</span> (the date received on IAR {delivery.iar_number}).
                    </p>
                    <p className="mt-1 text-muted-foreground">
                        One IAR = one delivery = one quantity per PO line. If more of a line arrives later with a new IAR, record a new delivery from the PO page.
                    </p>
                </div>

                {allTaken && (
                    <div className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
                        <p className="font-medium">Every PO line already has a quantity on this IAR, so there are no lines to save here.</p>
                        <p className="mt-1 text-muted-foreground">
                            To correct a quantity, go back, void it and enter it again. For more items, record a new delivery with a new IAR. You can still add a remark on the
                            amount below.
                        </p>
                    </div>
                )}

                {(errors.form || errors.lines) && <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm">{errors.form ?? errors.lines}</p>}

                {sheet.lines.length === 0 && <p className="text-sm text-muted-foreground">This PO has no lines.</p>}

                <div className="space-y-3">
                    {sheet.lines.map((line) => {
                        const entry = entries[line.po_item_id];
                        const f = figures(line.po_item_id, line.ordered, line.delivered);
                        const checkboxId = `item-line-${line.po_item_id}`;
                        const taken = line.entered_here !== null;

                        return (
                            <div key={line.po_item_id} className={`space-y-3 rounded-md border p-3 ${taken ? 'bg-muted/40' : entry.selected ? 'border-primary/50' : ''}`}>
                                <div className="flex items-start gap-3">
                                    <input
                                        id={checkboxId}
                                        type="checkbox"
                                        className="mt-1 size-4"
                                        checked={entry.selected && !taken}
                                        disabled={taken}
                                        onChange={(e) => change(line.po_item_id, { selected: e.target.checked })}
                                    />
                                    <label htmlFor={checkboxId} className="min-w-0 cursor-pointer">
                                        <span className="block font-medium break-words">{line.description}</span>
                                        {line.unit && <span className="block text-xs text-muted-foreground">Unit: {line.unit}</span>}
                                    </label>
                                    {entry.selected && !taken && f.now !== null && (
                                        <Badge variant="outline" className={`ml-auto shrink-0 ${LABEL_CLASS[lineLabel(f.orderedK, f.after).tone]}`}>
                                            {lineLabel(f.orderedK, f.after).text}
                                        </Badge>
                                    )}
                                </div>

                                {taken && (
                                    <p className="text-sm">
                                        <span className="font-medium">Already entered on this IAR: {line.entered_here}.</span>{' '}
                                        <span className="text-muted-foreground">{TAKEN_MESSAGE}</span>
                                    </p>
                                )}

                                <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-5">
                                    <div>
                                        <dt className="text-xs text-muted-foreground">Ordered</dt>
                                        <dd className="font-medium tabular-nums">{line.ordered}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-muted-foreground">Delivered before</dt>
                                        <dd className="font-medium tabular-nums">{line.delivered}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-muted-foreground">Delivered now</dt>
                                        <dd className="font-medium tabular-nums">{entry.selected && !taken && f.now !== null ? show(f.now) : '—'}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-muted-foreground">Running total delivered</dt>
                                        <dd className="font-medium tabular-nums">{entry.selected && !taken && f.now !== null ? show(f.after) : line.delivered}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-muted-foreground">Total undelivered</dt>
                                        <dd className="font-medium tabular-nums">{entry.selected && !taken && f.now !== null ? show(f.undelivered) : line.undelivered}</dd>
                                    </div>
                                </dl>

                                {entry.selected && !taken && (
                                    <div className="space-y-3">
                                        <div className="grid gap-3 sm:max-w-sm">
                                            <div className="space-y-1.5">
                                                <Label htmlFor={`${checkboxId}-quantity`}>Quantity delivered on this IAR</Label>
                                                <input
                                                    id={`${checkboxId}-quantity`}
                                                    type="text"
                                                    inputMode="decimal"
                                                    className={INPUT}
                                                    value={entry.quantity}
                                                    onChange={(e) => change(line.po_item_id, { quantity: e.target.value })}
                                                    placeholder="for example 500 or 2.5"
                                                />
                                                {lineError(line.po_item_id, 'quantity') && <p className="text-sm text-destructive">{lineError(line.po_item_id, 'quantity')}</p>}
                                                {!lineError(line.po_item_id, 'quantity') && entry.quantity.trim() !== '' && f.now === null && (
                                                    <p className="text-sm text-destructive">Use digits with up to 3 decimals, more than zero.</p>
                                                )}
                                            </div>
                                        </div>

                                        {lineError(line.po_item_id, 'po_item_id') && <p className="text-sm text-destructive">{lineError(line.po_item_id, 'po_item_id')}</p>}

                                        {f.over && (
                                            <div className="space-y-2 rounded-md border border-amber-500/40 bg-amber-500/10 p-3">
                                                <p className="text-sm font-medium">This is {show(f.after - f.orderedK)} more than ordered.</p>
                                                <label className="flex items-center gap-2 text-sm">
                                                    <input
                                                        type="checkbox"
                                                        className="size-4"
                                                        checked={entry.over}
                                                        onChange={(e) => change(line.po_item_id, { over: e.target.checked })}
                                                    />
                                                    Over-delivery (record it anyway)
                                                </label>
                                                {entry.over && (
                                                    <div className="space-y-1.5">
                                                        <Label htmlFor={`${checkboxId}-reason`}>Reason for the over-delivery (5 to 500 characters)</Label>
                                                        <textarea
                                                            id={`${checkboxId}-reason`}
                                                            value={entry.reason}
                                                            onChange={(e) => change(line.po_item_id, { reason: e.target.value })}
                                                            maxLength={500}
                                                            rows={2}
                                                            className="w-full rounded-md border bg-background px-3 py-2 text-sm"
                                                        />
                                                        {lineError(line.po_item_id, 'over_delivery_reason') && (
                                                            <p className="text-sm text-destructive">{lineError(line.po_item_id, 'over_delivery_reason')}</p>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>

                <div className="space-y-3 rounded-md border p-3">
                    <p className="text-sm font-medium">Check against the invoice amount</p>

                    <dl className="grid grid-cols-1 gap-x-4 gap-y-2 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-xs text-muted-foreground">Invoice amount (typed)</dt>
                            <dd className="font-medium tabular-nums">{formatPhp(typedCents / 100)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Value of the delivered items</dt>
                            <dd className="font-medium tabular-nums">{hasValue ? formatPhp(liveValue / 100) : '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Difference</dt>
                            <dd className="font-medium tabular-nums">
                                {hasValue ? `${formatPhp(Math.abs(difference) / 100)}${difference > 0 ? ' (invoice higher)' : difference < 0 ? ' (invoice lower)' : ''}` : '—'}
                            </dd>
                        </div>
                    </dl>

                    {!hasValue && <p className="text-sm text-muted-foreground">Tick a line and type a quantity to see the value.</p>}
                    {hasValue && !beyond && (
                        <p className="text-sm text-muted-foreground">Matches the invoice amount{difference !== 0 ? ' (within the allowed difference)' : ''}.</p>
                    )}
                    {hasValue && beyond && !allLines && (
                        <p className="text-sm text-amber-700 dark:text-amber-400">
                            The value differs from the invoice amount. Items may still be missing, so this is only a warning.
                        </p>
                    )}

                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" className="size-4" checked={allLines} onChange={(e) => setAllLines(e.target.checked)} />
                        These are all the items on this IAR
                    </label>
                    <p className="text-xs text-muted-foreground">
                        Tick this when every item on the paper IAR has been entered. If the value still differs from the invoice amount, you must write a remark.
                    </p>

                    {remarkRequired && (
                        <div className="space-y-1.5 rounded-md border border-amber-500/40 bg-amber-500/10 p-3">
                            <p className="text-sm font-medium">{remarkRequiredMessage(typedCents, liveValue)}</p>
                            <Label htmlFor="amount-remark">Remark on the amount ({REMARK_MIN} to {REMARK_MAX} characters)</Label>
                            <textarea
                                id="amount-remark"
                                value={remark}
                                onChange={(e) => setRemark(e.target.value)}
                                maxLength={REMARK_MAX}
                                rows={3}
                                className="w-full rounded-md border bg-background px-3 py-2 text-sm"
                            />
                            {errors.amount_remark && <p className="text-sm text-destructive">{errors.amount_remark}</p>}
                        </div>
                    )}
                    {allLines && hasValue && !beyond && sheet.amount.remark && (
                        <p className="text-sm text-muted-foreground">The remark stored now will be cleared, because the value matches the invoice amount.</p>
                    )}
                </div>

                <ConfirmDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    title="Save with a different amount?"
                    description={`The delivered value differs from the invoice amount by ${formatPhp(Math.abs(difference) / 100)}. Save with this remark? "${remarkText}"`}
                    confirmLabel="Save with remark"
                    processing={busy}
                    onConfirm={send}
                />

                <div className="flex flex-wrap items-center gap-2">
                    <Button type="button" disabled={!canSave} onClick={save}>
                        {busy ? 'Saving...' : chosen.length === 0 && remarkOnly ? 'Save remark' : chosen.length > 1 ? `Save ${chosen.length} lines` : 'Save'}
                    </Button>
                    <Button asChild type="button" variant="ghost">
                        <Link href={`/deliveries/${delivery.id}`}>Cancel</Link>
                    </Button>
                </div>
            </div>
        </>
    );
}

DeliveryItemsCreate.layout = {
    breadcrumbs: [
        { title: 'Deliveries', href: '/deliveries' },
        { title: 'Delivered items', href: '#' },
    ],
};