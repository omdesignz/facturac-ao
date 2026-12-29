export interface Supplier {
    id: string;
    nif: string;
    name: string | null;
}

export interface Category {
    value: string;
    label: string;
}
export interface ExpenseTotal {
    currency: string;
    gross: string;
    tax: string;
    categories: { category: string; gross: string }[];
}
export interface Expense {
    id: string;
    number: string;
    date: string;
    supplier: Supplier;
    category: string;
    note: string | null;
    revision: number;
    net: number;
    tax: number;
    gross: number;
    currency: string;
    type: string;
    importedAt: string;
    due: string | null;
    open: number | null;
}
const wholeNumbers = new Intl.NumberFormat('pt-PT', { useGrouping: 'always' });

/** Aggregates can exceed Number.MAX_SAFE_INTEGER even when each invoice is exact. */
export function displayMoney(
    minor: number | string | bigint,
    currency: string,
): string {
    const value = BigInt(minor);
    const amount = value < 0n ? -value : value;
    const fraction = amount % 100n;
    const whole = wholeNumbers.format(amount / 100n);
    const cents =
        fraction === 0n ? '' : ',' + fraction.toString().padStart(2, '0');

    return (
        (value < 0n ? '−' : '') +
        whole +
        cents +
        ' ' +
        (currency === 'AOA' ? 'Kz' : currency)
    );
}
/** Keep the exact series and punctuation received, including any leading zeroes. */
export function purchaseReference({
    number,
    type,
}: {
    number: string;
    type: string;
}): string {
    return type && /^[A-Za-z0-9._-]+\/[0-9]+$/.test(number)
        ? type + ' ' + number
        : number;
}

export function totalsByCurrency(
    rows: ReadonlyArray<{ currency: string; gross: number | null }>,
): [string, bigint][] {
    const amounts = new Map<string, bigint>();

    for (const row of rows) {
        amounts.set(
            row.currency,
            (amounts.get(row.currency) ?? 0n) + BigInt(row.gross ?? 0),
        );
    }

    return Array.from(amounts);
}

const colors: Record<string, string> = {
    bank: '#b57954',
    services: '#8374af',
    supplies: '#3965c4',
    utilities: '#95a45b',
    rent: '#af788c',
    transport: '#309588',
    technology: '#425777',
    other: '#7d8ca1',
    uncategorised: '#bbc2cd',
};
export function categoryColor(value: string) {
    return colors[value] ?? colors.uncategorised;
}
