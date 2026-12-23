import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { createServer } from 'vite';

const vite = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
});
after(() => vite.close());

const { change, runningTotals } = await vite.ssrLoadModule(
    '/resources/js/lib/today-trend.ts',
);
const { monotonePath, straightPath } = await vite.ssrLoadModule(
    '/resources/js/lib/chart-path.ts',
);

test('the running total compares each day with the same day of the stretch before', () => {
    const trend = [5, 5, 10, 0, 20].map((billed_minor, index) => ({
        date: `2026-12-0${index + 1}`,
        billed_minor,
    }));

    assert.deepEqual(
        runningTotals(trend, 2).map((day) => [
            day.total_minor,
            day.previous_minor,
        ]),
        [
            [0, 5],
            [20, 15],
        ],
    );
    assert.deepEqual(runningTotals([], 30), []);
});

test('a change has a sign and a direction, and none is claimed without a base', () => {
    assert.deepEqual(change(120, 100), { direction: 'up', label: '+20%' });
    assert.deepEqual(change(88, 100), { direction: 'down', label: '−12%' });
    assert.deepEqual(change(100, 100), { direction: 'same', label: 'Igual' });
    assert.equal(change(100, 0), null);
});

test('the smooth line keeps a flat stretch flat and never overshoots a point', () => {
    const flat = monotonePath([
        [0, 100],
        [10, 100],
        [20, 40],
        [30, 40],
    ]);
    const heights = [...flat.matchAll(/,(-?[\d.]+)/g)].map((m) => Number(m[1]));

    assert.ok(Math.min(...heights) >= 40 && Math.max(...heights) <= 100);
    assert.equal(
        straightPath([
            [0, 1],
            [2, 3],
        ]),
        'M0.0,1.0 L2.0,3.0',
    );
});
