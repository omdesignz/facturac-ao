<script setup lang="ts">
import { computed, ref } from 'vue';
import SubscriptionBreakdownPanel from '@/components/billing/SubscriptionBreakdownPanel.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import ChartLegend from '@/components/charts/ChartLegend.vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import SelectInput from '@/components/SelectInput.vue';
import { axisAmount } from '@/lib/chart-axis';
import { formatMinor, trendLabels, trendSubtitle } from '@/lib/packages';
import type {
    PlanSales,
    SubscriptionTrend,
    SubscriptionBreakdown,
} from '@/lib/packages';

const props = defineProps<{
    trend: SubscriptionTrend | null;
    plans?: PlanSales[];
    scope?: string;
    breakdown?: SubscriptionBreakdown;
}>();

const planId = ref('all');
const options = computed(() => [
    { value: 'all', label: 'Todos os planos' },
    ...(props.plans ?? []).map((plan) => ({
        value: plan.public_id,
        label: plan.name,
        hint:
            props.plans?.filter((item) => item.name === plan.name).length !== 1
                ? plan.public_id.slice(-8)
                : undefined,
    })),
]);
const selected = computed(() =>
    props.plans?.find((plan) => plan.public_id === planId.value),
);
const totals = computed(() => selected.value?.breakdown ?? props.breakdown);
const current = computed(() =>
    selected.value ? selected.value.trend : props.trend,
);
const points = computed(() => {
    const trend = current.value;

    if (!trend) {
        return [];
    }

    return trend.points.map((point) => ({
        ...trendLabels(trend.granularity, point.from, point.to),
        value: point.new_revenue_minor,
        comparison: point.renewal_revenue_minor,
    }));
});
const amount = (value: number) => formatMinor(value) + ' Kz';
const rows = computed(() =>
    points.value.map((point) => [
        point.detail,
        amount(point.value),
        amount(point.comparison),
    ]),
);
const legend = computed(() => [
    {
        label:
            'Novas subscrições · ' +
            amount(points.value.reduce((sum, point) => sum + point.value, 0)),
        color: 'var(--viz-series-1)',
    },
    {
        label:
            'Renovações · ' +
            amount(
                points.value.reduce((sum, point) => sum + point.comparison, 0),
            ),
        color: 'var(--viz-series-2)',
    },
]);
</script>

<template>
    <ChartFrame
        title="Receita de novas subscrições e renovações"
        class="staff-plan-chart"
        :subtitle="[scope, trendSubtitle(current)].filter(Boolean).join(' · ')"
        :columns="['Período', 'Novas subscrições', 'Renovações']"
        :rows="rows"
        :empty="!points.length"
        empty-message="Sem subscrições pagas nesta selecção."
    >
        <template #lead>
            <SubscriptionBreakdownPanel v-if="totals" :breakdown="totals" />
            <ChartLegend
                v-else-if="points.length"
                class="tabular-nums"
                :items="legend"
                columns
            />
        </template>
        <template v-if="plans?.length" #legend>
            <SelectInput
                v-model="planId"
                :options="options"
                aria-label="Plano do gráfico de subscrições"
                class="w-44"
                size="sm"
            />
        </template>
        <ChartTrend
            :points="points"
            :format="amount"
            :tick-format="axisAmount"
            series-label="Novas subscrições"
            comparison-label="Renovações"
            style="
                --viz-primary: var(--viz-series-1);
                --viz-comparison: var(--viz-series-2);
            "
            columns
            grouped-columns
        />
    </ChartFrame>
</template>
