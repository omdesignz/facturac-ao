<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CalendarClock,
    CircleCheck,
    Clock,
    Gauge,
    LoaderCircle,
    Mail,
    MapPin,
    Phone,
    Plus,
    FileText,
    Send,
    Trash2,
    TriangleAlert,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import ChartBars from '@/components/charts/ChartBars.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import ChartLegend from '@/components/charts/ChartLegend.vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import CollectionFollowUpForm from '@/components/CollectionFollowUpForm.vue';
import DataTable from '@/components/DataTable.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import PageStat from '@/components/PageStat.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { axisAmount } from '@/lib/chart-axis';
import type { CollectionFollowUp } from '@/lib/collection-follow-ups';
import { confirmAction } from '@/lib/confirm';
import { statusTone } from '@/lib/document-status';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { index as customersIndex } from '@/routes/customers';
import {
    destroy as destroyPrice,
    store as storePrice,
} from '@/routes/customers/prices';
import { print as printDocument } from '@/routes/documents';
import { send as sendInvoice } from '@/routes/invoices';
import { index as priceListsIndex } from '@/routes/price-lists';

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface DocumentRow {
    public_id: string;
    document_no: string | null;
    document_type: string;
    document_type_label: string;
    document_date: string;
    due_date: string | null;
    status: string;
    status_label: string;
    gross_total_minor: number;
    paid_minor: number;
    outstanding_minor: number;
    is_billable: boolean;
    is_credit: boolean;
    overdue: boolean;
    currency_code: string;
    can_send: boolean;
    sent_at: string | null;
    send_count: number;
    opened_at: string | null;
}

const page = usePage();
const props = defineProps<{
    followUp: CollectionFollowUp;
    canUpdateFollowUp: boolean;
    customer: {
        public_id: string;
        name: string;
        tax_identification_number: string;
        country_code: string;
        address_line: string | null;
        email: string | null;
        phone: string | null;
        is_active: boolean;
        created_at: string | null;
        payment_terms_days: number;
        credit_limit_minor: number | null;
        price_list: { public_id: string; name: string } | null;
        auto_send_documents: boolean;
    };
    agreedPrices: {
        id: number;
        item: string;
        code: string;
        unit_price_minor: number;
        list_price_minor: number;
        note: string | null;
    }[];
    catalogueOptions: { value: string; label: string }[];
    statement: {
        public_id: string;
        document_no: string | null;
        document_type_label: string;
        document_date: string;
        due_date: string | null;
        movement_minor: number;
        balance_minor: number;
        days_past_due: number;
        outstanding_minor: number;
    }[];
    summary: {
        billed_minor: number;
        credited_minor: number;
        paid_minor: number;
        outstanding_minor: number;
        overdue_minor: number;
        overdue_count: number;
        document_count: number;
        tax_minor: number;
        net_minor: number;
        average_days_to_settle: number | null;
        first_document_at: string | null;
        last_document_at: string | null;
    };
    trend: { label: string; value: number; comparison: number }[];
    documents: {
        data: DocumentRow[];
        links: PaginationLink[];
        total: number;
        from: number | null;
        to: number | null;
    };
    typeMix: { label: string; value: number; detail: string; slot: number }[];
    currencyCode: string;
}>();

const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const compactFormatter = new Intl.NumberFormat('pt-AO', {
    notation: 'compact',
    maximumFractionDigits: 1,
});

/** The number alone, for table cells whose column header names the currency. */
function amount(minor: number): string {
    return moneyFormatter.format(minor / 100);
}

/** Amount and currency stay on one line: a non-breaking space joins them. */
function money(minor: number): string {
    return `${amount(minor)}\u00a0${currencyLabel(props.currencyCode)}`;
}

/** Whole kwanzas for the figures row; the centimos are on each document. */
function wholeAmount(minor: number): string {
    return new Intl.NumberFormat('pt-AO', {
        maximumFractionDigits: 0,
    }).format(Math.round(minor / 100));
}

function compactMoney(minor: number): string {
    return `${compactFormatter.format(minor / 100)}\u00a0${currencyLabel(props.currencyCode)}`;
}

/** The business keeps its own calendar, whatever the browser's clock says. */
const BUSINESS_TIMEZONE = 'Africa/Luanda';

const calendarDayFormatter = new Intl.DateTimeFormat('pt-AO', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

const instantFormatter = new Intl.DateTimeFormat('pt-AO', {
    dateStyle: 'medium',
    timeZone: BUSINESS_TIMEZONE,
});

/**
 * Formats a date-only value (a document date, a due date).
 *
 * Such a value is a day on the calendar, not a moment. The server sends it as
 * `2026-05-01` or as an ISO string whose first ten characters are that same
 * day, so only those ten characters are read and printed through UTC, which has
 * no offset to move the day. The result is identical in every timezone.
 */
function formatDate(value: string | null): string {
    const day = value?.slice(0, 10) ?? '';

    if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) {
        return '—';
    }

    return calendarDayFormatter.format(new Date(`${day}T00:00:00Z`));
}

/** Formats a real moment (account created, document sent) in business time. */
function formatInstant(value: string | null): string {
    return value ? instantFormatter.format(new Date(value)) : '—';
}

/** Owing more than was agreed is worth saying plainly, not burying in a figure. */
const overLimit = computed(
    () =>
        props.customer.credit_limit_minor !== null &&
        props.summary.outstanding_minor > props.customer.credit_limit_minor,
);

/** How much of what was billed has actually come in. */
const collectionRate = computed(() => {
    const billed = props.summary.billed_minor - props.summary.credited_minor;

    return billed <= 0
        ? null
        : Math.round((props.summary.paid_minor / billed) * 100);
});

/** The comparison is only named when it was drawn: a new customer has no last year. */
const trendLegend = computed(() => [
    { label: 'Este ano', color: 'var(--viz-primary)' },
    ...(props.trend.some((point) => point.comparison > 0)
        ? [
              {
                  label: 'Ano anterior',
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

const mixRows = computed(() =>
    props.typeMix.map((entry) => [
        entry.label,
        entry.detail,
        money(entry.value),
    ]),
);

/** Laravel emits &laquo;/&raquo; entities for the previous and next links. */
function decodeEntities(label: string): string {
    return label
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&nbsp;/g, ' ')
        .trim();
}

const priceForm = useForm({
    catalogue_item: '',
    unit_price: '',
    note: '',
});

function addPrice(): void {
    priceForm.post(storePrice.url({ customer: props.customer.public_id }), {
        preserveScroll: true,
        onSuccess: () => priceForm.reset(),
    });
}

const sendingDocument = ref<string | null>(null);

/**
 * Emails an already-issued document to the customer.
 *
 * Confirmed first because it leaves the building: the customer reads whatever
 * this sends, and an accidental second copy of an invoice reads as a chase.
 */
async function sendDocument(
    publicId: string,
    documentNo: string | null,
): Promise<void> {
    const confirmed = await confirmAction({
        title: `Enviar ${documentNo ?? 'este documento'}?`,
        message: `Segue por email para ${customerEmail.value}. Um segundo envio da mesma factura lê-se como cobrança.`,
        confirmLabel: 'Enviar agora',
        tone: 'neutral',
    });

    if (!confirmed) {
        return;
    }

    sendingDocument.value = publicId;

    router.post(
        sendInvoice.url({ fiscalDocument: publicId }),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                sendingDocument.value = null;
            },
        },
    );
}

const customerEmail = computed(() => props.customer.email ?? 'o cliente');

async function removePrice(id: number, item: string): Promise<void> {
    const confirmed = await confirmAction({
        title: `Remover o preço acordado de ${item}?`,
        message: 'Este cliente volta a pagar o preço da tabela em que está.',
        confirmLabel: 'Remover preço',
    });

    if (!confirmed) {
        return;
    }

    router.delete(
        destroyPrice.url({ customer: props.customer.public_id, price: id }),
        { preserveScroll: true },
    );
}
</script>

<template>
    <AppLayout>
        <Head :title="customer.name" />
        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell min-w-0 space-y-6">
                <Link
                    :href="customersIndex.url()"
                    class="inline-flex items-center gap-2 rounded-lg text-sm font-medium text-[var(--ui-ink-2)] focus-ring transition hover:text-[var(--ui-ink)]"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    Clientes
                </Link>

                <FlashBanner />

                <PageHeader eyebrow="Cobrar · Clientes" :title="customer.name">
                    <template #meta>
                        <StatusBadge
                            :tone="customer.is_active ? 'neutral' : 'draft'"
                            :label="customer.is_active ? 'Activo' : 'Inactivo'"
                        />
                        <span
                            class="numeric text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >NIF {{ customer.tax_identification_number }} ·
                            {{ customer.country_code }}</span
                        >
                    </template>
                    <template #stats>
                        <PageStat
                            label="Facturado"
                            :unit="currencyLabel(props.currencyCode)"
                            :value="wholeAmount(summary.billed_minor)"
                            :detail="
                                summary.document_count === 1
                                    ? '1 documento'
                                    : `${summary.document_count} documentos`
                            "
                        />
                        <PageStat
                            label="Recebido"
                            :unit="currencyLabel(props.currencyCode)"
                            :value="wholeAmount(summary.paid_minor)"
                            :detail="
                                collectionRate === null
                                    ? undefined
                                    : `${collectionRate}% do facturado`
                            "
                        />
                        <PageStat
                            label="Em dívida"
                            :unit="currencyLabel(props.currencyCode)"
                            :value="wholeAmount(summary.outstanding_minor)"
                            :detail="
                                summary.credited_minor > 0
                                    ? `${money(summary.credited_minor)} creditado`
                                    : undefined
                            "
                        />
                        <PageStat
                            label="Vencido"
                            :unit="currencyLabel(props.currencyCode)"
                            :value="wholeAmount(summary.overdue_minor)"
                            :detail="
                                summary.overdue_count === 1
                                    ? '1 documento'
                                    : `${summary.overdue_count} documentos`
                            "
                        >
                            <span
                                :class="
                                    summary.overdue_minor > 0
                                        ? 'text-[var(--ui-critical)]'
                                        : ''
                                "
                                >{{ wholeAmount(summary.overdue_minor) }}</span
                            >
                        </PageStat>
                    </template>
                </PageHeader>

                <div
                    v-if="overLimit"
                    class="flex items-start gap-2.5 rounded-lg bg-[color-mix(in_oklch,var(--ui-warning)_10%,transparent)] px-3.5 py-3 text-[0.8125rem]/5 text-[var(--ui-ink)]"
                >
                    <TriangleAlert
                        class="mt-0.5 size-4 shrink-0 text-[var(--ui-critical)]"
                        aria-hidden="true"
                    />
                    <p>
                        A dívida deste cliente ultrapassa o limite de crédito
                        acordado. Considere cobrar antes de emitir mais.
                    </p>
                </div>

                <div
                    v-if="summary.overdue_minor > 0"
                    class="flex items-start gap-2.5 rounded-lg bg-[var(--ui-critical-wash)] px-3.5 py-3 text-[0.8125rem]/5 text-[var(--ui-ink)]"
                >
                    <TriangleAlert
                        class="mt-0.5 size-4 shrink-0 text-[var(--ui-critical)]"
                        aria-hidden="true"
                    />
                    <p>
                        {{ money(summary.overdue_minor) }} em
                        {{
                            summary.overdue_count === 1
                                ? '1 documento já passou'
                                : `${summary.overdue_count} documentos já passaram`
                        }}
                        da data de vencimento.
                    </p>
                </div>

                <div
                    class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]"
                >
                    <div class="min-w-0 space-y-6">
                        <ChartFrame
                            title="Facturação mensal"
                            :subtitle="
                                trendLegend.length > 1
                                    ? 'Últimos 12 meses, contra os mesmos meses do ano anterior.'
                                    : 'Últimos 12 meses.'
                            "
                            :columns="['Mês', 'Este ano', 'Ano anterior']"
                            :rows="trendRows"
                            :empty="summary.document_count === 0"
                            empty-message="Ainda não emitiu documentos a este cliente."
                        >
                            <template #legend>
                                <ChartLegend :items="trendLegend" />
                            </template>

                            <ChartTrend
                                columns
                                highlight-last
                                :points="trend"
                                :format="money"
                                :tick-format="axisAmount"
                                series-label="Este ano"
                                comparison-label="Ano anterior"
                            />
                        </ChartFrame>

                        <section
                            class="viz min-w-0 overflow-hidden rounded-xl surface"
                        >
                            <header
                                class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ui-line)] p-5"
                            >
                                <div>
                                    <h2
                                        class="text-sm font-semibold text-[var(--ui-ink)]"
                                    >
                                        Documentos emitidos
                                    </h2>
                                    <p
                                        class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                    >
                                        Cada documento com o que já foi pago e o
                                        que falta.
                                    </p>
                                </div>
                            </header>

                            <div
                                v-if="documents.total === 0"
                                class="px-5 py-14 text-center text-sm/6 text-[var(--ui-ink-3)]"
                            >
                                Ainda não há documentos emitidos a este cliente.
                            </div>

                            <div
                                v-else
                                class="relative overflow-x-auto overscroll-x-contain"
                            >
                                <DataTable
                                    ><template #head>
                                        <th>Documento</th>
                                        <th class="max-md:hidden">Data</th>
                                        <th class="max-md:hidden">
                                            Estado fiscal
                                        </th>
                                        <th
                                            class="text-right whitespace-nowrap"
                                        >
                                            Total ({{
                                                currencyLabel(currencyCode)
                                            }})
                                        </th>
                                        <th
                                            class="hidden text-right whitespace-nowrap md:table-cell xl:max-2xl:hidden"
                                        >
                                            Pago ({{
                                                currencyLabel(currencyCode)
                                            }})
                                        </th>
                                        <th
                                            class="text-right whitespace-nowrap max-md:hidden"
                                        >
                                            Em dívida ({{
                                                currencyLabel(currencyCode)
                                            }})
                                        </th>
                                        <th>
                                            <span class="sr-only">Enviar</span>
                                        </th>
                                    </template>
                                    <tr
                                        v-for="document in documents.data"
                                        :key="document.public_id"
                                    >
                                        <td>
                                            <a
                                                v-if="document.can_send"
                                                :href="
                                                    printDocument.url({
                                                        fiscalDocument:
                                                            document.public_id,
                                                    })
                                                "
                                                target="_blank"
                                                rel="noopener"
                                                class="inline-flex items-center gap-1.5 numeric font-medium whitespace-nowrap text-[var(--ui-ink)] underline-offset-2 focus-ring hover:underline"
                                            >
                                                {{ document.document_no }}
                                                <FileText
                                                    class="size-3.5"
                                                    aria-hidden="true"
                                                />
                                            </a>
                                            <p
                                                v-else
                                                class="numeric font-medium text-[var(--ui-ink)]"
                                            >
                                                {{
                                                    document.document_no ?? '—'
                                                }}
                                            </p>
                                            <p
                                                class="text-xs text-[var(--ui-ink-3)]"
                                            >
                                                {{ document.document_type_label
                                                }}<span class="md:hidden">
                                                    ·
                                                    {{
                                                        formatDate(
                                                            document.document_date,
                                                        )
                                                    }}</span
                                                >
                                            </p>
                                            <StatusBadge
                                                class="mt-1 md:hidden"
                                                :tone="
                                                    statusTone(document.status)
                                                "
                                                quiet
                                                :label="document.status_label"
                                            />
                                        </td>
                                        <td
                                            class="whitespace-nowrap text-[var(--ui-ink-2)] max-md:hidden"
                                        >
                                            {{
                                                formatDate(
                                                    document.document_date,
                                                )
                                            }}
                                            <p
                                                v-if="document.due_date"
                                                :class="[
                                                    document.overdue
                                                        ? 'text-[var(--ui-critical)]'
                                                        : 'text-[var(--ui-ink-3)]',
                                                    'text-xs',
                                                ]"
                                            >
                                                vence
                                                {{
                                                    formatDate(
                                                        document.due_date,
                                                    )
                                                }}
                                            </p>
                                        </td>
                                        <td class="max-md:hidden">
                                            <StatusBadge
                                                :tone="
                                                    statusTone(document.status)
                                                "
                                                quiet
                                                :label="document.status_label"
                                            />
                                        </td>
                                        <td
                                            class="text-right numeric whitespace-nowrap"
                                            :class="
                                                document.is_credit
                                                    ? 'text-[var(--ui-ink-3)]'
                                                    : 'text-[var(--ui-ink)]'
                                            "
                                        >
                                            {{ document.is_credit ? '−' : ''
                                            }}{{
                                                amount(
                                                    document.gross_total_minor,
                                                )
                                            }}
                                            <p
                                                v-if="
                                                    document.is_billable &&
                                                    document.outstanding_minor >
                                                        0
                                                "
                                                class="mt-0.5 text-xs whitespace-nowrap md:hidden"
                                                :class="
                                                    document.overdue
                                                        ? 'text-[var(--ui-critical)]'
                                                        : 'text-[var(--ui-ink-3)]'
                                                "
                                            >
                                                falta
                                                {{
                                                    amount(
                                                        document.outstanding_minor,
                                                    )
                                                }}
                                            </p>
                                        </td>
                                        <td
                                            class="hidden text-right numeric whitespace-nowrap text-[var(--ui-ink-2)] md:table-cell xl:max-2xl:hidden"
                                        >
                                            {{
                                                document.is_billable
                                                    ? amount(
                                                          document.paid_minor,
                                                      )
                                                    : '—'
                                            }}
                                        </td>
                                        <td
                                            class="text-right numeric whitespace-nowrap max-md:hidden"
                                            :class="
                                                document.overdue
                                                    ? 'font-medium text-[var(--ui-critical)]'
                                                    : document.outstanding_minor >
                                                        0
                                                      ? 'text-[var(--ui-ink)]'
                                                      : 'text-[var(--ui-ink-3)]'
                                            "
                                        >
                                            {{
                                                document.is_billable
                                                    ? amount(
                                                          document.outstanding_minor,
                                                      )
                                                    : '—'
                                            }}
                                        </td>
                                        <td class="text-right">
                                            <AppButton
                                                variant="quiet"
                                                size="sm"
                                                v-if="document.can_send"
                                                :disabled="
                                                    sendingDocument ===
                                                    document.public_id
                                                "
                                                @click="
                                                    sendDocument(
                                                        document.public_id,
                                                        document.document_no,
                                                    )
                                                "
                                            >
                                                <LoaderCircle
                                                    v-if="
                                                        sendingDocument ===
                                                        document.public_id
                                                    "
                                                    class="size-3.5 animate-spin-delayed"
                                                    aria-hidden="true"
                                                />
                                                <Send
                                                    v-else
                                                    class="size-3.5"
                                                    aria-hidden="true"
                                                />
                                                <span class="max-md:sr-only">{{
                                                    document.sent_at
                                                        ? 'Reenviar'
                                                        : 'Enviar'
                                                }}</span>
                                            </AppButton>
                                            <p
                                                v-if="
                                                    document.can_send &&
                                                    document.sent_at
                                                "
                                                class="mt-1 ml-auto max-w-40 text-xs text-[var(--ui-ink-3)] max-md:hidden"
                                            >
                                                Último envio a
                                                {{
                                                    formatInstant(
                                                        document.sent_at,
                                                    )
                                                }}
                                                · {{ document.send_count }}×
                                                <template
                                                    v-if="document.opened_at"
                                                    >· aberto a
                                                    {{
                                                        formatInstant(
                                                            document.opened_at,
                                                        )
                                                    }}</template
                                                >
                                            </p>
                                        </td>
                                    </tr>
                                </DataTable>
                            </div>

                            <div
                                v-if="documents.links.length > 3"
                                class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] p-4"
                            >
                                <p class="text-xs text-[var(--ui-ink-3)]">
                                    {{ documents.from }}–{{ documents.to }} de
                                    {{ documents.total }}
                                </p>

                                <nav
                                    class="flex flex-wrap gap-1"
                                    aria-label="Paginação"
                                >
                                    <template
                                        v-for="link in documents.links"
                                        :key="link.label"
                                    >
                                        <Link
                                            v-if="link.url"
                                            :href="link.url"
                                            preserve-scroll
                                            :aria-current="
                                                link.active ? 'page' : undefined
                                            "
                                            class="inline-flex h-9 min-w-9 items-center justify-center rounded-lg px-2.5 text-xs font-medium focus-ring transition"
                                            :class="
                                                link.active
                                                    ? 'bg-[var(--ui-ink)] text-[var(--surface-page)]'
                                                    : 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)]'
                                            "
                                            >{{
                                                decodeEntities(link.label)
                                            }}</Link
                                        >
                                        <span
                                            v-else
                                            aria-disabled="true"
                                            class="inline-flex h-9 min-w-9 items-center justify-center rounded-lg px-2.5 text-xs font-medium text-[var(--ui-ink-3)]"
                                            >{{
                                                decodeEntities(link.label)
                                            }}</span
                                        >
                                    </template>
                                </nav>
                            </div>
                        </section>

                        <section
                            v-if="statement.length > 0"
                            class="viz min-w-0 overflow-hidden rounded-xl surface"
                        >
                            <header
                                class="border-b border-[var(--ui-line)] px-5 py-4"
                            >
                                <h2
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    Conta corrente
                                </h2>
                                <p
                                    class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    Cada movimento e o saldo depois dele, do
                                    mais antigo para o mais recente.
                                </p>
                            </header>

                            <div
                                class="relative overflow-x-auto overscroll-x-contain"
                            >
                                <DataTable
                                    ><template #head>
                                        <th>Documento</th>
                                        <th class="max-md:hidden">Data</th>
                                        <th
                                            class="text-right whitespace-nowrap"
                                        >
                                            Movimento ({{
                                                currencyLabel(currencyCode)
                                            }})
                                        </th>
                                        <th
                                            class="text-right whitespace-nowrap max-sm:hidden"
                                        >
                                            Saldo ({{
                                                currencyLabel(currencyCode)
                                            }})
                                        </th>
                                    </template>
                                    <tr
                                        v-for="entry in statement"
                                        :key="entry.public_id"
                                    >
                                        <td>
                                            <p
                                                class="numeric font-medium whitespace-nowrap text-[var(--ui-ink)]"
                                            >
                                                {{ entry.document_no ?? '—' }}
                                            </p>
                                            <p
                                                class="text-xs text-[var(--ui-ink-3)]"
                                            >
                                                {{ entry.document_type_label
                                                }}<span class="md:hidden">
                                                    ·
                                                    {{
                                                        formatDate(
                                                            entry.document_date,
                                                        )
                                                    }}</span
                                                >
                                            </p>
                                        </td>
                                        <td
                                            class="whitespace-nowrap text-[var(--ui-ink-2)] max-md:hidden"
                                        >
                                            {{
                                                formatDate(entry.document_date)
                                            }}
                                            <p
                                                v-if="
                                                    entry.days_past_due > 0 &&
                                                    entry.outstanding_minor > 0
                                                "
                                                class="text-xs text-[var(--ui-critical)]"
                                            >
                                                {{
                                                    plural(
                                                        entry.days_past_due,
                                                        'dia',
                                                        'dias',
                                                    )
                                                }}
                                                em atraso
                                            </p>
                                        </td>
                                        <td
                                            class="text-right numeric whitespace-nowrap"
                                            :class="
                                                entry.movement_minor < 0
                                                    ? 'text-[var(--ui-positive)]'
                                                    : 'text-[var(--ui-ink)]'
                                            "
                                        >
                                            {{
                                                entry.movement_minor < 0
                                                    ? '−'
                                                    : '+'
                                            }}{{
                                                amount(
                                                    Math.abs(
                                                        entry.movement_minor,
                                                    ),
                                                )
                                            }}
                                            <p
                                                class="mt-0.5 text-xs text-[var(--ui-ink-3)] sm:hidden"
                                            >
                                                saldo
                                                {{
                                                    amount(entry.balance_minor)
                                                }}
                                            </p>
                                        </td>
                                        <td
                                            class="text-right numeric font-medium whitespace-nowrap text-[var(--ui-ink)] max-sm:hidden"
                                        >
                                            {{ amount(entry.balance_minor) }}
                                        </td>
                                    </tr>
                                </DataTable>
                            </div>
                        </section>
                    </div>

                    <aside class="min-w-0 max-xl:contents xl:space-y-6">
                        <!-- On a phone the contacts and the follow-up come before the figures. -->
                        <div class="space-y-6 max-xl:order-first">
                            <section
                                aria-label="Contactos e condições"
                                class="flex flex-col gap-2.5 rounded-xl surface p-5 text-[0.8125rem]"
                            >
                                <a
                                    v-if="customer.email"
                                    :href="`mailto:${customer.email}`"
                                    class="inline-flex min-w-0 items-start gap-2.5 rounded [overflow-wrap:anywhere] text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                                >
                                    <Mail
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    {{ customer.email }}
                                </a>
                                <a
                                    v-if="customer.phone"
                                    :href="`tel:${customer.phone}`"
                                    class="inline-flex min-w-0 items-start gap-2.5 rounded [overflow-wrap:anywhere] text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                                >
                                    <Phone
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    {{ customer.phone }}
                                </a>
                                <span
                                    v-if="customer.address_line"
                                    class="inline-flex min-w-0 items-start gap-2.5 [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                                >
                                    <MapPin
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    {{ customer.address_line }}
                                </span>
                                <span
                                    class="inline-flex min-w-0 items-start gap-2.5 [overflow-wrap:anywhere] text-[var(--ui-ink-3)]"
                                >
                                    <Clock
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    Cliente desde
                                    {{ formatInstant(customer.created_at) }}
                                </span>

                                <span
                                    class="inline-flex min-w-0 items-start gap-2.5 [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                                >
                                    <CalendarClock
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    {{
                                        customer.payment_terms_days === 0
                                            ? 'Pronto pagamento'
                                            : `Paga a ${customer.payment_terms_days} dias`
                                    }}
                                </span>

                                <span
                                    v-if="customer.credit_limit_minor !== null"
                                    :class="[
                                        overLimit
                                            ? 'text-[var(--ui-critical)]'
                                            : 'text-[var(--ui-ink-2)]',
                                        'inline-flex min-w-0 items-start gap-2.5 [overflow-wrap:anywhere]',
                                    ]"
                                >
                                    <Gauge
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    Limite
                                    {{ money(customer.credit_limit_minor) }}
                                </span>

                                <span
                                    v-if="
                                        summary.average_days_to_settle !== null
                                    "
                                    class="inline-flex min-w-0 items-start gap-2.5 text-[var(--ui-ink-2)]"
                                >
                                    <CircleCheck
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    Paga em média em
                                    {{
                                        plural(
                                            summary.average_days_to_settle,
                                            'dia',
                                            'dias',
                                        )
                                    }}
                                </span>

                                <span
                                    v-if="customer.auto_send_documents"
                                    class="inline-flex min-w-0 items-start gap-2.5 [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                                >
                                    <Send
                                        class="mt-0.5 size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    Documentos enviados por email
                                </span>
                            </section>

                            <CollectionFollowUpForm
                                :key="customer.public_id"
                                :customer-public-id="customer.public_id"
                                :follow-up="followUp"
                                :can-update="canUpdateFollowUp"
                                :recovery-scope="[
                                    page.props.auth.user?.id ?? '',
                                    page.props.currentWorkspace?.public_id ??
                                        '',
                                ]"
                            />
                        </div>
                        <div class="min-w-0 space-y-6">
                            <section
                                class="viz min-w-0 overflow-hidden rounded-xl surface"
                            >
                                <header
                                    class="border-b border-[var(--ui-line)] px-5 py-4"
                                >
                                    <h2
                                        class="text-sm font-semibold text-[var(--ui-ink)]"
                                    >
                                        Preços acordados
                                    </h2>
                                    <p
                                        class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                    >
                                        <template v-if="customer.price_list">
                                            Valem mais que a tabela
                                            <Link
                                                :href="
                                                    priceListsIndex.url({
                                                        query: {
                                                            tabela: customer
                                                                .price_list
                                                                .public_id,
                                                        },
                                                    })
                                                "
                                                class="font-medium text-[var(--ui-ink-2)] underline-offset-2 hover:underline"
                                                >{{
                                                    customer.price_list.name
                                                }}</Link
                                            >, em que este cliente está.
                                        </template>
                                        <template v-else>
                                            Substituem o preço do catálogo
                                            quando facturar a este cliente. Não
                                            está em nenhuma
                                            <Link
                                                :href="priceListsIndex.url()"
                                                class="font-medium text-[var(--ui-ink-2)] underline-offset-2 hover:underline"
                                                >tabela de preços</Link
                                            >.
                                        </template>
                                    </p>
                                </header>

                                <ul
                                    v-if="agreedPrices.length > 0"
                                    class="divide-y divide-[var(--ui-line)]"
                                >
                                    <li
                                        v-for="price in agreedPrices"
                                        :key="price.id"
                                        class="flex flex-wrap items-center gap-x-4 gap-y-1 p-4"
                                    >
                                        <div class="min-w-0 flex-1">
                                            <p
                                                class="truncate text-sm font-medium text-[var(--ui-ink)]"
                                            >
                                                {{ price.item }}
                                            </p>
                                            <p
                                                class="numeric text-xs text-[var(--ui-ink-3)]"
                                            >
                                                {{ price.code
                                                }}<span v-if="price.note">
                                                    · {{ price.note }}</span
                                                >
                                            </p>
                                        </div>

                                        <p class="text-right">
                                            <span
                                                class="numeric text-sm font-medium text-[var(--ui-ink)]"
                                                >{{
                                                    money(
                                                        price.unit_price_minor,
                                                    )
                                                }}</span
                                            >
                                            <span
                                                v-if="
                                                    price.list_price_minor !==
                                                    price.unit_price_minor
                                                "
                                                class="block numeric text-xs text-[var(--ui-ink-3)] line-through"
                                                >{{
                                                    money(
                                                        price.list_price_minor,
                                                    )
                                                }}</span
                                            >
                                        </p>

                                        <button
                                            type="button"
                                            class="icon-button text-[var(--ui-ink-3)] focus-ring transition hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                                            :title="`Remover o preço acordado de ${price.item}`"
                                            @click="
                                                removePrice(
                                                    price.id,
                                                    price.item,
                                                )
                                            "
                                        >
                                            <span class="sr-only"
                                                >Remover preço de
                                                {{ price.item }}</span
                                            >
                                            <Trash2
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                        </button>
                                    </li>
                                </ul>

                                <p
                                    v-else
                                    class="px-5 py-6 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    Sem preços acordados. Este cliente paga o
                                    preço de tabela.
                                </p>

                                <form
                                    v-if="catalogueOptions.length > 0"
                                    class="flex flex-col gap-3 border-t border-[var(--ui-line)] p-4 sm:max-xl:flex-row sm:max-xl:items-start"
                                    @submit.prevent="addPrice"
                                >
                                    <FormField
                                        class="min-w-0 flex-1"
                                        for="agreed-catalogue"
                                        label="Artigo"
                                        :error="priceForm.errors.catalogue_item"
                                        error-id="agreed-catalogue-error"
                                        ><div>
                                            <SelectInput
                                                id="agreed-catalogue"
                                                v-model="
                                                    priceForm.catalogue_item
                                                "
                                                :options="catalogueOptions"
                                                :invalid="
                                                    !!priceForm.errors
                                                        .catalogue_item
                                                "
                                                :describedby="
                                                    priceForm.errors
                                                        .catalogue_item
                                                        ? 'agreed-catalogue-error'
                                                        : undefined
                                                "
                                            /></div
                                    ></FormField>

                                    <FormField
                                        class="sm:max-xl:w-40"
                                        for="agreed-price"
                                        label="Preço"
                                        :error="priceForm.errors.unit_price"
                                        error-id="agreed-price-error"
                                        ><input
                                            id="agreed-price"
                                            v-model="priceForm.unit_price"
                                            type="text"
                                            inputmode="decimal"
                                            placeholder="0,00"
                                            :aria-invalid="
                                                priceForm.errors.unit_price
                                                    ? 'true'
                                                    : undefined
                                            "
                                            :aria-describedby="
                                                priceForm.errors.unit_price
                                                    ? 'agreed-price-error'
                                                    : undefined
                                            "
                                            class="form-input numeric"
                                    /></FormField>

                                    <AppButton
                                        variant="ink"
                                        type="submit"
                                        :disabled="priceForm.processing"
                                        class="sm:max-xl:mt-7"
                                    >
                                        <LoaderCircle
                                            v-if="priceForm.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        <Plus
                                            v-else
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Acordar
                                    </AppButton>
                                </form>
                            </section>

                            <ChartFrame
                                v-if="typeMix.length > 0"
                                title="Por tipo de documento"
                                subtitle="Valor total emitido a este cliente, por tipo."
                                :columns="['Tipo', 'Quantidade', 'Valor']"
                                :rows="mixRows"
                            >
                                <ChartBars
                                    :bars="typeMix"
                                    :format="compactMoney"
                                    shares
                                />
                            </ChartFrame>

                            <p class="px-1 text-xs/5 text-[var(--ui-ink-3)]">
                                Valores e documentos limitados à moeda da
                                empresa; saldos actuais, sem conversão cambial.
                            </p>
                        </div>
                    </aside>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
