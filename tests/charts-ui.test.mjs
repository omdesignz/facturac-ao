import assert from 'node:assert/strict';
import { resolve } from 'node:path';
import { test, after } from 'node:test';
import vue from '@vitejs/plugin-vue';
import { createServer } from 'vite';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import {
    axisAmount,
    axisNumber,
    niceTicks,
    rangeTicks,
    smoothPath,
} from '../resources/js/lib/chart-axis.ts';

const server = await createServer({
    configFile: false,
    cacheDir: 'node_modules/.vite-tests/charts-ui',
    plugins: [vue()],
    resolve: { alias: { '@': resolve('resources/js') } },
    server: { middlewareMode: true, ws: false, hmr: false },
    appType: 'custom',
});
after(() => server.close());

async function render(path, props) {
    const { default: component } = await server.ssrLoadModule(path);

    return renderToString(createSSRApp(component, props));
}

/** Server rendering hands spaces back as non-breaking ones; compare as a reader sees them. */
function text(html) {
    return html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
}

test('gridlines land on round values from zero', () => {
    assert.deepEqual(
        niceTicks(982_680, 4),
        [0, 250_000, 500_000, 750_000, 1_000_000],
    );
    assert.deepEqual(niceTicks(38, 4), [0, 10, 20, 30, 40]);
    assert.deepEqual(niceTicks(0, 4), [0]);
});

test('axis ticks read the way people here say amounts', () => {
    assert.equal(axisNumber(0), '0');
    assert.equal(axisNumber(750), '750');
    assert.equal(axisNumber(2_500).replace(/\s/g, ' '), '2,5 mil');
    assert.equal(axisNumber(1_200_000).replace(/\s/g, ' '), '1,2 M');
    assert.equal(axisAmount(75_000_000).replace(/\s/g, ' '), '750 mil');
});

test('the trend chart labels its value axis and can be read from the keyboard', async () => {
    const html = await render(
        '/resources/js/components/charts/ChartTrend.vue',
        {
            points: [
                { label: 'jan', value: 0, comparison: 10_000 },
                { label: 'fev', value: 98_268_000, comparison: 20_000 },
                { label: 'mar', value: 50_000_000, comparison: 0 },
            ],
            format: (value) => `${value}`,
            tickFormat: axisAmount,
            seriesLabel: 'Este ano',
            comparisonLabel: 'Ano anterior',
        },
    );
    const words = text(html);

    assert.match(words, /1 M/);
    assert.match(words, /500 mil/);
    assert.match(html, /tabindex="0"/);
    // The comparison is a quieter solid line, not a dashed "projection".
    assert.doesNotMatch(html, /stroke-dasharray/);
    assert.match(html, /var\(--viz-comparison\)/);
});

test('paired columns give equal values distinct positions and label both revenue types', async () => {
    const html = await render(
        '/resources/js/components/charts/ChartTrend.vue',
        {
            points: [{ label: '01/12', value: 500, comparison: 500 }],
            format: String,
            seriesLabel: 'Novas subscrições',
            comparisonLabel: 'Renovações',
            columns: true,
            groupedColumns: true,
        },
    );
    assert.match(html, /Novas subscrições e Renovações por período/);
    const positions = [...html.matchAll(/<path d="M([0-9.]+),/g)].map((match) =>
        Number(match[1]),
    );
    assert.equal(positions.length, 2);
    assert.ok(positions[1] > positions[0] + 30);
    assert.doesNotMatch(html, /var\(--viz-column-before\)|NaN/);
});

test('amounts that stand alone day by day are columns, never a line between them', async () => {
    const html = await render(
        '/resources/js/components/charts/ChartTrend.vue',
        {
            points: [
                { label: '1', value: 500, comparison: 300 },
                { label: '2', value: 0, comparison: 200 },
                { label: '3', value: 900, comparison: 0 },
            ],
            format: (value) => `${value}`,
            seriesLabel: 'Este mês',
            comparisonLabel: 'Mês anterior',
            columns: true,
            highlightLast: true,
        },
    );

    assert.doesNotMatch(html, /stroke-linejoin/);
    assert.match(html, /var\(--viz-column-before\)/);
    // Today is the gold one.
    assert.equal(html.split('fill="var(--color-accent-400)"').length - 1, 1);
});

test('a lone bar is shown as its figure, without a full bar that compares to nothing', async () => {
    const html = await render('/resources/js/components/charts/ChartBars.vue', {
        bars: [{ label: 'Factura', value: 290_000, detail: '5×' }],
        format: (value) => `${value} Kz`,
        shares: true,
    });

    assert.match(html, /Factura/);
    assert.match(html, /290000 Kz/);
    assert.doesNotMatch(html, /--ui-chart-bar/);
    assert.doesNotMatch(html, /%/);
});

test('bars that add up to a whole print their share, and stay one ink', async () => {
    const html = await render('/resources/js/components/charts/ChartBars.vue', {
        bars: [
            { label: 'Factura', value: 1_030_000 },
            { label: 'Factura/Recibo', value: 2_830_000 },
        ],
        format: (value) => `${value}`,
        shares: true,
    });
    const words = text(html);

    assert.match(words, /27\s?%/);
    assert.match(words, /73\s?%/);
    assert.doesNotMatch(html, /--viz-series-/);
});

test('a top list never claims a share of a whole it leaves out', async () => {
    const html = await render('/resources/js/components/charts/ChartBars.vue', {
        bars: [
            { label: 'Ana', value: 3 },
            { label: 'Rui', value: 1 },
        ],
        format: (value) => `${value}`,
    });

    assert.doesNotMatch(text(html), /\d\s?%/);
});

test('the legend only appears when there is more than one line to tell apart', async () => {
    const one = await render(
        '/resources/js/components/charts/ChartLegend.vue',
        {
            items: [{ label: 'Este ano', color: 'var(--viz-primary)' }],
        },
    );
    const two = await render(
        '/resources/js/components/charts/ChartLegend.vue',
        {
            items: [
                { label: 'Este ano', color: 'var(--viz-primary)' },
                {
                    label: 'Ano anterior',
                    color: 'var(--viz-comparison)',
                    muted: true,
                },
            ],
        },
    );

    assert.doesNotMatch(one, /Este ano/);
    assert.match(two, /Este ano/);
    assert.match(two, /Ano anterior/);
});

test('a stat tile signs its change so it reads without colour', async () => {
    const down = await render('/resources/js/components/charts/StatTile.vue', {
        label: 'Facturado',
        value: '38 532,00 Kz',
        current: 8,
        previous: 100,
        comparisonLabel: 'Mês anterior',
    });
    const up = await render('/resources/js/components/charts/StatTile.vue', {
        label: 'Facturado',
        value: '1 Kz',
        current: 112,
        previous: 100,
    });

    assert.match(text(down), /−92%/);
    assert.match(text(down), /vs mês anterior/);
    assert.match(down, /text-\[var\(--ui-critical\)\]/);
    assert.doesNotMatch(down, /ui-card-shadow/);
    assert.match(text(up), /\+12%/);
    assert.match(up, /text-\[var\(--ui-positive\)\]/);
});

test('small changes remain visible and a rise from zero is never given a percentage', async () => {
    const tile = '/resources/js/components/charts/StatTile.vue';
    const detail = {
        label: 'IVA liquidado',
        value: '10 001',
        unit: 'Kz',
        current: 10001,
        previous: 10000,
    };
    const small = await render(tile, detail);
    assert.match(small, /&lt;0,1%/);
    assert.doesNotMatch(small, /sem variação/);
    const fresh = await render(tile, { ...detail, previous: 0 });
    assert.match(fresh, /novo neste período/);
    assert.doesNotMatch(fresh, /%|Infinity/);
});

test('a series with credits preserves negative values and zero', () => {
    assert.deepEqual(
        rangeTicks([-15000, 23000], 4),
        [-20000, -10000, 0, 10000, 20000, 30000],
    );
    assert.deepEqual(rangeTicks([0, 0], 4), [0]);
    assert.deepEqual(rangeTicks([-200, 0], 4), [-200, -150, -100, -50, 0]);
});

test('the smooth line passes through all samples and turns at measured extrema', () => {
    const d = smoothPath([
        { x: 0, y: 0 },
        { x: 3, y: 9 },
        { x: 6, y: 3 },
        { x: 9, y: 3 },
    ]);
    assert.equal(
        d,
        'M0.00,0.00 C1.00,3.00 2.00,9.00 3.00,9.00 C4.00,9.00 5.00,3.00 6.00,3.00 C7.00,3.00 8.00,3.00 9.00,3.00',
    );
    assert.equal(smoothPath([]), '');
});
