<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CircleCheck, CircleDashed, CircleX } from '@lucide/vue';
import { computed, ref } from 'vue';
import ChartBars from '@/components/charts/ChartBars.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import ChartLegend from '@/components/charts/ChartLegend.vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import StatTile from '@/components/charts/StatTile.vue';
import SelectInput from '@/components/SelectInput.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { axisAmount } from '@/lib/chart-axis';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { change } from '@/lib/today-trend';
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

function changePeriod(value: string): void {
    selectedPeriod.value = value;
    router.get(
        '/analises',
        { period: value },
        { preserveState: true, replace: true },
    );
}

const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const compactFormatter = new Intl.NumberFormat('pt-AO', {
    notation: 'compact',
    maximumFractionDigits: 1,
});

/** Cents only when there are any: "10 082 616", not "10 082 616,00". */
function figure(minor: number): string {
    return new Intl.NumberFormat('pt-AO', {
        minimumFractionDigits: minor % 100 === 0 ? 0 : 2,
        maximumFractionDigits: 2,
    }).format(minor / 100);
}

const billedChange = computed(() =>
    change(props.summary.billed_minor, props.previousSummary.billed_minor),
);

/** Last month is over, so its last day is only a day; every other period ends today. */
const endsToday = computed(() => props.period.key !== 'last_month');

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
                  color: 'var(--viz-column-before)',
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
        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <header
                    class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
                >
                    <div>
                        <p class="sr-only">Fiscal</p>
                        <h1
                            class="text-[1.375rem] leading-[1.2] font-[650] tracking-[-0.025em] text-balance text-[var(--ui-ink)]"
                        >
                            Análises
                        </h1>
                        <p
                            class="mt-1.5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Cada número é mostrado contra
                            {{ period.comparison_label.toLowerCase() }}, para
                            que a variação signifique alguma coisa.
                        </p>
                    </div>

                    <div class="w-full sm:max-w-[15rem]">
                        <SelectInput
                            :model-value="selectedPeriod"
                            :options="periodOptions"
                            @update:model-value="
                                (value) => changePeriod(String(value))
                            "
                        />
                    </div>
                </header>

                <ChartFrame
                    title="Facturado"
                    :columns="[
                        'Período',
                        period.label,
                        period.comparison_label,
                    ]"
                    :rows="trendRows"
                    :empty="summary.document_count === 0"
                    empty-message="Nenhum documento emitido neste período."
                >
                    <template #lead>
                        <p
                            class="mt-2 numeric text-[2rem]/none font-[650] tracking-[-0.035em] text-[var(--ui-ink)] sm:text-[2.5rem]/none"
                        >
                            {{ figure(summary.billed_minor)
                            }}<span
                                class="ms-[0.5em] text-[0.4em] font-medium tracking-[-0.01em] text-[var(--ui-ink-3)]"
                                >{{ currencyLabel(currencyCode) }}</span
                            >
                        </p>
                        <p
                            class="mt-2.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                        >
                            <template v-if="billedChange">
                                <span
                                    :class="[
                                        'numeric font-semibold',
                                        billedChange.direction === 'up'
                                            ? 'text-[var(--ui-positive)]'
                                            : billedChange.direction === 'down'
                                              ? 'text-[var(--ui-critical)]'
                                              : 'text-[var(--ui-ink)]',
                                    ]"
                                    >{{ billedChange.label }}</span
                                >
                                em valor, com
                            </template>
                            {{
                                plural(
                                    summary.document_count,
                                    'documento',
                                    'documentos',
                                )
                            }}
                        </p>
                    </template>

                    <template #legend>
                        <ChartLegend :items="trendLegend" columns />
                    </template>

                    <ChartTrend
                        :points="trend"
                        :format="money"
                        :tick-format="axisAmount"
                        :series-label="period.label"
                        :comparison-label="period.comparison_label"
                        :highlight-last="endsToday"
                        :height="232"
                        columns
                    />
                </ChartFrame>

                <!-- One panel, two questions: what came in, and what the tax
                     return will say. Hairlines come from the gaps. -->
                <section
                    aria-label="Recebimentos e imposto"
                    class="overflow-clip rounded-2xl surface"
                >
                    <div
                        class="grid grid-cols-2 gap-px bg-[var(--ui-line)] lg:grid-cols-3 [&>*]:bg-[var(--surface-raised)]"
                    >
                        <StatTile
                            label="Recebido até hoje"
                            :value="figure(summary.paid_minor)"
                            :unit="currencyLabel(currencyCode)"
                            :current="summary.paid_minor"
                            :previous="previousSummary.paid_minor"
                            :comparison-label="period.comparison_label"
                        />
                        <StatTile
                            label="Em dívida"
                            :value="figure(summary.outstanding_minor)"
                            :unit="currencyLabel(currencyCode)"
                            :current="summary.outstanding_minor"
                            :previous="previousSummary.outstanding_minor"
                            :comparison-label="period.comparison_label"
                            :higher-is-better="false"
                        />
                        <StatTile
                            label="Vencido"
                            :value="figure(summary.overdue_minor)"
                            :unit="currencyLabel(currencyCode)"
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
                                summary.overdue_count > 0
                                    ? `em ${plural(summary.overdue_count, 'documento', 'documentos')}`
                                    : undefined
                            "
                        />
                        <StatTile
                            label="Base tributável"
                            :value="figure(summary.net_minor)"
                            :unit="currencyLabel(currencyCode)"
                            :current="summary.net_minor"
                            :previous="previousSummary.net_minor"
                            :comparison-label="period.comparison_label"
                            :higher-is-better="null"
                        />
                        <StatTile
                            label="IVA liquidado"
                            :value="figure(summary.tax_minor)"
                            :unit="currencyLabel(currencyCode)"
                            :current="summary.tax_minor"
                            :previous="previousSummary.tax_minor"
                            :comparison-label="period.comparison_label"
                            :higher-is-better="null"
                        />
                        <StatTile
                            label="Notas de crédito"
                            :value="figure(summary.credited_minor)"
                            :unit="currencyLabel(currencyCode)"
                            :current="summary.credited_minor"
                            :previous="previousSummary.credited_minor"
                            :comparison-label="period.comparison_label"
                            :higher-is-better="false"
                        />
                    </div>
                </section>

                <div class="grid gap-6 lg:grid-cols-2">
                    <ChartFrame
                        title="Principais clientes"
                        subtitle="Quem mais facturou neste período."
                        :columns="['Cliente', 'Documentos', 'Facturado']"
                        :rows="customerRows"
                        :empty="topCustomers.length === 0"
                    >
                        <ChartBars
                            :bars="topCustomers"
                            :format="compactMoney"
                        />
                    </ChartFrame>

                    <div class="flex min-w-0 flex-col gap-6">
                        <ChartFrame
                            title="Por tipo de documento"
                            subtitle="Onde está o valor emitido."
                            :columns="['Tipo', 'Quantidade', 'Valor']"
                            :rows="mixRows"
                            :empty="typeMix.length === 0"
                        >
                            <ChartBars
                                :bars="typeMix"
                                :format="compactMoney"
                                shares
                            />
                        </ChartFrame>
                        <section
                            class="viz flex grow flex-col overflow-clip rounded-2xl surface"
                        >
                            <header class="px-5 pt-5">
                                <h2
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    Operação
                                </h2>
                                <p
                                    class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    Se os documentos chegam à AGT, e o que ficou
                                    por fechar.
                                </p>
                            </header>

                            <div class="p-5">
                                <div
                                    v-if="operations.submissions_total === 0"
                                    class="text-sm/6 text-[var(--ui-ink-3)]"
                                >
                                    Nenhuma comunicação à AGT neste período.
                                </div>

                                <ul v-else class="space-y-3">
                                    <li
                                        v-for="entry in submissionHealth"
                                        :key="entry.label"
                                        class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1"
                                    >
                                        <p
                                            class="inline-flex min-w-0 items-center gap-2 text-sm text-[var(--ui-ink-2)]"
                                        >
                                            <component
                                                :is="entry.icon"
                                                :class="[
                                                    entry.text,
                                                    'size-4 shrink-0',
                                                ]"
                                                aria-hidden="true"
                                            />
                                            {{ entry.label }}
                                        </p>
                                        <p
                                            class="numeric text-sm font-medium text-[var(--ui-ink)]"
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
                                class="mt-auto grid grid-cols-2 gap-px border-t border-[var(--ui-line)] bg-[var(--ui-line)] [&>*]:bg-[var(--surface-raised)]"
                            >
                                <StatTile
                                    label="Aceitação AGT"
                                    :value="
                                        operations.acceptance_rate === null
                                            ? '—'
                                            : `${operations.acceptance_rate}%`
                                    "
                                    :detail="
                                        operations.median_seconds_to_settle ===
                                        null
                                            ? 'sem respostas ainda'
                                            : `resposta em ${duration(operations.median_seconds_to_settle)}, normalmente`
                                    "
                                />
                                <StatTile
                                    label="Rascunhos por fechar"
                                    :value="String(operations.drafts_open)"
                                    detail="em qualquer data"
                                />
                                <StatTile
                                    label="Clientes activos"
                                    :value="String(operations.active_customers)"
                                    detail="na ficha de clientes"
                                />
                                <StatTile
                                    label="Valor em armazém"
                                    :value="
                                        figure(operations.stock_value_minor)
                                    "
                                    :unit="currencyLabel(currencyCode)"
                                    :detail="
                                        operations.stock_low_count > 0
                                            ? `${plural(operations.stock_low_count, 'artigo', 'artigos')} abaixo do mínimo`
                                            : 'nada abaixo do mínimo'
                                    "
                                />
                            </div>
                        </section>
                    </div>
                </div>

                <p class="text-xs/5 text-[var(--ui-ink-3)]">
                    Valores limitados à moeda da empresa. Saldos e recebimentos
                    representam o estado actual das facturas seleccionadas, não
                    um saldo histórico nem o movimento bancário do período.
                </p>
            </div>
        </div>
    </AppLayout>
</template>
