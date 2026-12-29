<script setup lang="ts">
import { onClickOutside, useElementSize } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import SalesComparisonPanel from '@/components/billing/SalesComparisonPanel.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import {
    axisAmount,
    axisNumber,
    niceTicks,
    smoothPath,
} from '@/lib/chart-axis';
import { formatMinor, trendLabels, trendSubtitle } from '@/lib/packages';
import type {
    SalesTrend,
    PeriodComparison,
    SalesFigures,
} from '@/lib/packages';
import { plural } from '@/lib/plural';

const props = defineProps<{
    trend: SalesTrend | null;
    total?: SalesFigures;
    comparison?: PeriodComparison | null;
    documents?: number;
    buyers?: number;
}>();
const points = computed(() => props.trend?.points ?? []);
const labels = computed(() =>
    points.value.map((point) =>
        trendLabels(props.trend!.granularity, point.from, point.to),
    ),
);

const rows = computed(() =>
    points.value.map((point, index) => [
        labels.value[index].detail,
        point.sales_count.toLocaleString('pt-AO'),
        formatMinor(point.revenue_minor) + ' Kz',
    ]),
);

const box = ref<HTMLElement | null>(null);
const { width: measured } = useElementSize(box);
const width = computed(() => measured.value || 720);
const top = 12;
const bottom = 168;
const height = 198;

/** Both scales start at zero and share gridlines. Sale counts always use whole numbers. */
const scale = computed(() => {
    const sales = Math.max(1, ...points.value.map((p) => p.sales_count));
    const revenue = Math.max(1, ...points.value.map((p) => p.revenue_minor));
    const countStep = Math.ceil(niceTicks(sales, 4)[1]);
    const bands = Math.ceil(sales / countStep);
    const moneyStep = Math.ceil(niceTicks(revenue, bands)[1]);
    const ticks = Array.from({ length: bands + 1 }, (_, i) => ({
        y: bottom - (i / bands) * (bottom - top),
        count: axisNumber(i * countStep),
        amount:
            moneyStep < 100
                ? formatMinor(i * moneyStep)
                : axisAmount(i * moneyStep),
    }));
    const left = Math.max(
        18,
        ...ticks.map((tick) => tick.count.length * 7 + 10),
    );
    const right =
        width.value -
        Math.max(18, ...ticks.map((tick) => tick.amount.length * 7 + 10));

    return {
        ticks,
        left,
        right,
        countMax: countStep * bands,
        moneyMax: moneyStep * bands,
    };
});

const band = computed(
    () =>
        (scale.value.right - scale.value.left) /
        Math.max(points.value.length, 1),
);
const barWidth = computed(() => Math.min(34, band.value * 0.6));
const plot = computed(() =>
    points.value.map((point, index) => ({
        x: scale.value.left + band.value * (index + 0.5),
        bar: (point.sales_count / scale.value.countMax) * (bottom - top),
        y:
            bottom -
            (point.revenue_minor / scale.value.moneyMax) * (bottom - top),
        label: labels.value[index].label,
    })),
);
const line = computed(() => smoothPath(plot.value));
const stride = computed(() => Math.max(1, Math.ceil(54 / band.value)));
const active = ref<number | null>(null);
const current = computed(() =>
    active.value === null ? null : rows.value[active.value],
);
const last = computed(() => points.value.length - 1);
const reading = computed(() => {
    const index = active.value ?? last.value;
    const point = points.value[index];

    if (!point) {
        return undefined;
    }

    return [
        rows.value[index][0],
        plural(point.sales_count, 'venda', 'vendas'),
        rows.value[index][2],
    ].join(', ');
});
const salesTotal = computed(() =>
    points.value.reduce((sum, p) => sum + p.sales_count, 0),
);
const revenueTotal = computed(() =>
    points.value.reduce((sum, p) => sum + p.revenue_minor, 0),
);

function clear(): void {
    active.value = null;
}

function inspect(event: PointerEvent): void {
    const left = (event.currentTarget as SVGSVGElement).getBoundingClientRect()
        .left;
    const index = Math.floor(
        (event.clientX - left - scale.value.left) / band.value,
    );
    active.value = Math.max(0, Math.min(last.value, index));
}

function step(event: KeyboardEvent): void {
    const index = active.value ?? last.value;
    const target: Record<string, number> = {
        ArrowLeft: index - 1,
        ArrowRight: index + 1,
        ArrowDown: index - 1,
        ArrowUp: index + 1,
        Home: 0,
        End: last.value,
    };

    if (event.key === 'Escape') {
        clear();
    } else if (target[event.key] !== undefined) {
        event.preventDefault();
        active.value = Math.min(last.value, Math.max(0, target[event.key]));
    }
}

onClickOutside(box, clear);
watch(points, clear);
</script>

<template>
    <ChartFrame
        class="staff-sales-chart"
        title="Vendas e receita bruta"
        :subtitle="trendSubtitle(trend)"
        :columns="['Período', 'Vendas', 'Receita bruta']"
        :rows="rows"
        :empty="!points.length"
        empty-message="Sem vendas no período seleccionado."
    >
        <template v-if="total" #lead>
            <SalesComparisonPanel
                :total="total"
                :comparison="comparison"
                :documents="documents"
                :buyers="buyers"
                embedded
            />
        </template>
        <template v-if="points.length && !total" #legend>
            <div
                class="flex flex-wrap gap-x-4 gap-y-1 numeric text-xs font-medium text-[var(--ui-ink-2)]"
            >
                <span class="inline-flex items-center gap-1.5">
                    <span
                        class="size-2.5 rounded-[3px] bg-[var(--sales-bars)]"
                        aria-hidden="true"
                    />
                    {{ plural(salesTotal, 'venda', 'vendas') }}
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span
                        class="flex h-0.5 w-4 items-center justify-center bg-[var(--sales-line)]"
                        aria-hidden="true"
                    >
                        <span
                            class="size-1.5 rounded-full bg-[var(--sales-line)]"
                        />
                    </span>
                    {{ formatMinor(revenueTotal) }} Kz
                </span>
            </div>
        </template>
        <div ref="box" class="relative">
            <div
                class="mb-1 flex justify-between text-xs font-medium text-[var(--ui-ink-2)]"
            >
                <span>Vendas</span>
                <span>Receita bruta (Kz)</span>
            </div>
            <svg
                :viewBox="'0 0 ' + width + ' ' + height"
                :height="height"
                class="block w-full touch-pan-y overflow-visible rounded focus-ring"
                role="slider"
                tabindex="0"
                aria-label="Vendas e receita por período. Use as setas para consultar os valores."
                :aria-valuemin="1"
                :aria-valuemax="points.length"
                :aria-valuenow="(active ?? last) + 1"
                :aria-valuetext="reading"
                @pointerdown="inspect"
                @pointermove="inspect"
                @pointerleave="$event.pointerType === 'mouse' && clear()"
                @pointercancel="clear"
                @focus="active ??= last"
                @blur="clear"
                @keydown="step"
            >
                <g v-for="tick in scale.ticks" :key="tick.y" aria-hidden="true">
                    <line
                        :x1="scale.left"
                        :x2="scale.right"
                        :y1="tick.y"
                        :y2="tick.y"
                        stroke="var(--viz-grid)"
                    />
                    <g class="numeric text-[11px]" fill="var(--ui-ink-3)">
                        <text
                            :x="scale.left - 9"
                            :y="tick.y"
                            dy=".32em"
                            text-anchor="end"
                        >
                            {{ tick.count }}
                        </text>
                        <text :x="scale.right + 9" :y="tick.y" dy=".32em">
                            {{ tick.amount }}
                        </text>
                    </g>
                </g>
                <g
                    v-for="(point, index) in plot"
                    :key="index"
                    aria-hidden="true"
                >
                    <rect
                        v-if="point.bar"
                        :x="point.x - barWidth / 2"
                        :y="bottom - point.bar"
                        :width="barWidth"
                        :height="point.bar"
                        :rx="Math.min(3, barWidth / 4)"
                        fill="var(--sales-bars)"
                        :opacity="
                            active === null || active === index ? 0.85 : 0.35
                        "
                    />
                    <text
                        v-if="
                            index === last ||
                            (index % stride === 0 && last - index >= stride)
                        "
                        :x="point.x"
                        :y="height - 7"
                        text-anchor="middle"
                        class="numeric text-[11px]"
                        fill="var(--ui-ink-3)"
                    >
                        {{ point.label }}
                    </text>
                </g>
                <path
                    :d="line"
                    stroke="var(--sales-line)"
                    stroke-width="2.35"
                    stroke-linejoin="round"
                    fill="none"
                />
                <circle
                    v-for="(point, index) in plot"
                    :key="index"
                    :cx="point.x"
                    :cy="point.y"
                    :r="
                        active === index ? 4.5 : band > 14 || last === 0 ? 3 : 0
                    "
                    fill="var(--sales-line)"
                    stroke="var(--viz-surface)"
                    stroke-width="1.5"
                />
            </svg>
            <div
                v-if="current && active !== null"
                class="pointer-events-none absolute top-6 max-w-full rounded-lg bg-[var(--ui-pop)] px-3 py-2.5 numeric text-xs text-[var(--ui-ink)] shadow-[var(--ui-pop-shadow)]"
                :class="active <= last / 2 ? 'right-0' : 'left-0'"
            >
                <p class="text-[var(--ui-ink-3)]">{{ current[0] }}</p>
                <p class="mt-1 font-semibold">
                    {{ plural(points[active].sales_count, 'venda', 'vendas') }}
                    · {{ current[2] }}
                </p>
            </div>
        </div>
    </ChartFrame>
</template>
