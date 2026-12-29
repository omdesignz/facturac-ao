<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowDownRight,
    ArrowUpRight,
    Inbox,
    Moon,
    Plus,
    Sun,
} from '@lucide/vue';
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import CompanySetupProgress from '@/components/CompanySetupProgress.vue';
import type { SetupProgress } from '@/components/CompanySetupProgress.vue';
import CustomerStatement from '@/components/dashboard/CustomerStatement.vue';
import type { Collections } from '@/components/dashboard/CustomerStatement.vue';
import DocumentAllowance from '@/components/dashboard/DocumentAllowance.vue';
import DocumentBalanceOverview from '@/components/dashboard/DocumentBalanceOverview.vue';
import type { DocumentOverview } from '@/components/dashboard/DocumentBalanceOverview.vue';
import MonthlyExpenses from '@/components/dashboard/MonthlyExpenses.vue';
import type { PurchaseSummary } from '@/components/dashboard/MonthlyExpenses.vue';
import RecentSales from '@/components/dashboard/RecentSales.vue';
import type { Sale } from '@/components/dashboard/RecentSales.vue';
import SetupGuideLink from '@/components/dashboard/SetupGuideLink.vue';
import type { PayableSummary } from '@/components/dashboard/UpcomingPayables.vue';
import UpcomingPayables from '@/components/dashboard/UpcomingPayables.vue';
import ReminderDialog from '@/components/ReminderDialog.vue';
import TodayDecisions from '@/components/TodayDecisions.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { axisAmount } from '@/lib/chart-axis';
import { useCanPrepareDocuments } from '@/lib/navigation';
import { relativeTime } from '@/lib/relative-time';
import { quantity } from '@/lib/supply';
import { decisionsFor } from '@/lib/today-decisions';
import { dashboard } from '@/routes';
import { inbox } from '@/routes/agt';
import { index as agtSubmissions } from '@/routes/agt/submissions';
import { index as debtsIndex } from '@/routes/debts';
import { index as documentsIndex } from '@/routes/documents';
import { index as importIndex } from '@/routes/imports';
import { create as invoiceCreate } from '@/routes/invoices';
import { index as stockIndex } from '@/routes/stock';
import { show as supply } from '@/routes/supply';

interface CompanyReadiness {
    configured: boolean;
    status: string;
    status_label: string;
}

interface AgtReadiness {
    configured: boolean;
    verified: boolean;
    status: string;
    status_label: string;
}

interface Kpis {
    billed_today_minor: number;
    billed_last_week_minor: number;
    issued_today: number;
    credit_notes_today: number;
    valid_today: number;
    pending_today: number;
    invalid_today: number;
    attention_count: number;
    outstanding_minor: number;
    overdue_minor: number;
    overdue_count: number;
}

interface Review {
    attention_count: number;
    in_flight_count: number;
    overdue_count: number;
    drafts_open: number;
}

interface TrendDay {
    date: string;
    billed_minor: number;
}

const props = defineProps<{
    companyReadiness: CompanyReadiness;
    setupProgress: SetupProgress;
    setupGuideUrl: string | null;
    simplifiedVat: {
        month: string;
        previous: string;
        next: string | null;
        received: number;
        review: number;
        count: number;
        estimate: number;
    } | null;
    agtReadiness: AgtReadiness;
    now: string;
    currencyCode: string;
    kpis: Kpis | null;
    documentOverview?: DocumentOverview | null;
    /** The latest document that needs a hand, or simply the latest one; null before the first. */
    focus: {
        reason: 'invalid' | 'contingency' | 'overdue' | 'latest';
        document_no: string | null;
        agt_message: string | null;
    } | null;
    review: Review | null;
    collections?: Collections | null;
    trend?: TrendDay[] | null;
    recentSales?: Sale[];
    monthlyExpenses?: PurchaseSummary | null;
    upcomingPayables?: PayableSummary | null;
    /** Viewers may read the ledger, but reminders are not theirs to prepare. */
    canRemindCustomers: boolean;
    lowStock?: {
        name: string;
        quantity: number;
        unit: string;
        scale?: number;
        supply?: string | null;
        suppliers?: number;
        place?: string;
        establishment?: string;
    } | null;
}>();

/** The customer whose reminder is being read before it goes out. */
const reminderFor = ref<{ public_id: string; name: string } | null>(null);
const reminderOpen = ref(false);

function openReminder(customer: { public_id: string; name: string }): void {
    reminderFor.value = customer;
    reminderOpen.value = true;
}

/** What needs a decision today, worked out from figures this page already has. */
const decisions = computed(() =>
    decisionsFor(
        {
            ...props,
            lowStock: props.lowStock
                ? {
                      ...props.lowStock,
                      quantity: quantity(
                          props.lowStock.quantity,
                          props.lowStock.scale ?? 0,
                      ),
                  }
                : null,
            collections: props.canRemindCustomers ? props.collections : null,
        },
        {
            fiscal: agtSubmissions.url(),
            documents: documentsIndex.url({ query: { status: 'attention' } }),
            stock: stockIndex.url({
                query: { low: '1', establishment: props.lowStock?.place },
            }),
            suppliers: props.lowStock?.supply
                ? supply.url(props.lowStock.supply, {
                      query: { place: props.lowStock.place },
                  })
                : undefined,
        },
    ),
);

const page = usePage();
const allowanceWarning = computed(() => {
    const usage = page.props.subscriptionAccess?.document_usage;

    return usage?.near_limit || usage?.remaining === 0;
});

/** Everything on this page is read in the business's own timezone. */
const TIMEZONE = 'Africa/Luanda';

const nowDate = computed(() => new Date(props.now));

/** Hydrate from the report time, then follow the Luanda clock across idle tabs. */
const hourInLuanda = new Intl.DateTimeFormat('en-GB', {
    hour: '2-digit',
    hourCycle: 'h23',
    timeZone: TIMEZONE,
});
const clock = ref(nowDate.value);
const daytime = computed(() => {
    const hour = Number(hourInLuanda.format(clock.value));

    return hour >= 6 && hour < 18;
});
let nextHour: number | undefined;

function refreshClock(): void {
    window.clearTimeout(nextHour);

    if (!document.hidden) {
        clock.value = new Date();
        nextHour = window.setTimeout(
            refreshClock,
            3_600_000 - (clock.value.getTime() % 3_600_000),
        );
    }
}

onMounted(() => {
    refreshClock();
    document.addEventListener('visibilitychange', refreshClock);
    window.addEventListener('pageshow', refreshClock);
});
onBeforeUnmount(() => {
    window.clearTimeout(nextHour);
    document.removeEventListener('visibilitychange', refreshClock);
    window.removeEventListener('pageshow', refreshClock);
});

const dateLine = computed(() => {
    const day = new Intl.DateTimeFormat('pt-AO', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: TIMEZONE,
    }).format(nowDate.value);

    return `${day.charAt(0).toUpperCase()}${day.slice(1)}`;
});

/** Keep the same five steps on Hoje, the company profile and Ligação AGT. */
const showSetup = computed(
    () =>
        !props.companyReadiness.configured ||
        (!props.focus &&
            !props.setupProgress.production_ready &&
            canCheckInbox.value),
);
const showFigures = computed(
    () => props.companyReadiness.configured && props.kpis,
);

function plural(count: number, one: string, many: string): string {
    return `${count} ${count === 1 ? one : many}`;
}

/** Whole kwanzas with the locale's grouping; the centimos live on the document. */
function formatAmount(minor: number): string {
    return new Intl.NumberFormat('pt-AO', {
        maximumFractionDigits: 0,
    }).format(Math.round(minor / 100));
}

const vatCurrency = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function headlineAmount(minor: number): string {
    if (Math.abs(minor) >= 10_000_000_000) {
        return (
            new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1 }).format(
                minor / 100_000_000,
            ) + ' M'
        );
    }

    return formatAmount(minor);
}

const canCheckInbox = computed(
    () =>
        !page.props.impersonation &&
        ['owner', 'administrator'].includes(
            page.props.auth.workspaces.find((w) => w.current)?.role ?? '',
        ),
);

const currencyLabel = computed(() =>
    props.currencyCode === 'AOA' ? 'Kz' : props.currencyCode,
);

/* ------------------------------------------------------------------ period */

const periods = [
    { days: 7, label: '7 dias' },
    { days: 30, label: '30 dias' },
] as const;

const periodDays = ref<7 | 30>(30);

const periodTrend = computed(() =>
    (props.trend ?? []).slice(-periodDays.value),
);

function total(days: TrendDay[]): number {
    return days.reduce((sum, day) => sum + day.billed_minor, 0);
}

const billedInPeriod = computed(() => total(periodTrend.value));

const previousTrend = computed(() =>
    (props.trend ?? []).slice(-periodDays.value * 2, -periodDays.value),
);
const previousBilling = computed(() => total(previousTrend.value));
const change = computed(() => {
    if (
        previousTrend.value.length !== periodDays.value ||
        previousBilling.value <= 0
    ) {
        return null;
    }

    const amount =
        (billedInPeriod.value - previousBilling.value) / previousBilling.value;

    return {
        gain: amount >= 0,
        label: new Intl.NumberFormat('pt-AO', {
            style: 'percent',
            maximumFractionDigits: 1,
        }).format(Math.abs(amount)),
    };
});
const formatShortDate = (day: TrendDay) => {
    const date = new Date(day.date + 'T12:00:00+01:00');

    return (
        date.getUTCDate() +
        ' ' +
        [
            'jan',
            'fev',
            'mar',
            'abr',
            'mai',
            'jun',
            'jul',
            'ago',
            'set',
            'out',
            'nov',
            'dez',
        ][date.getUTCMonth()]
    );
};
const periodLabel = (days: TrendDay[]) =>
    days.length
        ? formatShortDate(days[0]) +
          ' – ' +
          formatShortDate(days[days.length - 1])
        : '';
const stats = computed(() => {
    const k = props.kpis;

    if (!k) {
        return [];
    }

    return [
        {
            label: 'Facturado hoje',
            href: documentsIndex.url({
                query: {
                    from: props.now.slice(0, 10),
                    to: props.now.slice(0, 10),
                },
            }),
            amount: k.billed_today_minor,
            detail: plural(k.issued_today, 'documento', 'documentos'),
        },
        {
            label: 'Por receber',
            href: debtsIndex.url(),
            amount: k.outstanding_minor,
            detail: props.collections
                ? plural(
                      props.collections.customer_count,
                      'cliente',
                      'clientes',
                  )
                : 'Saldo actual',
        },
        {
            label: 'Em atraso',
            href: debtsIndex.url(),
            amount: k.overdue_minor,
            detail:
                plural(k.overdue_count, 'documento', 'documentos') +
                ' de todos os meses',
        },
        {
            label: 'Vendas emitidas',
            href: documentsIndex.url({
                query: {
                    from: props.documentOverview?.from,
                    to: props.documentOverview?.to,
                },
            }),
            count: props.documentOverview?.issued ?? 0,
            detail: monthLabel.value,
        },
    ];
});

/* ---------------------------------------------------------------- activity */

const activity = computed(
    () => page.props.notifications?.recent?.slice(0, 5) ?? [],
);

const activityDot: Record<string, string> = {
    success: 'bg-[var(--ui-positive)]',
    critical: 'bg-[var(--ui-critical)]',
    warning: 'bg-[var(--ui-warning)]',
    neutral: 'bg-[var(--ui-ink-3)]',
};

/* ----------------------------------------------------------------- shared */

const card =
    'rounded-xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]';
const cardTitle =
    'text-[0.9375rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]';
const canPrepareDocuments = useCanPrepareDocuments();
const monthLabel = computed(() =>
    new Intl.DateTimeFormat('pt-AO', {
        month: 'long',
        timeZone: TIMEZONE,
    }).format(nowDate.value),
);
const periodRows = computed(() =>
    periodTrend.value.map((day, i) => {
        const earlier = previousTrend.value[i];

        return [
            formatShortDate(day),
            formatAmount(day.billed_minor) + ' ' + currencyLabel.value,
            earlier ? formatShortDate(earlier) : '—',
            earlier
                ? formatAmount(earlier.billed_minor) + ' ' + currencyLabel.value
                : '—',
        ];
    }),
);
const chartPoints = computed(() =>
    periodTrend.value.map((day, i) => ({
        label: formatShortDate(day),
        value: day.billed_minor,
        comparison: previousTrend.value[i]?.billed_minor,
        comparisonDate: previousTrend.value[i]
            ? formatShortDate(previousTrend.value[i])
            : undefined,
    })),
);
</script>

<template>
    <AppLayout>
        <Head title="Hoje" />
        <div class="today page-shell px-4 sm:px-6 lg:px-8">
            <header class="today-heading">
                <div class="today-date">
                    <h1 class="inline-flex items-center gap-2">
                        Hoje
                        <Sun
                            v-if="daytime"
                            class="size-[0.86em] shrink-0 text-amber-600 dark:text-amber-400 [&_circle]:fill-amber-400/30"
                            :stroke-width="1.8"
                            aria-hidden="true"
                        />
                        <Moon
                            v-else
                            class="size-[0.86em] shrink-0 fill-blue-400/15 text-blue-600 dark:text-blue-300"
                            :stroke-width="1.8"
                            aria-hidden="true"
                        />
                    </h1>
                    <time :datetime="now.slice(0, 10)">{{ dateLine }}</time>
                </div>
                <div class="today-actions">
                    <SetupGuideLink
                        v-if="!showSetup && setupGuideUrl"
                        :href="setupGuideUrl"
                        compact
                    />
                    <AppButton
                        v-else-if="!showSetup && showFigures && canCheckInbox"
                        size="sm"
                        variant="quiet"
                        :href="inbox.url({ query: { recebidas: 1 } })"
                    >
                        <Inbox class="size-4" aria-hidden="true" />Caixa AGT
                    </AppButton>
                    <AppButton
                        v-if="
                            canPrepareDocuments && companyReadiness.configured
                        "
                        class="max-sm:hidden"
                        variant="ink"
                        :href="invoiceCreate.url()"
                    >
                        <Plus class="size-4" aria-hidden="true" />Nova factura
                    </AppButton>
                </div>
            </header>

            <DocumentAllowance
                v-if="
                    allowanceWarning ||
                    !showFigures ||
                    !focus ||
                    !documentOverview
                "
                :compact="!allowanceWarning"
            />
            <CompanySetupProgress
                v-if="showSetup"
                on-dashboard
                :progress="setupProgress"
                :guide-url="setupGuideUrl"
                :taxpayer-key-state="agtReadiness.verified ? 'connected' : null"
            />

            <nav
                v-if="showFigures && kpis"
                class="today-metrics"
                aria-label="Resumo de vendas e cobranças"
            >
                <Link
                    v-for="stat in stats"
                    :key="stat.label"
                    :href="stat.href"
                    class="focus-ring"
                >
                    <span class="metric-label"
                        >{{ stat.label
                        }}<ArrowUpRight aria-hidden="true" class="size-3.5"
                    /></span>
                    <span
                        class="metric-amount"
                        :title="
                            stat.amount != null
                                ? vatCurrency.format(stat.amount / 100) +
                                  ' ' +
                                  currencyLabel
                                : undefined
                        "
                    >
                        <template v-if="stat.amount != null">
                            <span class="metric-exact">{{
                                headlineAmount(stat.amount)
                            }}</span>
                            <span class="metric-compact" aria-hidden="true">{{
                                Math.abs(stat.amount) >= 100000000
                                    ? axisAmount(stat.amount)
                                    : formatAmount(stat.amount)
                            }}</span>
                            <span class="metric-currency">{{
                                currencyLabel
                            }}</span>
                        </template>
                        <template v-else>{{
                            stat.count?.toLocaleString('pt-AO')
                        }}</template>
                    </span>
                    <span class="metric-detail">{{ stat.detail }}</span>
                </Link>
            </nav>

            <section
                v-if="simplifiedVat"
                aria-labelledby="vat-heading"
                :class="[card, 'space-y-4 p-5']"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="vat-heading" :class="cardTitle">
                        IVA · Regime Simplificado
                    </h2>
                    <nav
                        class="flex items-center gap-3 text-sm"
                        aria-label="Mês dos recebimentos"
                    >
                        <Link
                            :href="
                                dashboard.url({
                                    query: {
                                        vat_month: simplifiedVat.previous,
                                    },
                                })
                            "
                            preserve-scroll
                            class="underline focus-ring"
                            >Anterior</Link
                        >
                        <time :datetime="simplifiedVat.month">{{
                            new Date(
                                simplifiedVat.month + '-01T12:00:00Z',
                            ).toLocaleDateString('pt-AO', {
                                month: 'long',
                                year: 'numeric',
                                timeZone: 'Africa/Luanda',
                            })
                        }}</time>
                        <Link
                            v-if="simplifiedVat.next"
                            :href="
                                dashboard.url({
                                    query: { vat_month: simplifiedVat.next },
                                })
                            "
                            preserve-scroll
                            class="underline focus-ring"
                            >Seguinte</Link
                        >
                    </nav>
                </div>
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-xs text-[var(--ui-ink-2)]">
                            Recebido em produção ({{ simplifiedVat.count }}
                            documentos)
                        </dt>
                        <dd class="mt-1 numeric text-lg font-semibold">
                            {{
                                vatCurrency.format(simplifiedVat.received / 100)
                            }}
                            Kz
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[var(--ui-ink-2)]">
                            A rever · fora da estimativa
                        </dt>
                        <dd class="mt-1 numeric text-lg font-semibold">
                            {{ vatCurrency.format(simplifiedVat.review / 100) }}
                            Kz
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[var(--ui-ink-2)]">
                            Estimativa de 7% antes de deduções
                        </dt>
                        <dd class="mt-1 numeric text-lg font-semibold">
                            {{
                                vatCurrency.format(simplifiedVat.estimate / 100)
                            }}
                            Kz
                        </dd>
                    </div>
                </dl>
                <p class="text-xs leading-relaxed text-[var(--ui-ink-2)]">
                    Somamos FR, TV e RG em Kz pela data de pagamento. Separe
                    para revisão os documentos com arrendamento ou IVA cobrado.
                    Confirme adiantamentos, devoluções, retenções e deduções com
                    o contabilista. Esta estimativa não é uma declaração nem
                    acresce à factura.
                </p>
            </section>
            <div v-if="showFigures && !focus" class="flex flex-wrap gap-7">
                <section
                    v-if="!showSetup"
                    :class="[
                        card,
                        'grid min-w-0 flex-[999_1_33.75rem] place-items-center px-6 py-12 text-center',
                    ]"
                >
                    <div class="max-w-md">
                        <h2 :class="cardTitle">
                            Ainda não emitiu nenhum documento
                        </h2>
                        <p
                            class="mt-1.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            A primeira factura começa como rascunho. Confira os
                            totais e só depois emita. Se já tem clientes e
                            artigos noutro programa, traga-os primeiro.
                        </p>
                        <div
                            v-if="canPrepareDocuments"
                            class="mt-5 flex flex-wrap justify-center gap-2"
                        >
                            <AppButton
                                variant="gold"
                                size="sm"
                                :href="invoiceCreate.url()"
                            >
                                Criar factura
                            </AppButton>
                            <AppButton
                                variant="outline"
                                size="sm"
                                :href="importIndex.url()"
                            >
                                Importar dados
                            </AppButton>
                        </div>
                    </div>
                </section>
                <div
                    class="grid min-w-0 flex-[1_1_21.25rem] content-start gap-5"
                >
                    <TodayDecisions
                        v-if="!showSetup || decisions.length"
                        :decisions="decisions"
                        :currency-label="currencyLabel"
                        :format-amount="formatAmount"
                        @remind="openReminder"
                    />
                    <MonthlyExpenses
                        v-if="showFigures"
                        :summary="monthlyExpenses"
                        :period="monthLabel"
                    />
                </div>
            </div>

            <div v-if="showFigures && focus" class="today-panels">
                <ChartFrame
                    class="dash-chart min-w-0"
                    flush
                    title="Facturação"
                    :columns="[
                        'Dia',
                        'Facturado',
                        'Período anterior',
                        'Facturado',
                    ]"
                    :rows="periodRows"
                >
                    <template #legend>
                        <div
                            role="group"
                            aria-label="Período do gráfico"
                            class="flex gap-0.5 rounded-lg bg-[var(--ui-wash)] p-0.5"
                        >
                            <button
                                v-for="period in periods"
                                :key="period.days"
                                type="button"
                                :aria-pressed="periodDays === period.days"
                                class="h-7 rounded-md px-2.5 text-xs font-medium focus-ring transition-colors pointer-coarse:h-9"
                                :class="
                                    periodDays === period.days
                                        ? 'bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-control-shadow)]'
                                        : 'text-[var(--ui-ink-3)] hover:text-[var(--ui-ink)]'
                                "
                                @click="periodDays = period.days"
                            >
                                {{ period.label }}
                            </button>
                        </div>
                    </template>
                    <template v-if="trend">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <p
                                class="text-[1.75rem] leading-tight font-semibold tracking-[-0.045em] tabular-nums"
                            >
                                {{ formatAmount(billedInPeriod) }}
                                <span
                                    class="text-base font-medium tracking-tight text-[var(--ui-ink-2)]"
                                    >{{ currencyLabel }}</span
                                >
                            </p>
                            <span
                                v-if="change"
                                class="flex items-center gap-1 text-[0.8125rem] font-medium tabular-nums"
                                :title="
                                    'Em relação a ' + periodLabel(previousTrend)
                                "
                                :class="
                                    change.gain
                                        ? 'text-[var(--ui-positive)]'
                                        : 'text-[var(--ui-critical)]'
                                "
                            >
                                <component
                                    :is="
                                        change.gain
                                            ? ArrowUpRight
                                            : ArrowDownRight
                                    "
                                    class="size-3.5"
                                    :stroke-width="2.25"
                                    aria-hidden="true"
                                />
                                <span class="sr-only">{{
                                    change.gain ? 'Aumento de' : 'Descida de'
                                }}</span
                                >{{ change.label }}
                            </span>
                        </div>
                        <div
                            class="mt-2 mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-[var(--ui-ink-3)]"
                        >
                            <span class="flex items-center gap-2"
                                ><span
                                    class="h-0.5 w-4 rounded-full bg-[var(--viz-primary)]"
                                />{{ periodLabel(periodTrend) }}</span
                            >
                            <span
                                v-if="previousTrend.length"
                                class="flex items-center gap-2"
                                ><span
                                    class="w-4 border-t-2 border-dashed border-[var(--viz-comparison)]"
                                />{{ periodLabel(previousTrend) }}</span
                            >
                        </div>
                        <ChartTrend
                            :points="chartPoints"
                            :format="
                                (value) =>
                                    formatAmount(value) + ' ' + currencyLabel
                            "
                            :tick-format="axisAmount"
                            series-label="Facturado"
                            comparison-label="Anterior"
                            :height="206"
                            smooth
                        />
                    </template>
                    <div
                        v-else
                        class="h-[270px] rounded-lg bg-[var(--ui-wash)] motion-safe:animate-pulse"
                        role="status"
                        aria-label="A carregar facturação"
                    />
                </ChartFrame>
                <div v-if="documentOverview" class="today-side">
                    <DocumentBalanceOverview
                        :summary="documentOverview"
                        :period="monthLabel"
                        :href="
                            documentsIndex.url({
                                query: {
                                    from: documentOverview.from,
                                    to: documentOverview.to,
                                },
                            })
                        "
                    />

                    <DocumentAllowance v-if="!allowanceWarning" compact />
                </div>

                <RecentSales
                    :sales="recentSales"
                    :currency="currencyCode"
                    class="self-start"
                />
                <div
                    class="today-side today-tasks"
                    :class="{ 'today-wide': recentSales?.length === 0 }"
                >
                    <TodayDecisions
                        :decisions="decisions"
                        :currency-label="currencyLabel"
                        :format-amount="formatAmount"
                        @remind="openReminder"
                    />
                    <MonthlyExpenses
                        :summary="monthlyExpenses"
                        :period="monthLabel"
                    />
                    <section
                        v-if="activity.length || monthlyExpenses === null"
                        aria-labelledby="activity-title"
                        class="min-w-0"
                    >
                        <h2 id="activity-title" :class="[cardTitle, 'mbe-3']">
                            Actividade
                        </h2>
                        <p
                            v-if="activity.length === 0"
                            class="pb-3.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                        >
                            O que acontecer na empresa aparece aqui: pagamentos,
                            validações da AGT e lembretes.
                        </p>
                        <ol v-else role="list">
                            <li
                                v-for="(entry, index) in activity"
                                :key="entry.id"
                                class="flex gap-3"
                            >
                                <span
                                    class="flex w-2 flex-col items-center pbs-[0.3125rem]"
                                    aria-hidden="true"
                                >
                                    <span
                                        class="size-2 rounded-full ring-[3px] ring-[var(--surface-raised)]"
                                        :class="
                                            activityDot[entry.tone] ??
                                            activityDot.neutral
                                        "
                                    />
                                    <span
                                        v-if="index < activity.length - 1"
                                        class="mbs-1 w-px flex-1 bg-[var(--ui-line)]"
                                    />
                                </span>
                                <span
                                    class="flex min-w-0 flex-1 flex-col gap-0.5 pbe-3.5"
                                >
                                    <component
                                        :is="entry.url ? Link : 'span'"
                                        :href="entry.url ?? undefined"
                                        class="rounded text-[0.8125rem]/[1.4] text-[var(--ui-ink)]"
                                        :class="
                                            entry.url
                                                ? 'focus-ring hover:underline hover:decoration-[var(--ui-line-strong)] hover:underline-offset-2'
                                                : ''
                                        "
                                        >{{ entry.title }}</component
                                    >
                                    <span
                                        class="text-[0.71875rem] text-[var(--ui-ink-3)] first-letter:uppercase"
                                        >{{
                                            relativeTime(entry.created_at)
                                        }}</span
                                    >
                                </span>
                            </li>
                        </ol>
                    </section>
                </div>
            </div>

            <UpcomingPayables
                v-if="showFigures && upcomingPayables"
                :summary="upcomingPayables"
            />
            <CustomerStatement
                v-if="showFigures"
                :collections="collections"
                :currency="currencyCode"
                :can-remind="canRemindCustomers"
                @remind="openReminder"
            />
            <p
                v-if="showFigures"
                class="max-w-3xl text-xs/5 text-[var(--ui-ink-3)]"
            >
                A facturação e os saldos usam a moeda da empresa.
                <template v-if="monthlyExpenses"
                    >As despesas estão separadas por moeda.</template
                >
                Os saldos reflectem o estado actual das facturas.
            </p>
        </div>
        <ReminderDialog
            :open="reminderOpen"
            :customer="reminderFor"
            @close="reminderOpen = false"
        />
    </AppLayout>
</template>

<style scoped>
.today {
    --cleared: #1d9a83;
    --current: #7591b3;
    --overdue: #df6654;
    --drafts: #c4cbd6;
    --gutter: clamp(1.5rem, 3vw, 3.5rem);
    display: flex;
    flex-direction: column;
    gap: 1.75rem;
    padding-block: clamp(1.5rem, 2.4vw, 2.75rem) 2.75rem;
    container-type: inline-size;
}
.today :deep([data-balance='cleared']) {
    background-color: var(--cleared);
}
.today :deep([data-balance='current']) {
    background-color: var(--current);
}
.today :deep([data-balance='drafts']) {
    background-color: var(--drafts);
}
.today :deep([data-balance='review']),
.today :deep([data-balance='overdue']) {
    background-color: var(--overdue);
}
.today-heading,
.today-actions,
.today-date {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
}
.today-heading {
    justify-content: space-between;
}
.today-date {
    align-items: baseline;
    gap: 0.25rem 1rem;
}
.today-date time {
    color: var(--ui-ink-3);
    font-size: 0.875rem;
}
.today-metrics {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    column-gap: 1rem;
    padding-block: 0.25rem;
}
.today-metrics a {
    min-inline-size: 0;
    container-type: inline-size;
    border-radius: 0.25rem;
}
.metric-label {
    display: flex;
    align-items: center;
    gap: 0.375rem;
    color: var(--ui-ink-2);
    font-size: 0.84375rem;
    line-height: 1.4;
    font-weight: 500;
}
.metric-label svg {
    opacity: 0;
    transition: opacity 0.15s;
}
.today-metrics a:focus-visible svg {
    opacity: 1;
}
.metric-amount {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0.25rem 0.375rem;
    font-variant-numeric: tabular-nums;
    font-size: clamp(1.25rem, 10.5cqi, 1.75rem);
    letter-spacing: -0.043em;
    font-weight: 600;
    line-height: 1.25;
    margin-block: 0.375rem;
    overflow-wrap: anywhere;
}
.metric-compact {
    display: none;
}
.metric-currency {
    font-size: 0.875rem;
    font-weight: 500;
    color: var(--ui-ink-2);
    letter-spacing: -0.01em;
}
.metric-detail {
    display: block;
    font-size: 0.78125rem;
    line-height: 1.45;
    color: var(--ui-ink-3);
}
.metric-detail::first-letter {
    text-transform: uppercase;
}
.today-panels {
    display: grid;
    grid-template-columns: minmax(0, 1.92fr) minmax(19rem, 1fr);
    gap: 0 var(--gutter);
    border-block-start: 1px solid var(--ui-hairline);
    position: relative;
}
.today-panels > * {
    min-inline-size: 0;
    padding-block: 1.75rem;
}
.today-side {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 0.5rem;
}
.today-side::before {
    content: '';
    position: absolute;
    inset-block: 1.75rem;
    inset-inline-start: calc(var(--gutter) / -2);
    border-inline-start: 1px solid var(--ui-hairline);
}
.today-side > aside {
    align-self: start;
}
.today-tasks {
    gap: 1.5rem;
    grid-column: 2;
}
.today-tasks > * + * {
    border-block-start: 1px solid var(--ui-hairline);
    padding-block-start: 1.5rem;
}
.today-panels > :nth-child(n + 3) {
    border-block-start: 1px solid var(--ui-hairline);
    padding-block-end: 0;
}
.today-tasks::before {
    inset-block-end: 0;
}
@container (inline-size >= 44rem) {
    .today-tasks.today-wide {
        display: grid;
        grid-column: 1 / -1;
        grid-template-columns: repeat(auto-fit, minmax(19rem, 1fr));
        column-gap: var(--gutter);
        align-items: start;
    }
    .today-wide::before {
        display: none;
    }
    .today-wide > * + * {
        padding-block-start: 0;
        border-block-start: 0;
    }
}
@media (hover: hover) {
    .today-metrics a:hover svg {
        opacity: 1;
    }
    .today-metrics a:hover .metric-label {
        color: var(--ui-ink);
    }
}
@container (inline-size < 44rem) {
    .today-panels {
        grid-template-columns: minmax(0, 1fr);
    }
    .today-side::before {
        display: none;
    }
    .today-side {
        border-block-start: 1px solid var(--ui-hairline);
    }
    .today-tasks {
        grid-column: auto;
    }
    .today-panels > * {
        padding-block: 1.5rem;
    }
    .today-panels > :nth-child(3) {
        padding-block-end: 1.5rem;
    }
    .today-metrics {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        row-gap: 1.5rem;
    }
    .today-date {
        flex-direction: column;
    }
    .today-date time {
        font-size: 0.8125rem;
    }
}
@container (inline-size < 9.5rem) {
    .metric-exact {
        position: absolute;
        inline-size: 1px;
        block-size: 1px;
        overflow: clip;
        clip-path: inset(50%);
    }
    .metric-compact {
        display: inline;
    }
}
@container (inline-size < 11rem) {
    .metric-label {
        font-size: 0.8125rem;
    }
    .metric-detail {
        font-size: 0.75rem;
    }
}
</style>
