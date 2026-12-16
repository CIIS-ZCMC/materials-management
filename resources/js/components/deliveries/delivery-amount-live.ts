import { formatPhp } from '@/components/purchase-orders/po-format';

// Step 6.4: the arithmetic the quantity page does while the person types, in ONE place. It follows the server exactly
// (App\Support\Quantity, DeliveryAmounts): quantities are whole thousandths, money is whole centavos, each row is
// quantity x unit price rounded half up. The server works everything out again on save; this only shows it early.

export const REMARK_MIN = 5;
export const REMARK_MAX = 500;

/** "2.5" => 2500. Null when it is not a quantity the server would accept (digits, up to 3 decimals, more than zero). */
export function toThousandths(text: string): number | null {
    const value = text.trim();

    if (!/^\d{1,9}(\.\d{1,3})?$/.test(value)) {
        return null;
    }

    const thousandths = Math.round(parseFloat(value) * 1000);

    return thousandths >= 1 ? thousandths : null;
}

/** A quantity text from the server ("2.5") => thousandths. */
export function fromServer(text: string): number {
    return Math.round(parseFloat(text) * 1000);
}

/** 2500 => "2.5", 500000 => "500". */
export function show(thousandths: number): string {
    return (thousandths / 1000).toFixed(3).replace(/\.?0+$/, '');
}

/**
 * quantity (thousandths) x unit price (centavos) => whole centavos, rounded half up.
 * BigInt, because the product can pass 2^53 for big quantities and prices, and the server uses whole-number maths too.
 */
export function valueCents(quantityThousandths: number, unitPriceCents: number): number {
    const product = BigInt(quantityThousandths) * BigInt(unitPriceCents);

    return Number((product + BigInt(500)) / BigInt(1000));
}

/** The sentence of DeliveryAmounts::remarkRequiredMessage() (PHP). Keep both the same. */
export function remarkRequiredMessage(amountCents: number, valueCents: number): string {
    const php = (cents: number) => formatPhp(cents / 100);

    return `The value of the delivered items (${php(valueCents)}) differs from the invoice amount (${php(amountCents)}) by ${php(Math.abs(amountCents - valueCents))}. Write a remark of ${REMARK_MIN} to ${REMARK_MAX} characters to save these lines as all the items of this IAR.`;
}

export type LineLabel = { text: string; tone: 'over' | 'full' | 'partial' | 'none' };

/** The label of a PO line from what it will have delivered (all deliveries) against what was ordered, both in thousandths. */
export function lineLabel(orderedK: number, deliveredK: number): LineLabel {
    if (deliveredK <= 0) {
        return { text: 'Not yet delivered', tone: 'none' };
    }

    if (deliveredK > orderedK) {
        return { text: `Exceeds ordered (by ${show(deliveredK - orderedK)})`, tone: 'over' };
    }

    if (deliveredK === orderedK) {
        return { text: 'Fully delivered', tone: 'full' };
    }

    return { text: `Partially delivered (${show(orderedK - deliveredK)} left)`, tone: 'partial' };
}

export const LABEL_CLASS: Record<LineLabel['tone'], string> = {
    over: 'border-destructive/60 text-destructive',
    full: 'border-green-600/60 text-green-700 dark:text-green-400',
    partial: 'border-sky-600/60 text-sky-700 dark:text-sky-400',
    none: 'text-muted-foreground',
};
