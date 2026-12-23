/** SVG path data for the line charts, from points already placed in pixels. */
type Spot = [x: number, y: number];

const px = (value: number): string => value.toFixed(1);

export function straightPath(spots: Spot[]): string {
    return spots
        .map(([x, y], index) => `${index === 0 ? 'M' : 'L'}${px(x)},${px(y)}`)
        .join(' ');
}

/**
 * A smooth curve that stays between its points (Fritsch and Carlson's monotone
 * cubic): a flat day stays flat and a total never appears to dip or overshoot.
 */
export function monotonePath(spots: Spot[]): string {
    if (spots.length < 3) {
        return straightPath(spots);
    }

    const slopes = spots
        .slice(1)
        .map(([x, y], index) => (y - spots[index][1]) / (x - spots[index][0]));

    const tangents = spots.map((_, index) => {
        const before = slopes[index - 1];
        const after = slopes[index];

        if (before === undefined || after === undefined) {
            return before ?? after;
        }

        return before * after <= 0
            ? 0
            : (2 * before * after) / (before + after);
    });

    return spots
        .map(([x, y], index) => {
            if (index === 0) {
                return `M${px(x)},${px(y)}`;
            }

            const [fromX, fromY] = spots[index - 1];
            const third = (x - fromX) / 3;

            return `C${px(fromX + third)},${px(fromY + tangents[index - 1] * third)} ${px(x - third)},${px(y - tangents[index] * third)} ${px(x)},${px(y)}`;
        })
        .join(' ');
}
