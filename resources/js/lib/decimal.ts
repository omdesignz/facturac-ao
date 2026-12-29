/** Decimal fields keep the server representation even when the user types a comma. */
export function canonicalDecimal(value: string): string {
    const compact = value.replace(/[\s\u00a0\u202f]/g, '').replace(',', '.');

    return /^\d+(?:\.\d+)?$/.test(compact) ? compact : value;
}

export function parseScaled(value: string, scale: number): bigint | null {
    const match = value
        .trim()
        .replace(',', '.')
        .match(/^(0|[1-9]\d*)(?:\.(\d+))?$/);

    if (match === null || (match[2]?.length ?? 0) > scale) {
        return null;
    }

    return (
        BigInt(match[1]) * 10n ** BigInt(scale) +
        BigInt((match[2] ?? '').padEnd(scale, '0') || '0')
    );
}

export const maximumAgreedPrice = 100_000_000_000n;

export function validAgreedPrice(value: string): boolean {
    const minor = parseScaled(value, 2);

    return minor !== null && minor <= maximumAgreedPrice;
}

/* Return invalid input verbatim so an accidental paste never becomes a different quantity. */
export function countValue(
    value: string,
    maximum: number,
): number | string | null {
    if (value === '') {
        return null;
    }

    const number = Number(value);

    return /^[0-9]+$/.test(value) &&
        Number.isSafeInteger(number) &&
        number <= maximum
        ? number
        : value;
}

const numbers = new Intl.NumberFormat('pt-AO', { useGrouping: 'always' });

/** Never round a mistyped value into a valid-looking one. */
export function displayDecimal(
    value: string,
    scale: number,
    fixed = false,
): string {
    const canonical = canonicalDecimal(value);
    const [whole, fraction = ''] = canonical.split('.');

    if (parseScaled(canonical, scale) === null) {
        return value;
    }

    const digits = fixed
        ? fraction.padEnd(scale, '0')
        : fraction.replace(/0+$/, '');

    return numbers.format(BigInt(whole)) + (digits ? ',' + digits : '');
}
