<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ArrowRight,
    CircleCheck,
    CircleDashed,
    CircleX,
    FileSpreadsheet,
    FileClock,
    Files,
    Package,
    Send,
    Timer,
    Users,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import ChartBars from '@/components/charts/ChartBars.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import ChartLegend from '@/components/charts/ChartLegend.vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import StatTile from '@/components/charts/StatTile.vue';
import EmptyState from '@/components/EmptyState.vue';
import SelectInput from '@/components/SelectInput.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { axisAmount } from '@/lib/chart-axis';
import { displayDate } from '@/lib/dates';
import { formatMinor } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { index as analytics } from '@/routes/analytics';
import { index as transactionReports } from '@/routes/transaction-reports';
import type { SelectOption } from '@/types/select';

interface Summary {
    billed_minor: number;
    credited_minor: number;
    paid_minor: number;
    outstanding_minor: number;
    overdue_minor: number;
    overdue_count: number;
    document_count: number;
    tax_minor: number;
    net_minor: number;
}

const props = defineProps<{
    period: {
        key: string;
        label: string;
        comparison_label: string;
        start: string;
        end: string;
    };
    periods: { value: string; label: string }[];
    summary: Summary;
    previousSummary: Summary;
    trend: { label: string; value: number; comparison: number }[];
    topCustomers: { label: string; value: number; detail: string }[];
    typeMix: { label: string; value: number; detail: string; slot: number }[];
    operations: {
        submissions_total: number;
        submissions_accepted: number;
        submissions_failed: number;
        submissions_pending: number;
        acceptance_rate: number | null;
        median_seconds_to_settle: number | null;
        drafts_open: number;
        active_customers: number;
        tracked_items: number;
        stock_value_minor: number;
        stock_low_count: number;
    };
    currencyCode: string;
}>();

const selectedPeriod = ref(props.period.key);

const periodOptions = computed<SelectOption[]>(() => props.periods);
const canExpandPeriod = computed(
    () =>
        selectedPeriod.value !== 'last_12_months' &&
        props.periods.some((option) => option.value === 'last_12_months'),
);

function changePeriod(value: string): void {
    selectedPeriod.value = value;
    router.get(
        analytics.url(),
        { period: value },
        { preserveState: true, replace: true },
    );
}

const dates = computed(() => ({
    from: props.period.start.slice(0, 10),
    to: props.period.end.slice(0, 10),
}));
const periodLabel = computed(() =>
    [dates.value.from, dates.value.to].map(displayDate).join(' – '),
);
const unit = computed(() => currencyLabel(props.currencyCode));
function amount(minor: number): string {
    return (minor < 0 ? '−' : '') + formatMinor(Math.abs(minor));
}

const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const compactFormatter = new Intl.NumberFormat('pt-AO', {
    notation: 'compact',
    maximumFractionDigits: 1,
});

function money(minor: number): string {
    return `${moneyFormatter.format(minor / 100)} ${currencyLabel(props.currencyCode)}`;
}

function compactMoney(minor: number): string {
    return `${compactFormatter.format(minor / 100)} ${currencyLabel(props.currencyCode)}`;
}

function duration(seconds: number | null): string {
    if (seconds === null) {
        return '—';
    }

    if (seconds < 90) {
        return `${seconds} s`;
    }

    const minutes = Math.round(seconds / 60);

    return minutes < 90 ? `${minutes} min` : `${Math.round(minutes / 60)} h`;
}

/** The comparison is only named when it was drawn: a period with nothing before it has no second line. */
const trendLegend = computed(() => [
    { label: props.period.label, color: 'var(--viz-primary)' },
    ...(props.trend.some((point) => point.comparison > 0)
        ? [
              {
                  label: props.period.comparison_label,
                  color: 'var(--viz-comparison)',
                  muted: true,
              },
          ]
        : []),
]);

const trendRows = computed(() =>
    props.trend.map((point) => [
        point.label,
        money(point.value),
        money(point.comparison),
    ]),
);

const customerRows = computed(() =>
    props.topCustomers.map((entry) => [
        entry.label,
        entry.detail,
        money(entry.value),
    ]),
);

const mixRows = computed(() =>
    props.typeMix.map((entry) => [
        entry.label,
        entry.detail,
        money(entry.value),
    ]),
);

/** Status marks always ship with an icon and a label, never colour alone. */
const submissionHealth = computed(() => [
    {
        label: 'Aceites pela AGT',
        value: props.operations.submissions_accepted,
        icon: CircleCheck,
        colour: 'var(--viz-good)',
        text: 'text-emerald-700 dark:text-emerald-400',
    },
    {
        label: 'Em curso',
        value: props.operations.submissions_pending,
        icon: CircleDashed,
        colour: 'var(--viz-warning)',
        text: 'text-amber-700 dark:text-amber-400',
    },
    {
        label: 'Recusadas ou falhadas',
        value: props.operations.submissions_failed,
        icon: CircleX,
        colour: 'var(--viz-critical)',
        text: 'text-rose-700 dark:text-rose-400',
    },
]);
</script>

<template>
    <AppLayout>
        <Head title="Análises" />
        <div class="page-shell px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
            <div class="@container/report min-w-0 space-y-7">
                <header
                    class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center"
                >
                    <div>
                        <h1>Análises</h1>
                        <p
                            class="mt-1.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            {{ periodLabel }} · Comparação com
                            {{ period.comparison_label.toLowerCase() }}
                        </p>
                    </div>
                    <div class="flex min-w-0 flex-wrap items-center gap-3">
                        <SelectInput
                            class="min-w-0 flex-1 lg:min-w-48"
                            aria-label="Período de análise"
                            size="sm"
                            :model-value="selectedPeriod"
                            :options="periodOptions"
                            @update:model-value="
                                (value) => changePeriod(String(value))
                            "
                        />
                        <AppButton
                            :href="transactionReports.url({ query: dates })"
                            aria-label="Exportar transacções"
                            class="max-sm:size-[2.625rem] max-sm:px-0"
                        >
                            <FileSpreadsheet
                                class="size-4"
                                aria-hidden="true"
                            /><span class="max-sm:sr-only">Exportar</span>
                        </AppButton>
                    </div>
                </header>
                <section
                    aria-label="Resumo do período"
                    class="grid grid-cols-2 gap-x-4 gap-y-6 pt-0.5 sm:gap-x-6 @min-[44rem]/report:grid-cols-4"
                >
                    <StatTile
                        label="Facturado"
                        :unit="unit"
                        :value="amount(summary.billed_minor)"
                        :current="summary.billed_minor"
                        :previous="previousSummary.billed_minor"
                        :previous-value="
                            amount(previousSummary.billed_minor) + ' ' + unit
                        "
                    />
                    <StatTile
                        label="Recebido até hoje"
                        :unit="unit"
                        :value="amount(summary.paid_minor)"
                        :tone="summary.paid_minor > 0 ? 'good' : 'neutral'"
                        :current="summary.paid_minor"
                        :previous="previousSummary.paid_minor"
                        :previous-value="
                            amount(previousSummary.paid_minor) + ' ' + unit
                        "
                    />
                    <StatTile
                        label="IVA liquidado"
                        :unit="unit"
                        :value="amount(summary.tax_minor)"
                        :current="summary.tax_minor"
                        :previous="previousSummary.tax_minor"
                        :previous-value="
                            amount(previousSummary.tax_minor) + ' ' + unit
                        "
                    />
                    <StatTile
                        label="Documentos"
                        :value="String(summary.document_count)"
                        :current="summary.document_count"
                        :previous="previousSummary.document_count"
                        :previous-value="String(previousSummary.document_count)"
                    />
                </section>

                <div
                    class="grid min-w-0 gap-6 border-t border-[var(--ui-hairline)] pt-7 @min-[52rem]/report:grid-cols-[minmax(0,1.92fr)_minmax(19rem,1fr)]"
                >
                    <ChartFrame
                        flush
                        title="Evolução da facturação"
                        class="dash-chart"
                        :columns="[
                            'Período',
                            period.label,
                            period.comparison_label,
                        ]"
                        :rows="trendRows"
                        :empty="
                            summary.document_count === 0 &&
                            trendLegend.length === 1
                        "
                        empty-message="Nenhum documento emitido neste período."
                    >
                        <template v-if="canExpandPeriod" #empty>
                            <button
                                type="button"
                                class="inline-flex min-h-8 items-center gap-1.5 rounded-md px-2 text-[0.8125rem] font-medium text-blue-700 underline-offset-4 focus-ring hover:underline dark:text-blue-400"
                                @click="changePeriod('last_12_months')"
                            >
                                Ver os últimos 12 meses
                                <ArrowRight
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                            </button>
                        </template>
                        <template
                            v-if="
                                summary.document_count || trendLegend.length > 1
                            "
                            #legend
                        >
                            <ChartLegend :items="trendLegend" />
                        </template>

                        <ChartTrend
                            smooth
                            highlight-last
                            :height="234"
                            :points="trend"
                            :format="money"
                            :tick-format="axisAmount"
                            :series-label="period.label"
                            :comparison-label="
                                trendLegend.length > 1
                                    ? period.comparison_label
                                    : undefined
                            "
                        />
                    </ChartFrame>

                    <section
                        class="min-w-0 border-t border-[var(--ui-hairline)] pt-6 @min-[52rem]/report:border-s @min-[52rem]/report:border-t-0 @min-[52rem]/report:ps-6 @min-[52rem]/report:pt-0"
                    >
                        <h2
                            class="pt-1.5 pb-1 text-[0.9375rem] font-semibold tracking-[-0.02em]"
                        >
                            Saldos e impostos
                        </h2>
                        <div class="grid divide-y divide-[var(--ui-line)]">
                            <StatTile
                                row
                                label="Em dívida"
                                :unit="unit"
                                :value="amount(summary.outstanding_minor)"
                                :current="summary.outstanding_minor"
                                :previous="previousSummary.outstanding_minor"
                                :comparison-label="period.comparison_label"
                                :higher-is-better="false"
                                :tone="
                                    summary.outstanding_minor > 0
                                        ? 'warning'
                                        : 'neutral'
                                "
                            />
                            <StatTile
                                row
                                label="Vencido"
                                :unit="unit"
                                :value="amount(summary.overdue_minor)"
                                :current="summary.overdue_minor"
                                :previous="previousSummary.overdue_minor"
                                :comparison-label="period.comparison_label"
                                :higher-is-better="false"
                                :tone="
                                    summary.overdue_minor > 0
                                        ? 'critical'
                                        : 'neutral'
                                "
                                :detail="
                                    plural(
                                        summary.overdue_count,
                                        'documento',
                                        'documentos',
                                    )
                                "
                            />
                            <StatTile
                                row
                                label="Notas de crédito"
                                :unit="unit"
                                :value="amount(summary.credited_minor)"
                                :current="summary.credited_minor"
                                :previous="previousSummary.credited_minor"
                                :comparison-label="period.comparison_label"
                                :higher-is-better="false"
                            />
                            <StatTile
                                row
                                label="Base tributável"
                                :unit="unit"
                                :value="amount(summary.net_minor)"
                                :current="summary.net_minor"
                                :previous="previousSummary.net_minor"
                                :comparison-label="period.comparison_label"
                            />
                        </div>
                    </section>
                </div>
                <div
                    class="grid gap-x-12 gap-y-7 @min-[46rem]/report:grid-cols-2"
                >
                    <ChartFrame
                        flush
                        class="border-t border-[var(--ui-hairline)] pt-6"
                        title="Principais clientes"
                        subtitle="Clientes com maior valor facturado."
                        :columns="['Cliente', 'Documentos', 'Facturado']"
                        :rows="customerRows"
                        :empty="topCustomers.length === 0"
                        empty-size="inline"
                        :empty-icon="Users"
                        empty-message="Sem clientes com facturação neste período."
                    >
                        <ChartBars
                            :bars="topCustomers"
                            :format="compactMoney"
                        />
                    </ChartFrame>

                    <ChartFrame
                        flush
                        class="border-t border-[var(--ui-hairline)] pt-6"
                        title="Por tipo de documento"
                        subtitle="Peso de cada tipo no valor emitido."
                        :columns="['Tipo', 'Quantidade', 'Valor']"
                        :rows="mixRows"
                        :empty="typeMix.length === 0"
                        empty-size="inline"
                        :empty-icon="Files"
                        empty-message="Sem documentos para comparar."
                    >
                        <ChartBars
                            :bars="typeMix"
                            :format="compactMoney"
                            shares
                        />
                    </ChartFrame>
                </div>

                <section class="viz border-t border-[var(--ui-hairline)] pt-6">
                    <header>
                        <h2
                            class="text-[0.9375rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]"
                        >
                            Operação
                        </h2>
                        <p
                            class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Estado das comunicações à AGT e actividade da
                            empresa.
                        </p>
                    </header>

                    <div class="py-5">
                        <EmptyState
                            v-if="operations.submissions_total === 0"
                            size="inline"
                            :icon="Send"
                            title="Nenhuma comunicação à AGT neste período."
                        />

                        <ul v-else class="space-y-3">
                            <li
                                v-for="entry in submissionHealth"
                                :key="entry.label"
                                class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1"
                            >
                                <p
                                    class="inline-flex min-w-0 items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300"
                                >
                                    <component
                                        :is="entry.icon"
                                        :class="[entry.text, 'size-4 shrink-0']"
                                        aria-hidden="true"
                                    />
                                    {{ entry.label }}
                                </p>
                                <p
                                    class="numeric text-sm font-medium text-zinc-950 dark:text-white"
                                >
                                    {{ entry.value }}
                                </p>
                                <div
                                    class="col-span-2 h-1.5 w-full overflow-clip rounded-[2px] bg-[var(--ui-chart-bar)]/60"
                                    aria-hidden="true"
                                >
                                    <div
                                        class="h-full rounded-s-[1px] rounded-e-full transition-[width] duration-300 ease-out motion-reduce:transition-none"
                                        :style="{
                                            width: `${(entry.value / Math.max(1, operations.submissions_total)) * 100}%`,
                                            background: entry.colour,
                                        }"
                                    />
                                </div>
                            </li>
                        </ul>
                    </div>

                    <div
                        class="grid grid-cols-2 gap-6 border-t border-[var(--ui-hairline)] pt-6 @min-[44rem]/report:grid-cols-4"
                    >
                        <div class="min-w-0">
                            <p
                                class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                            >
                                Aceitação AGT
                            </p>
                            <p
                                class="mt-2 text-xl font-semibold text-zinc-950 lining-nums dark:text-white"
                            >
                                {{
                                    operations.acceptance_rate === null
                                        ? '—'
                                        : `${operations.acceptance_rate}%`
                                }}
                            </p>
                            <p
                                class="mt-1 inline-flex flex-wrap items-center gap-1.5 text-xs text-[var(--ui-ink-3)]"
                            >
                                <Timer class="size-3.5" aria-hidden="true" />
                                mediana
                                {{
                                    duration(
                                        operations.median_seconds_to_settle,
                                    )
                                }}
                            </p>
                        </div>

                        <div class="min-w-0">
                            <p
                                class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                            >
                                Rascunhos por fechar
                            </p>
                            <p
                                class="mt-2 text-xl font-semibold text-zinc-950 lining-nums dark:text-white"
                            >
                                {{ operations.drafts_open }}
                            </p>
                            <p
                                class="mt-1 inline-flex flex-wrap items-center gap-1.5 text-xs text-[var(--ui-ink-3)]"
                            >
                                <FileClock
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                em qualquer data
                            </p>
                        </div>

                        <div class="min-w-0">
                            <p
                                class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                            >
                                Clientes activos
                            </p>
                            <p
                                class="mt-2 text-xl font-semibold text-zinc-950 lining-nums dark:text-white"
                            >
                                {{ operations.active_customers }}
                            </p>
                            <p
                                class="mt-1 inline-flex flex-wrap items-center gap-1.5 text-xs text-[var(--ui-ink-3)]"
                            >
                                <Users class="size-3.5" aria-hidden="true" />
                                na ficha de clientes
                            </p>
                        </div>

                        <div class="min-w-0">
                            <p
                                class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                            >
                                Valor em armazém
                            </p>
                            <p
                                class="mt-2 text-xl font-semibold text-zinc-950 lining-nums dark:text-white"
                            >
                                {{ compactMoney(operations.stock_value_minor) }}
                            </p>
                            <p
                                :class="[
                                    operations.stock_low_count > 0
                                        ? 'text-amber-700 dark:text-amber-400'
                                        : 'text-zinc-500 dark:text-zinc-400',
                                    'mt-1 inline-flex items-center gap-1.5 text-xs',
                                ]"
                            >
                                <Package class="size-3.5" aria-hidden="true" />
                                {{ operations.stock_low_count }} abaixo do
                                mínimo
                            </p>
                        </div>
                    </div>
                </section>

                <p class="text-xs/5 text-zinc-500 dark:text-zinc-400">
                    Valores limitados à moeda da empresa. Saldos e recebimentos
                    representam o estado actual das facturas seleccionadas, não
                    um saldo histórico nem o movimento bancário do período.
                </p>
            </div>
        </div>
    </AppLayout>
</template>
