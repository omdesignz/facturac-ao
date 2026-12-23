/**
 * What the hero on "Hoje" draws: billing added up day by day, beside the same
 * stretch of days just before it, so the line says whether the company is
 * ahead or behind and not only which day was busy.
 */
export interface TrendDay {
    date: string;
    billed_minor: number;
}

export interface RunningDay extends TrendDay {
    total_minor: number;
    previous_minor: number;
}

export function runningTotals(trend: TrendDay[], days: number): RunningDay[] {
    const current = trend.slice(-days);
    const previous = trend.slice(-days * 2, -days);
    let total = 0;
    let before = 0;

    return current.map((day, index) => {
        total += day.billed_minor;
        before += previous[index]?.billed_minor ?? 0;

        return { ...day, total_minor: total, previous_minor: before };
    });
}

export interface Change {
    direction: 'up' | 'down' | 'same';
    label: string;
}

/** The change against the earlier figure, or null when there is none to compare. */
export function change(now: number, before: number): Change | null {
    if (before <= 0) {
        return null;
    }

    const percent = Math.round(((now - before) / before) * 100);

    if (percent === 0) {
        return { direction: 'same', label: 'Igual' };
    }

    return {
        direction: percent > 0 ? 'up' : 'down',
        label: `${percent > 0 ? '+' : '−'}${Math.abs(percent)}%`,
    };
}
