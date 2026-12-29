const compact = new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1 });

/**
 * An axis tick as a reader here says it: "0", "750", "2,5 mil", "1,2 M".
 * Ticks are already round, so one decimal is all they ever need.
 */
export function axisNumber(value: number): string {
    const size = Math.abs(value);

    if (size >= 1_000_000) {
        return `${compact.format(value / 1_000_000)} M`;
    }

    if (size >= 1_000) {
        return `${compact.format(value / 1_000)} mil`;
    }

    return compact.format(value);
}

/** The same tick for an amount held in cents. */
export function axisAmount(minor: number): string {
    return axisNumber(minor / 100);
}

/**
 * A round ceiling and the ticks under it: steps of 1, 2, 2.5 or 5 times a power
 * of ten, so every gridline lands on a figure a reader recognises and the
 * baseline is always zero.
 */
export function niceTicks(peak: number, intervals: number): number[] {
    if (peak <= 0) {
        return [0];
    }

    const rough = peak / intervals;
    const magnitude = 10 ** Math.floor(Math.log10(rough));
    const step =
        ([1, 2, 2.5, 5, 10].find((factor) => factor * magnitude >= rough) ??
            10) * magnitude;
    const count = Math.max(1, Math.ceil(peak / step - 1e-9));

    return Array.from({ length: count + 1 }, (_, index) => index * step);
}

/** Include the zero line even when credit notes exceed sales. */
export function rangeTicks(values: number[], intervals: number): number[] {
    const low = Math.min(0, ...values);
    const high = Math.max(0, ...values);

    if (low === 0) {
        return niceTicks(high, intervals);
    }

    const step = niceTicks(high - low, intervals)[1] ?? 1;
    const start = Math.floor(low / step);
    const end = Math.ceil(high / step);

    return Array.from(
        { length: end - start + 1 },
        (_, i) => (start + i) * step,
    );
}

/** Equal-width samples. The harmonic mean keeps a turn at the measured value. */
export function smoothPath(points: { x: number; y: number }[]): string {
    const first = points[0];

    if (!first) {
        return '';
    }

    const tangents = points.map(({ y }, i) => {
        const left = points[i - 1];
        const right = points[i + 1];

        if (!left) {
            return (right?.y ?? y) - y;
        }

        if (!right) {
            return y - left.y;
        }

        const a = y - left.y;
        const b = right.y - y;

        return a * b > 0 ? (2 * a * b) / (a + b) : 0;
    });
    const pair = (x: number, y: number) => x.toFixed(2) + ',' + y.toFixed(2);
    let path = 'M' + pair(first.x, first.y);

    for (let i = 1; i < points.length; i++) {
        const a = points[i - 1];
        const b = points[i];
        const third = (b.x - a.x) / 3;
        path +=
            ' C' +
            pair(a.x + third, a.y + tangents[i - 1] / 3) +
            ' ' +
            pair(b.x - third, b.y - tangents[i] / 3) +
            ' ' +
            pair(b.x, b.y);
    }

    return path;
}

/** A small non-zero share must never disappear into 0% or make a partial share read as 100%. */
export function chartShare(
    part: string | number,
    whole: string | number,
): string {
    const value = BigInt(part);
    const total = BigInt(whole);

    if (total <= 0n || value <= 0n) {
        return '0%';
    }

    if (value === total) {
        return '100%';
    }

    const tenths = (1000n * value + total / 2n) / total;

    if (tenths < 1n) {
        return '<0,1%';
    }

    if (tenths >= 1000n) {
        return '>99,9%';
    }

    return String(Number(tenths) / 10).replace('.', ',') + '%';
}
