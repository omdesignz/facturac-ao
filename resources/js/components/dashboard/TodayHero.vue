<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Table2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import { axisAmount } from '@/lib/chart-axis';
import { change, runningTotals } from '@/lib/today-trend';
import type { TrendDay } from '@/lib/today-trend';

export interface HeroFigure {
    key: string;
    label: string;
    value: string;
    /** The currency, when the figure is money. */
    unit?: string;
    note: string;
    href: string;
}

/**
 * The one dark surface in the product: the app's own icon, an ink tile with a
 * gold dot, opened up. What was billed climbs across it day by day, and the
 * dot at the end of the line is today.
 */
const props = defineProps<{
    /** Sixty days, oldest first; undefined while they are still on their way. */
    trend?: TrendDay[] | null;
    figures: HeroFigure[];
    currencyLabel: string;
    timezone: string;
    formatAmount: (minor: number) => string;
}>();

const periods = [
    { days: 7, label: '7 dias' },
    { days: 30, label: '30 dias' },
] as const;

const periodDays = ref<7 | 30>(30);
const showTable = ref(false);

const running = computed(() =>
    runningTotals(props.trend ?? [], periodDays.value),
);
const billed = computed(() => running.value.at(-1)?.total_minor ?? 0);
const billedBefore = computed(() => running.value.at(-1)?.previous_minor ?? 0);
const difference = computed(() => change(billed.value, billedBefore.value));

function dayLabel(date: string): string {
    return new Intl.DateTimeFormat('pt-AO', {
        day: 'numeric',
        month: 'short',
        timeZone: props.timezone,
    }).format(new Date(`${date}T12:00:00+01:00`));
}

function amount(minor: number): string {
    return `${props.formatAmount(minor)} ${props.currencyLabel}`;
}

const points = computed(() =>
    running.value.map((day) => ({
        label: dayLabel(day.date),
        value: day.total_minor,
        comparison: day.previous_minor,
    })),
);
</script>

<template>
    <section
        aria-labelledby="hero-title"
        class="dark hero-ink viz relative isolate overflow-clip rounded-2xl text-[var(--ui-ink)]"
    >
        <div
            class="flex flex-wrap items-start gap-x-6 gap-y-3 p-5 pb-0 sm:p-6 sm:pb-0"
        >
            <div class="min-w-0 flex-1 max-sm:basis-full">
                <h2
                    id="hero-title"
                    class="text-[0.8125rem] text-[var(--ui-ink-2)]"
                >
                    Facturado nos últimos {{ periodDays }} dias
                </h2>
                <template v-if="trend">
                    <p
                        class="mt-2 numeric text-hero-figure leading-none font-[650] tracking-[-0.04em] whitespace-nowrap text-white"
                    >
                        {{ formatAmount(billed)
                        }}<span
                            class="ms-[0.22em] text-[0.4em] font-medium tracking-[-0.01em] text-[var(--ui-ink-2)]"
                            >{{ currencyLabel }}</span
                        >
                    </p>
                    <p class="mt-3 text-[0.8125rem] text-[var(--ui-ink-2)]">
                        <span
                            v-if="difference"
                            :class="[
                                'numeric font-semibold',
                                difference.direction === 'up'
                                    ? 'text-[var(--ui-positive)]'
                                    : difference.direction === 'down'
                                      ? 'text-[var(--ui-warning)]'
                                      : 'text-[var(--ui-ink)]',
                            ]"
                            >{{ difference.label }}</span
                        >
                        {{
                            difference
                                ? `face aos ${periodDays} dias anteriores`
                                : `Sem facturação nos ${periodDays} dias anteriores`
                        }}
                    </p>
                </template>
                <div v-else aria-hidden="true">
                    <div
                        class="mt-2 h-[2.75rem] w-72 max-w-full animate-pulse rounded-lg bg-white/[0.07] motion-reduce:animate-none"
                    />
                    <div
                        class="mt-3 h-4 w-52 animate-pulse rounded bg-white/[0.05] motion-reduce:animate-none"
                    />
                </div>
            </div>

            <div class="flex items-center gap-1.5 max-sm:w-full">
                <span
                    v-if="billedBefore > 0"
                    class="me-3 flex items-center gap-2 text-xs text-[var(--ui-ink-3)] max-sm:order-last max-sm:ms-auto max-sm:me-0"
                    ><span
                        class="h-0.5 w-3.5 rounded-full bg-[var(--viz-comparison)]"
                        aria-hidden="true"
                    />Período anterior</span
                >
                <div
                    role="group"
                    aria-label="Período do gráfico"
                    class="flex rounded-[0.625rem] bg-white/[0.07] p-0.5"
                >
                    <button
                        v-for="period in periods"
                        :key="period.days"
                        type="button"
                        :aria-pressed="periodDays === period.days"
                        class="h-7 rounded-lg px-2.5 text-xs font-medium text-[var(--ui-ink-2)] focus-ring-inverted hover:text-white aria-pressed:bg-white/[0.12] aria-pressed:text-white pointer-coarse:h-10"
                        @click="periodDays = period.days"
                    >
                        {{ period.label }}
                    </button>
                </div>
                <button
                    type="button"
                    :aria-pressed="showTable"
                    class="grid size-8 place-items-center rounded-lg text-[var(--ui-ink-2)] focus-ring-inverted hover:bg-white/[0.07] hover:text-white aria-pressed:bg-white/[0.12] aria-pressed:text-white pointer-coarse:size-11"
                    :title="showTable ? 'Ver gráfico' : 'Ver tabela'"
                    @click="showTable = !showTable"
                >
                    <span class="sr-only">{{
                        showTable ? 'Ver gráfico' : 'Ver tabela'
                    }}</span>
                    <Table2 class="size-4" aria-hidden="true" />
                </button>
            </div>
        </div>

        <div class="h-[204px] px-5 pt-3 sm:px-6">
            <div
                v-if="trend && showTable"
                class="h-full overflow-y-auto rounded-lg"
                tabindex="0"
            >
                <table class="w-full text-[0.8125rem]">
                    <thead class="text-start text-xs text-[var(--ui-ink-3)]">
                        <tr>
                            <th
                                scope="col"
                                class="py-1.5 text-start font-medium"
                            >
                                Dia
                            </th>
                            <th scope="col" class="py-1.5 text-end font-medium">
                                Facturado
                            </th>
                            <th scope="col" class="py-1.5 text-end font-medium">
                                Acumulado
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="day in running"
                            :key="day.date"
                            class="border-t border-white/[0.06]"
                        >
                            <td class="text-[var(--ui-ink-2)]">
                                {{ dayLabel(day.date) }}
                            </td>
                            <td class="text-end">
                                {{ amount(day.billed_minor) }}
                            </td>
                            <td class="text-end text-[var(--ui-ink-2)]">
                                {{ amount(day.total_minor) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ChartTrend
                v-else-if="trend"
                :points="points"
                :format="amount"
                :tick-format="axisAmount"
                series-label="Acumulado"
                comparison-label="Período anterior"
                :height="192"
                smooth
                sun
            />
            <div
                v-else
                role="status"
                aria-label="A carregar a facturação"
                class="h-full"
            />
        </div>

        <ul
            role="list"
            class="mt-2 grid grid-cols-2 border-t border-white/[0.07] lg:grid-cols-4"
        >
            <li
                v-for="(figure, index) in figures"
                :key="figure.key"
                :class="[
                    'min-w-0 border-white/[0.07]',
                    index % 2 === 1
                        ? 'border-s'
                        : 'lg:[&:not(:first-child)]:border-s',
                    index > 1 ? 'border-t lg:border-t-0' : '',
                ]"
            >
                <Link
                    :href="figure.href"
                    class="flex h-full flex-col gap-1.5 px-5 py-4 focus-ring-inverted -outline-offset-2 transition-colors hover:bg-white/[0.04] active:bg-white/[0.07] sm:px-6"
                >
                    <span class="text-xs text-[var(--ui-ink-2)]">{{
                        figure.label
                    }}</span>
                    <span
                        class="numeric text-lg leading-none font-semibold tracking-[-0.02em] sm:text-xl"
                        >{{ figure.value
                        }}<span
                            v-if="figure.unit"
                            class="ms-1 text-xs font-medium tracking-normal text-[var(--ui-ink-2)]"
                            >{{ figure.unit }}</span
                        ></span
                    >
                    <span class="text-xs text-[var(--ui-ink-3)]">{{
                        figure.note
                    }}</span>
                </Link>
            </li>
        </ul>
    </section>
</template>
