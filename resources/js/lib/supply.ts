import { parseScaled } from '@/lib/decimal';
import { displayMoney } from '@/lib/purchases';
import type { Supplier } from '@/lib/purchases';

type Amount = number | string | bigint;
export type Kind = 'product' | 'service';
export interface ItemOption {
    id: string;
    name: string;
    unit: string;
    code: string | null;
    type: Kind;
    target: 'supply' | 'catalogue';
}
export interface Suggestion {
    position: number;
    description: string;
    unit: string;
    code: string;
    quantity: number;
    net: number;
    match: (ItemOption & { pack: number }) | null;
}
export interface Line {
    id: string;
    item: string;
    name: string;
    unit: string;
    type: Kind;
    source: 'manual' | 'invoice';
    quantity: number;
    position: number;
    base: number;
    pack: number;
    net: number;
    blocked: string | null;
    receive: string | null;
    received: string | null;
    place: string | null;
}
export interface Cost {
    net: Amount;
    base: Amount;
}
export interface Observation extends Cost {
    date: string;
    expense: string;
}
export interface Source extends Supplier, Cost {
    currency: string;
    pack: number;
    last: Observation;
    previous: Observation | null;
    count: number;
}
export interface Level {
    id: string;
    name: string;
    units: string;
    scale: number;
    threshold: string | null;
    low: boolean;
}

const whole = new Intl.NumberFormat('pt-PT', { useGrouping: 'always' });
export function quantity(value: Amount, scale = 3, format = true): string {
    const n = BigInt(value);
    const abs = n < 0n ? -n : n;
    const factor = 10n ** BigInt(scale);
    const integer = format ? whole.format(abs / factor) : String(abs / factor);
    const decimals = (abs % factor)
        .toString()
        .padStart(scale, '0')
        .replace(/0+$/, '');

    return (
        (n < 0n ? '−' : '') +
        integer +
        (decimals ? (format ? ',' : '.') + decimals : '')
    );
}
export function toMilli(text: string): bigint | null {
    if (!/^\d{1,9}(?:[.,]\d{1,3})?$/.test(text.trim())) {
        return null;
    }

    const result = parseScaled(text, 3);

    return result !== null && result > 0n && result <= 100_000_000_000n
        ? result
        : null;
}
export function baseQuantity(
    count: bigint | null,
    pack: bigint | null,
): bigint | null {
    if (!count || !pack) {
        return null;
    }

    const product = count * pack;

    return product % 1000n === 0n && product <= 100_000_000_000_000n
        ? product / 1000n
        : null;
}
function rounded(numerator: bigint, denominator: bigint) {
    return (numerator + denominator / 2n) / denominator;
}
export function price(record: Cost, currency: string): string {
    const value = rounded(BigInt(record.net) * 1000n, BigInt(record.base));

    return value === 0n
        ? '< ' + displayMoney(1, currency)
        : displayMoney(value, currency);
}
export function variation(current: Cost, previous: Cost | null) {
    if (!previous) {
        return null;
    }

    const now = BigInt(current.net) * BigInt(previous.base);
    const then = BigInt(previous.net) * BigInt(current.base);

    if (now === then) {
        return 'Sem variação';
    }

    const magnitude = rounded(
        (now > then ? now - then : then - now) * 1000n,
        then,
    );

    if (magnitude === 0n) {
        return (now > then ? 'Subiu' : 'Desceu') + ' menos de 0,1%';
    }

    return (now > then ? '+' : '−') + quantity(magnitude, 1) + '%';
}

/** The target is a simulation. Nothing is ordered or added to the ledger. */
export function toPurchase(input: string, level?: Level) {
    const target = toMilli(input);

    if (!target) {
        return null;
    }

    if (!level) {
        return target;
    }

    const factor = 10n ** BigInt(level.scale);
    const delta = target * factor - BigInt(level.units) * 1000n;

    return delta > 0n ? (delta + factor - 1n) / factor : 0n;
}

export function estimate(offer: Source, required: bigint) {
    const pack = BigInt(offer.pack);
    const packages = pack === 1000n ? null : (required + pack - 1n) / pack;
    const base = packages === null ? required : packages * pack;
    const total = rounded(
        BigInt(offer.last.net) * base,
        BigInt(offer.last.base),
    );

    return { packages, base, total };
}

export function compareSources(
    sources: Source[],
    currency: string,
    required: bigint | null,
    from: string,
    today: string,
) {
    const rows = sources
        .filter((r) => r.currency === currency)
        .map((source) => ({
            source,
            recent: source.last.date >= from && source.last.date <= today,
            budget: required ? estimate(source, required) : null,
        }));

    return rows.sort((a, b) => {
        if (a.recent !== b.recent) {
            return a.recent ? -1 : 1;
        }

        if (a.budget && b.budget && a.budget.total !== b.budget.total) {
            return a.budget.total < b.budget.total ? -1 : 1;
        }

        const left = BigInt(a.source.last.net) * BigInt(b.source.last.base);
        const right = BigInt(b.source.last.net) * BigInt(a.source.last.base);

        return left === right
            ? b.source.last.date.localeCompare(a.source.last.date)
            : left < right
              ? -1
              : 1;
    });
}
