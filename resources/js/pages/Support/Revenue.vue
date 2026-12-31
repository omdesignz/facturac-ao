<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Layers, ArrowUpRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import PlanSalesTable from '@/components/billing/PlanSalesTable.vue';
import SalesChange from '@/components/billing/SalesChange.vue';
import SalesChart from '@/components/billing/SalesChart.vue';
import SalesFilters from '@/components/billing/SalesFilters.vue';
import SubscriptionRevenueChart from '@/components/billing/SubscriptionRevenueChart.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatMinor, formatSalesPeriod } from '@/lib/packages';
import type {
    PeriodComparison,
    PlanSales,
    SalesComparison,
    SalesFigures,
    SalesPeriod,
    SalesTrend,
    SubscriptionBreakdown,
    SubscriptionTrend,
} from '@/lib/packages';
import { plural } from '@/lib/plural';
import { index as packs } from '@/routes/support/document-packs';
import { exportExcel, index } from '@/routes/support/revenue';

const labels = {
    subscriptions: 'Subscrições',
    document_packs: 'Documentos extra',
    establishments: 'Activação de locais',
};
type Sources<T> = Record<keyof typeof labels, T>;

const props = defineProps<{
    filters: SalesPeriod;
    recentPeriod: SalesPeriod;
    total: SalesFigures;
    sources: Sources<SalesFigures>;
    subscriptionBreakdown: SubscriptionBreakdown;
    subscriptionTrend: SubscriptionTrend | null;
    plans: PlanSales[];
    comparison:
        (PeriodComparison & { sources: Sources<SalesComparison> }) | null;
    trend: SalesTrend | null;
}>();

function fraction(amount: number): number {
    return props.total.revenue_minor ? amount / props.total.revenue_minor : 0;
}

function share(amount: number): string {
    if (!props.total.revenue_minor) {
        return '—';
    }

    return fraction(amount).toLocaleString('pt-AO', {
        style: 'percent',
        maximumFractionDigits: 2,
    });
}

type Source = keyof typeof labels;

const hover = ref<Source | null>(null);
const colors = {
    subscriptions: 'var(--revenue-plan)',
    document_packs: 'var(--revenue-extra)',
    establishments: 'var(--color-amber-500)',
};
const keys = Object.keys(labels) as Source[];
const focusSource = computed(
    () =>
        hover.value ??
        keys.reduce((best, key) =>
            props.sources[key].revenue_minor > props.sources[best].revenue_minor
                ? key
                : best,
        ),
);
const portions = computed(() => {
    let offset = 0;

    return keys.map((key) => {
        const size = fraction(props.sources[key].revenue_minor) * 100;
        const gap = size === 100 ? 0 : Math.min(0.55, size / 5);
        const portion = { key, color: colors[key], length: size - gap, offset };
        offset -= size;

        return portion;
    });
});
</script>

<template>
    <AppLayout>
        <Head title="Receita da Facturac" />
        <div class="mx-auto max-w-[90rem] px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="@container/report-body space-y-5">
                <SalesFilters
                    title="Receita da Facturac"
                    description="Pagamentos confirmados pela WiPay em produção, antes das comissões."
                    :filters="filters"
                    :base-url="index.url()"
                    :recent-url="index.url({ query: recentPeriod })"
                    :export-url="exportExcel.url({ query: filters })"
                />
                <div
                    class="grid items-stretch gap-4 @min-[55rem]/report-body:grid-cols-[minmax(0,1.95fr)_minmax(19.5rem,1fr)]"
                >
                    <SalesChart
                        class="min-w-0"
                        :total="total"
                        :trend="trend"
                        :comparison="comparison"
                    />
                    <section
                        class="revenue-sources flex min-w-0 flex-col rounded-2xl surface p-5"
                        aria-labelledby="revenue-sources"
                    >
                        <h2
                            id="revenue-sources"
                            class="text-[0.9375rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]"
                        >
                            Receita por origem
                        </h2>
                        <div
                            class="flex flex-1 flex-wrap items-center justify-center gap-x-6 @min-[36rem]/report-body:@max-[55rem]/report-body:gap-x-8"
                        >
                            <div
                                v-if="total.revenue_minor"
                                class="relative my-4 grid size-40 shrink-0 place-items-center"
                                aria-hidden="true"
                            >
                                <svg
                                    viewBox="0 0 120 120"
                                    class="absolute inset-0 size-full -rotate-90"
                                    fill="none"
                                >
                                    <circle
                                        v-for="source in portions"
                                        :key="source.key"
                                        cx="60"
                                        cy="60"
                                        r="52"
                                        pathLength="100"
                                        :stroke-dasharray="
                                            source.length + ' 100'
                                        "
                                        :stroke-dashoffset="source.offset"
                                        :stroke="source.color"
                                        :stroke-width="
                                            source.key === hover ? 15.5 : 12.5
                                        "
                                        :opacity="
                                            hover && source.key !== hover
                                                ? 0.6
                                                : 1
                                        "
                                        class="motion-safe:transition-[stroke-width,opacity] motion-safe:duration-150"
                                        @pointerenter="hover = source.key"
                                        @pointerleave="hover = null"
                                    />
                                </svg>
                                <div class="pointer-events-none text-center">
                                    <div
                                        class="text-[1.4rem] font-[650] tracking-[-0.04em] text-[var(--ui-ink)] tabular-nums"
                                    >
                                        {{
                                            share(
                                                sources[focusSource]
                                                    .revenue_minor,
                                            )
                                        }}
                                    </div>
                                    <span
                                        class="text-xs text-[var(--ui-ink-3)]"
                                        >{{ labels[focusSource] }}</span
                                    >
                                </div>
                            </div>
                            <ul
                                class="min-w-0 flex-[1_1_16rem] divide-y divide-[var(--ui-hairline)]"
                            >
                                <li
                                    v-for="source in portions"
                                    :key="source.key"
                                >
                                    <component
                                        :is="
                                            source.key === 'establishments'
                                                ? 'div'
                                                : source.key === 'subscriptions'
                                                  ? 'a'
                                                  : Link
                                        "
                                        :href="
                                            source.key === 'establishments'
                                                ? undefined
                                                : source.key === 'subscriptions'
                                                  ? '#subscricoes'
                                                  : packs.url({
                                                        query: filters,
                                                    })
                                        "
                                        class="group -mx-2 block rounded-lg px-2 py-3 focus-ring hover:bg-[var(--ui-wash)]"
                                        :tabindex="
                                            source.key === 'establishments'
                                                ? 0
                                                : undefined
                                        "
                                        @pointerenter="hover = source.key"
                                        @pointerleave="hover = null"
                                        @focus="hover = source.key"
                                        @blur="hover = null"
                                    >
                                        <span
                                            class="flex flex-wrap items-center justify-between gap-1"
                                        >
                                            <span
                                                class="inline-flex items-center gap-2 text-[0.8125rem] font-semibold text-[var(--ui-ink)]"
                                            >
                                                <span
                                                    class="size-2.5 rounded-[3px]"
                                                    :style="{
                                                        background:
                                                            source.color,
                                                    }"
                                                    aria-hidden="true"
                                                />{{ labels[source.key] }}
                                                <ArrowUpRight
                                                    v-if="
                                                        source.key !==
                                                        'establishments'
                                                    "
                                                    class="size-3.5 text-[var(--ui-ink-3)] transition-colors group-hover:text-[var(--ui-ink)]"
                                                    aria-hidden="true"
                                                />
                                            </span>
                                            <strong
                                                class="text-sm font-semibold text-[var(--ui-ink)] tabular-nums"
                                                >{{
                                                    formatMinor(
                                                        sources[source.key]
                                                            .revenue_minor,
                                                    )
                                                }}
                                                Kz</strong
                                            >
                                        </span>
                                        <span
                                            class="mt-1 flex flex-wrap items-center justify-between gap-1 text-xs text-[var(--ui-ink-3)] tabular-nums"
                                        >
                                            <span
                                                >{{
                                                    plural(
                                                        sources[source.key]
                                                            .sales_count,
                                                        'venda',
                                                        'vendas',
                                                    )
                                                }}
                                                <SalesChange
                                                    v-if="comparison"
                                                    class="ms-1"
                                                    :percent="
                                                        comparison.sources[
                                                            source.key
                                                        ].sales_change_percent
                                                    "
                                                />
                                            </span>
                                            <SalesChange
                                                v-if="comparison"
                                                :percent="
                                                    comparison.sources[
                                                        source.key
                                                    ].revenue_change_percent
                                                "
                                            >
                                            </SalesChange>
                                            <span
                                                v-if="total.revenue_minor"
                                                :class="
                                                    comparison
                                                        ? 'sr-only'
                                                        : undefined
                                                "
                                                >{{
                                                    share(
                                                        sources[source.key]
                                                            .revenue_minor,
                                                    )
                                                }}
                                                da receita</span
                                            >
                                        </span>
                                    </component>
                                </li>
                            </ul>
                        </div>
                    </section>
                </div>
                <section
                    id="subscricoes"
                    class="scroll-mt-6 space-y-4 pt-2"
                    aria-labelledby="plan-sales"
                >
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1"
                    >
                        <h2
                            id="plan-sales"
                            class="text-lg font-[650] tracking-[-0.025em] text-[var(--ui-ink)]"
                        >
                            Receita por plano de subscrição
                        </h2>
                        <p
                            v-if="comparison"
                            class="text-xs text-[var(--ui-ink-3)] tabular-nums"
                        >
                            Período anterior ·
                            {{ formatSalesPeriod(comparison) }}
                        </p>
                    </div>
                    <SubscriptionRevenueChart
                        :trend="subscriptionTrend"
                        :plans="plans"
                        :breakdown="subscriptionBreakdown"
                    />
                    <p class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]">
                        Só a primeira subscrição paga de cada empresa conta como
                        nova. Os pagamentos seguintes contam como renovações,
                        mesmo que a empresa mude de plano.
                    </p>
                    <PlanSalesTable
                        v-if="plans.length"
                        :rows="plans"
                        :filters="filters"
                    />
                    <EmptyState
                        v-else
                        :icon="Layers"
                        size="inline"
                        title="Ainda não há planos de subscrição."
                    />
                </section>
            </div>
        </div>
    </AppLayout>
</template>
