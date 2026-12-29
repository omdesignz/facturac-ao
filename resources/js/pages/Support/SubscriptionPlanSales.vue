<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Building2 } from '@lucide/vue';
import { computed } from 'vue';
import PlanSalesTable from '@/components/billing/PlanSalesTable.vue';
import SalesBuyers from '@/components/billing/SalesBuyers.vue';
import SalesComparisonPanel from '@/components/billing/SalesComparisonPanel.vue';
import SalesFilters from '@/components/billing/SalesFilters.vue';
import SubscriptionRevenueChart from '@/components/billing/SubscriptionRevenueChart.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import type { PlanSales, SalesCompanies, SalesPeriod } from '@/lib/packages';
import {
    exportExcel,
    index,
    plan as planSales,
} from '@/routes/support/revenue';

const props = defineProps<{
    plan: PlanSales;
    period: string | null;
    companies: SalesCompanies;
    filters: SalesPeriod;
    recentPeriod: SalesPeriod;
    previousPeriod: { from: string; to: string } | null;
}>();

const rows = computed(() => [
    ...(props.plan.periods.length > 1
        ? [{ ...props.plan, name: 'Todas' }]
        : []),
    ...props.plan.periods.map((option) => ({ ...option, name: option.label })),
]);
const selected = computed(
    () =>
        rows.value.find((row) => row.public_id === props.period) ??
        rows.value[0],
);
const routeArgs = computed(() => ({
    plan: props.plan.public_id,
    period: props.period ?? undefined,
}));

function pageUrl(page: number, search = props.companies.search): string {
    return planSales.url(routeArgs.value, {
        query: { ...props.filters, empresa: search || undefined, page },
    });
}
</script>

<template>
    <AppLayout>
        <Head :title="'Compras de ' + plan.name" />
        <div class="mx-auto max-w-[90rem] px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="space-y-5">
                <Link
                    :href="index.url({ query: filters })"
                    class="inline-flex items-center gap-1.5 rounded text-sm font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    Receita da Facturac
                </Link>
                <SalesFilters
                    :title="plan.name"
                    :description="
                        period
                            ? 'Compras · ' + selected.name
                            : 'Compras de todas as periodicidades'
                    "
                    :filters="filters"
                    :base-url="planSales.url(routeArgs)"
                    :recent-url="
                        planSales.url(routeArgs, { query: recentPeriod })
                    "
                    :export-url="exportExcel.url({ query: filters })"
                    export-label="Exportar relatório completo"
                />
                <SalesComparisonPanel
                    :total="selected"
                    :buyers="selected.companies_count"
                    :comparison="
                        previousPeriod && selected.comparison
                            ? {
                                  ...previousPeriod,
                                  total: selected.comparison,
                              }
                            : null
                    "
                />
                <SubscriptionRevenueChart
                    :trend="selected.trend"
                    :breakdown="selected.breakdown"
                    :scope="
                        period ? plan.name + ' · ' + selected.name : plan.name
                    "
                />
                <section aria-labelledby="period-sales">
                    <h2
                        id="period-sales"
                        class="text-base font-semibold text-[var(--ui-ink)]"
                    >
                        Compras por periodicidade
                    </h2>
                    <p class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                        Só a primeira subscrição paga de cada empresa conta como
                        nova, independentemente do plano. Seleccione o número de
                        empresas para filtrar a lista de compradores.
                    </p>
                    <PlanSalesTable
                        :rows="rows"
                        :filters="filters"
                        :plan-id="plan.public_id"
                        :selected="selected.public_id"
                    />
                </section>
                <SalesBuyers
                    v-if="selected.companies_count"
                    :companies="companies"
                    :page-url="pageUrl"
                    :period-label="period ? selected.name : undefined"
                />
                <EmptyState
                    v-else
                    :icon="Building2"
                    title="Sem compras nesta selecção."
                    description="Altere as datas ou a periodicidade para consultar outras compras."
                />
            </div>
        </div>
    </AppLayout>
</template>
