const turn = Math.PI * 2;
const outer = 85;
const inner = 58;

/** Clockwise, with zero at twelve o'clock. */
function point(radius: number, angle: number) {
    return [
        Number((Math.sin(angle) * radius).toFixed(5)) || 0,
        Number((-Math.cos(angle) * radius).toFixed(5)) || 0,
    ] as const;
}

function circle(radius: number): string {
    return `M0,${-radius}a${radius},${radius} 0 1 1 0,${radius * 2}a${radius},${radius} 0 1 1 0,${-radius * 2}Z`;
}

/** Keep the gap and corner radius inside the true angle, even for one document. */
function roundedSector(start: number, end: number): string {
    const span = end - start;
    const gap = Math.min(1.7, span * inner * 0.13);
    const corner = Math.min(6, (span * inner - gap * 2) * 0.37);
    const out = (gap + corner) / outer;
    const inside = (gap + corner) / inner;

    return [
        `M${point(outer, start + out)}`,
        `A${outer},${outer} 0 ${Number(span - 2 * out > Math.PI)} 1 ${point(outer, end - out)}`,
        `Q${point(outer, end - gap / outer)} ${point(outer - corner, end - gap / (outer - corner))}`,
        `L${point(inner + corner, end - gap / (inner + corner))}`,
        `Q${point(inner, end - gap / inner)} ${point(inner, end - inside)}`,
        `A${inner},${inner} 0 ${Number(span - 2 * inside > Math.PI)} 0 ${point(inner, start + inside)}`,
        `Q${point(inner, start + gap / inner)} ${point(inner + corner, start + gap / (inner + corner))}`,
        `L${point(outer - corner, start + gap / (outer - corner))}`,
        `Q${point(outer, start + gap / outer)} ${point(outer, start + out)}Z`,
    ].join('');
}

export const balanceTicks = Array.from({ length: 40 }, (_, index) => {
    const angle = (index / 40) * turn;

    return `M${point(90, angle)}L${point(index % 4 === 0 ? 96 : 93, angle)}`;
}).join('');

export function documentSectors<T extends { count: number }>(groups: T[]) {
    const total = groups.reduce((sum, group) => sum + group.count, 0);
    let offset = 0;
    const arcs = groups
        .filter((group) => group.count > 0)
        .map((group) => {
            const start = (offset / total) * turn;
            offset += group.count;
            const end = (offset / total) * turn;
            const full = group.count === total;
            const middle = full ? Math.PI / 2 : (start + end) / 2;
            const dot = point(90, middle);
            const bend = point(98, middle);
            const side = bend[0] < 0 ? -1 : 1;

            return {
                ...group,
                path: full
                    ? circle(outer) + circle(inner)
                    : roundedSector(start, end),
                from: group.count > total / 2 ? [-61, 64] : point(outer, start),
                to: group.count > total / 2 ? [61, -64] : point(outer, end),
                dot,
                side,
                y: bend[1],
                leader: `M${dot}L${bend}H${side * 106}`,
            };
        });
    const labelsFit = arcs.every(
        (arc, i) =>
            arc.count / total >= 0.038 &&
            arcs
                .slice(0, i)
                .every(
                    (other) =>
                        arc.side !== other.side ||
                        Math.abs(arc.y - other.y) >= 21,
                ),
    );

    return { arcs, labelsFit };
}
