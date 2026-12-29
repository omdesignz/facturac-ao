<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ChevronRight,
    ContactRound,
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
import { useEventListener } from '@vueuse/core';
import { computed, ref, nextTick, onMounted } from 'vue';
import AppButton from '@/components/AppButton.vue';
import ChartBars from '@/components/charts/ChartBars.vue';
import ChartFrame from '@/components/charts/ChartFrame.vue';
import ChartLegend from '@/components/charts/ChartLegend.vue';
import ChartTrend from '@/components/charts/ChartTrend.vue';
import CollectionFollowUpForm from '@/components/CollectionFollowUpForm.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import PageStat from '@/components/PageStat.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterIllustration from '@/components/RegisterIllustration.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { axisAmount } from '@/lib/chart-axis';
import type { CollectionFollowUp } from '@/lib/collection-follow-ups';
import { confirmAction } from '@/lib/confirm';
import { validAgreedPrice } from '@/lib/decimal';
import { useCanPrepareDocuments } from '@/lib/navigation';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { index as customersIndex } from '@/routes/customers';
import {
    destroy as destroyPrice,
    store as storePrice,
} from '@/routes/customers/prices';
import { index as register, print as printDocument } from '@/routes/documents';
import { create as createInvoice } from '@/routes/invoices';
import { send as sendInvoice } from '@/routes/invoices';
import { show as customerPortal } from '@/routes/portal-management';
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
    canViewPortal?: boolean;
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

const priceError = computed(() =>
    priceForm.unit_price !== '' && !validAgreedPrice(priceForm.unit_price)
        ? 'Use até duas casas decimais entre 0 e 1 000 000 000.'
        : priceForm.errors.unit_price,
);
function addPrice(): void {
    if (
        !props.canUpdateFollowUp ||
        !priceForm.catalogue_item ||
        priceForm.processing ||
        !validAgreedPrice(priceForm.unit_price)
    ) {
        return;
    }

    priceForm.post(storePrice.url({ customer: props.customer.public_id }), {
        preserveScroll: true,
        onSuccess: () => {
            priceForm.reset();
            priceForm.defaults();
        },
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
        message: `Segue por email para ${customerEmail.value}. Confirme o destinatário antes de enviar.`,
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
        message:
            'Volta a aplicar-se o preço da tabela ou, na sua ausência, o preço do catálogo.',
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

const statusTone: Record<string, 'success' | 'warning' | 'neutral' | 'danger'> =
    {
        draft: 'neutral',
        issued: 'warning',
        received: 'warning',
        processing: 'warning',
        valid: 'success',
        invalid: 'danger',
        contingency: 'warning',
    };
const canPrepare = useCanPrepareDocuments();
const contactsOpen = ref(false);
type Section = 'documents' | 'statement' | 'follow-up' | 'prices' | 'analysis';
const section = ref<Section>('documents');
const followUpDue = computed(
    () => props.followUp.is_due && !props.followUp.completed,
);
const sections = computed<
    { value: Section; label: string; count?: number; attention?: boolean }[]
>(() => [
    { value: 'documents', label: 'Documentos', count: props.documents.total },
    { value: 'statement', label: 'Conta corrente' },
    {
        value: 'follow-up',
        label: 'Seguimento',
        count: followUpDue.value ? 1 : undefined,
        attention: true,
    },
    { value: 'prices', label: 'Preços' },
    { value: 'analysis', label: 'Análise' },
]);

function openFollowUp(): void {
    if (window.location.hash === '#follow-up-heading') {
        section.value = 'follow-up';
        void nextTick(() => {
            document
                .getElementById('follow-up-heading')
                ?.scrollIntoView({ block: 'center' });
        });
    }
}
onMounted(openFollowUp);
useEventListener('hashchange', openFollowUp);
useUnsavedChanges(
    () => priceForm.isDirty,
    () => priceForm.processing,
);
</script>

<template>
    <AppLayout>
        <Head :title="customer.name" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell min-w-0 space-y-3 sm:space-y-5">
                <FlashBanner />
                <PageHeader :title="customer.name">
                    <template #avatar>
                        <Link
                            :href="customersIndex.url()"
                            aria-label="Voltar a clientes"
                            title="Voltar a clientes"
                            class="-ms-2 icon-button shrink-0 rounded-lg text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
                        >
                            <ArrowLeft
                                class="size-[1.125rem]"
                                aria-hidden="true"
                            />
                        </Link>
                        <div class="hidden sm:block">
                            <EntityAvatar :name="customer.name" size="lg" />
                        </div>
                    </template>
                    <template #actions>
                        <AppButton
                            v-if="canPrepare && customer.is_active"
                            variant="ink"
                            :href="
                                createInvoice.url({
                                    query: { cliente: customer.public_id },
                                })
                            "
                            ><Plus class="size-4" aria-hidden="true" />Nova
                            factura</AppButton
                        >
                        <AppButton
                            v-if="canViewPortal"
                            :href="customerPortal.url(customer.public_id)"
                            >Portal do Cliente</AppButton
                        >
                        <AppButton @click="contactsOpen = true"
                            ><ContactRound
                                class="size-4"
                                aria-hidden="true"
                            />Contactos</AppButton
                        >
                    </template>
                    <template #meta>
                        <StatusBadge
                            :tone="customer.is_active ? 'active' : 'draft'"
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
                    v-if="summary.overdue_minor > 0 || followUpDue"
                    :class="{ 'max-md:hidden': !followUpDue }"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-[var(--ui-critical-wash)] px-4 py-2.5 text-[0.8125rem] text-[var(--ui-ink)]"
                >
                    <div class="flex min-w-0 items-center gap-2">
                        <TriangleAlert
                            class="size-4 shrink-0 text-[var(--ui-critical)]"
                            aria-hidden="true"
                        />
                        <div>
                            <p v-if="summary.overdue_minor > 0">
                                <strong>{{
                                    money(summary.overdue_minor)
                                }}</strong>
                                em atraso ·
                                {{
                                    plural(
                                        summary.overdue_count,
                                        'documento',
                                        'documentos',
                                    )
                                }}
                            </p>
                            <p v-if="followUpDue">
                                Contacto previsto para
                                {{ formatDate(followUp.next_action_on) }}.
                            </p>
                        </div>
                    </div>
                    <button
                        v-if="section !== 'follow-up'"
                        type="button"
                        class="inline-flex items-center gap-1 rounded px-1 py-1 font-semibold focus-ring hover:underline"
                        @click="section = 'follow-up'"
                    >
                        Ver seguimento<ChevronRight
                            class="size-4"
                            aria-hidden="true"
                        />
                    </button>
                </div>
                <div class="border-b border-[var(--ui-hairline)]">
                    <FilterTabs
                        v-model="section"
                        label="Ficha do cliente"
                        :options="sections"
                    />
                </div>
                <section
                    v-if="section === 'documents'"
                    class="@container min-w-0 overflow-hidden rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                    aria-labelledby="issued-documents-title"
                >
                    <header
                        :class="{
                            'max-md:sr-only':
                                summary.average_days_to_settle === null,
                        }"
                        class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5 sm:py-4"
                    >
                        <h2
                            id="issued-documents-title"
                            class="text-[0.9375rem] font-semibold text-[var(--ui-ink)] max-md:sr-only"
                        >
                            Documentos emitidos
                        </h2>
                        <p
                            v-if="summary.average_days_to_settle !== null"
                            class="inline-flex items-center gap-1.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                        >
                            <CircleCheck
                                class="size-4 text-emerald-700 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            {{
                                summary.average_days_to_settle === 0
                                    ? 'Prazo médio inferior a um dia'
                                    : 'Prazo médio de pagamento de ' +
                                      plural(
                                          summary.average_days_to_settle,
                                          'dia',
                                          'dias',
                                      )
                            }}
                        </p>
                    </header>
                    <div
                        v-if="!documents.total"
                        class="border-t border-[var(--ui-hairline)] px-5 py-12 text-center text-sm/6 text-[var(--ui-ink-3)]"
                    >
                        <RegisterIllustration
                            kind="receipt"
                            class="mx-auto mb-4"
                        />
                        Ainda não há documentos emitidos a este cliente.
                    </div>
                    <div v-else>
                        <div
                            class="profile-docs hidden border-y border-[var(--ui-hairline)] bg-[var(--ui-wash)] px-5 py-3 text-xs font-[550] text-[var(--ui-ink-2)] @min-[55rem]:grid"
                            aria-hidden="true"
                        >
                            <span>Documento</span><span>Data</span
                            ><span>Estado fiscal</span>
                            <span class="text-end"
                                >Total ({{ currencyLabel(currencyCode) }})</span
                            >
                            <span class="text-end">Pago</span>
                            <span class="text-end">Em dívida</span><span />
                        </div>
                        <ul
                            class="divide-y divide-[var(--ui-hairline)] border-t border-[var(--ui-hairline)] @min-[55rem]:border-t-0"
                        >
                            <li
                                v-for="document in documents.data"
                                :key="document.public_id"
                                class="profile-docs grid grid-cols-2 items-center gap-y-2 px-4 py-4 text-[0.84375rem] text-[var(--ui-ink)] sm:px-5"
                            >
                                <div class="min-w-0 [overflow-wrap:anywhere]">
                                    <Link
                                        :href="
                                            register.url({
                                                query: {
                                                    documento:
                                                        document.public_id,
                                                },
                                            })
                                        "
                                        class="rounded font-semibold underline-offset-2 focus-ring hover:underline"
                                        >{{ document.document_no ?? '—' }}</Link
                                    >
                                    <div
                                        class="mt-1 text-xs text-[var(--ui-ink-3)] max-[20rem]:text-[0.6875rem]"
                                    >
                                        {{ document.document_type_label }}
                                    </div>
                                </div>
                                <div
                                    class="text-[var(--ui-ink-2)] @max-[55rem]:order-3"
                                >
                                    <span class="sr-only">Emitido em </span
                                    >{{ formatDate(document.document_date) }}
                                    <p
                                        v-if="
                                            document.due_date &&
                                            document.outstanding_minor > 0
                                        "
                                        class="mt-1 text-xs"
                                        :class="
                                            document.overdue
                                                ? 'text-[var(--ui-critical)]'
                                                : 'text-[var(--ui-ink-3)]'
                                        "
                                    >
                                        {{
                                            document.overdue
                                                ? 'Venceu'
                                                : 'Vence'
                                        }}
                                        {{ formatDate(document.due_date) }}
                                    </p>
                                </div>
                                <div class="@max-[55rem]:order-5">
                                    <StatusBadge
                                        :tone="
                                            statusTone[document.status] ??
                                            'neutral'
                                        "
                                        :label="document.status_label"
                                    />
                                </div>
                                <div
                                    class="min-w-0 text-end font-semibold [overflow-wrap:anywhere] tabular-nums @max-[55rem]:order-2"
                                >
                                    <span class="sr-only">Total </span
                                    >{{ document.is_credit ? '−' : ''
                                    }}{{ amount(document.gross_total_minor)
                                    }}<span class="ms-1 @min-[55rem]:sr-only">
                                        {{ currencyLabel(currencyCode) }}</span
                                    >
                                    <p
                                        v-if="document.is_billable"
                                        class="mt-1 text-xs font-normal text-[var(--ui-ink-3)] @min-[55rem]:hidden"
                                    >
                                        Pago {{ amount(document.paid_minor) }}
                                    </p>
                                </div>
                                <p
                                    class="hidden min-w-0 text-end [overflow-wrap:anywhere] text-[var(--ui-ink-2)] tabular-nums @min-[55rem]:block"
                                >
                                    <span class="sr-only">Pago </span
                                    >{{
                                        document.is_billable
                                            ? amount(document.paid_minor)
                                            : '—'
                                    }}
                                </p>
                                <div
                                    class="min-w-0 text-end font-medium [overflow-wrap:anywhere] tabular-nums @max-[55rem]:order-4"
                                    :class="
                                        document.overdue
                                            ? 'text-[var(--ui-critical)]'
                                            : document.outstanding_minor > 0
                                              ? 'text-[var(--ui-gold-ink)]'
                                              : 'text-[var(--ui-ink-3)]'
                                    "
                                >
                                    <span
                                        class="block text-xs font-normal text-[var(--ui-ink-3)] @min-[55rem]:sr-only"
                                        >Em dívida</span
                                    >
                                    {{
                                        document.is_billable
                                            ? amount(document.outstanding_minor)
                                            : '—'
                                    }}
                                </div>
                                <div
                                    class="flex items-center justify-end gap-1 @max-[55rem]:order-6"
                                >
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
                                        class="icon-button rounded-lg text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)]"
                                        :aria-label="
                                            'Imprimir ' + document.document_no
                                        "
                                        title="Imprimir"
                                        ><FileText
                                            class="size-4"
                                            aria-hidden="true"
                                    /></a>
                                    <button
                                        v-if="
                                            document.can_send && customer.email
                                        "
                                        type="button"
                                        class="icon-button rounded-lg text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] disabled:opacity-50"
                                        :disabled="sendingDocument !== null"
                                        :aria-label="
                                            (document.sent_at
                                                ? 'Reenviar '
                                                : 'Enviar ') +
                                            document.document_no
                                        "
                                        :title="
                                            document.sent_at
                                                ? 'Reenviar por email'
                                                : 'Enviar por email'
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
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        <Send
                                            v-else
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </div>
                                <p
                                    v-if="document.can_send && document.sent_at"
                                    class="order-last col-span-full text-xs text-[var(--ui-ink-3)]"
                                >
                                    Último envio a
                                    {{ formatInstant(document.sent_at) }} ·
                                    {{ document.send_count }}×
                                    <template v-if="document.opened_at">
                                        · aberto a
                                        {{
                                            formatInstant(document.opened_at)
                                        }}</template
                                    >
                                </p>
                            </li>
                        </ul>
                    </div>
                    <div
                        v-if="documents.links.length > 3"
                        class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 p-4 dark:border-white/10"
                    >
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                            {{ documents.from }}–{{ documents.to }} de
                            {{ documents.total }}
                        </p>

                        <nav
                            class="flex flex-wrap gap-1"
                            aria-label="Paginação"
                        >
                            <template
                                v-for="link in documents.links"
                                :key="link.url ?? link.label"
                            >
                                <Link
                                    v-if="link.url"
                                    :href="link.url"
                                    preserve-scroll
                                    :aria-current="
                                        link.active ? 'page' : undefined
                                    "
                                    class="inline-flex h-9 min-w-9 items-center justify-center rounded-full px-2.5 text-xs font-semibold focus-ring transition"
                                    :class="
                                        link.active
                                            ? 'bg-brand-950 text-white dark:bg-zinc-100 dark:text-brand-950'
                                            : 'text-zinc-600 hover:bg-zinc-900/[0.05] dark:text-zinc-300 dark:hover:bg-white/5'
                                    "
                                    >{{ decodeEntities(link.label) }}</Link
                                >
                                <span
                                    v-else
                                    aria-disabled="true"
                                    class="inline-flex h-9 min-w-9 items-center justify-center rounded-full px-2.5 text-xs font-semibold text-zinc-300 dark:text-zinc-600"
                                    >{{ decodeEntities(link.label) }}</span
                                >
                            </template>
                        </nav>
                    </div>
                </section>
                <section
                    v-if="section === 'statement'"
                    aria-labelledby="account-label"
                    class="@container rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                >
                    <header class="p-4 sm:px-5">
                        <h2
                            id="account-label"
                            class="text-[0.9375rem] font-semibold text-[var(--ui-ink)]"
                        >
                            Conta corrente
                        </h2>
                        <p
                            class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Movimentos do mais antigo para o mais recente, com o
                            saldo após cada operação.
                        </p>
                    </header>
                    <p
                        v-if="!statement.length"
                        class="border-t border-[var(--ui-hairline)] p-8 text-center text-sm text-[var(--ui-ink-3)]"
                    >
                        Ainda não há movimentos na conta deste cliente.
                    </p>
                    <template v-else>
                        <div
                            class="profile-statement grid border-y border-[var(--ui-hairline)] bg-[var(--ui-wash)] px-4 py-3 text-xs font-[550] text-[var(--ui-ink-2)] sm:px-5"
                            aria-hidden="true"
                        >
                            <span>Documento</span
                            ><span class="hidden @xl:block">Data</span>
                            <span class="text-end @max-xl:hidden"
                                >Movimento ({{
                                    currencyLabel(currencyCode)
                                }})</span
                            ><span class="text-end"
                                >Saldo ({{ currencyLabel(currencyCode) }})</span
                            >
                        </div>
                        <ol class="divide-y divide-[var(--ui-hairline)]">
                            <li
                                v-for="entry in statement"
                                :key="entry.public_id"
                                class="profile-statement grid items-center px-4 py-3.5 text-[0.84375rem] [overflow-wrap:anywhere] text-[var(--ui-ink)] sm:px-5"
                            >
                                <div>
                                    <Link
                                        :href="
                                            register.url({
                                                query: {
                                                    documento: entry.public_id,
                                                },
                                            })
                                        "
                                        class="rounded font-semibold underline-offset-2 focus-ring hover:underline"
                                        >{{ entry.document_no ?? '—' }}</Link
                                    >
                                    <p
                                        class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                    >
                                        {{ entry.document_type_label }}
                                    </p>
                                </div>
                                <div
                                    class="text-[var(--ui-ink-2)] @max-xl:order-3 @max-xl:text-xs"
                                >
                                    {{ formatDate(entry.document_date) }}
                                    <p
                                        v-if="entry.days_past_due > 0"
                                        class="mt-1 text-xs text-[var(--ui-critical)]"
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
                                </div>
                                <div
                                    class="text-end tabular-nums @max-xl:order-4 @max-xl:text-xs"
                                    :class="
                                        entry.movement_minor < 0
                                            ? 'text-emerald-700 dark:text-emerald-400'
                                            : 'text-[var(--ui-ink-2)]'
                                    "
                                >
                                    <span class="@xl:sr-only">Mov. </span
                                    >{{ entry.movement_minor < 0 ? '−' : '+'
                                    }}{{
                                        amount(Math.abs(entry.movement_minor))
                                    }}
                                </div>
                                <div
                                    class="text-end font-[550] tabular-nums @max-xl:order-2"
                                >
                                    <span class="sr-only">Saldo </span
                                    >{{ amount(entry.balance_minor) }}
                                </div>
                            </li>
                        </ol>
                    </template>
                </section>
                <CollectionFollowUpForm
                    v-show="section === 'follow-up'"
                    :key="customer.public_id"
                    :customer-public-id="customer.public_id"
                    :follow-up="followUp"
                    :can-update="canUpdateFollowUp"
                    :recovery-scope="[
                        page.props.auth.user?.id ?? '',
                        page.props.currentWorkspace?.public_id ?? '',
                    ]"
                />
                <div
                    v-if="section === 'analysis'"
                    class="grid min-w-0 gap-4 xl:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]"
                    :class="{ 'xl:!grid-cols-1': !typeMix.length }"
                >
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
                            :points="trend"
                            :format="money"
                            :tick-format="axisAmount"
                            series-label="Este ano"
                            comparison-label="Ano anterior"
                        />
                    </ChartFrame>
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
                </div>
                <section
                    v-if="section === 'prices'"
                    class="viz min-w-0 overflow-hidden rounded-2xl surface"
                >
                    <header
                        class="border-b border-zinc-100 p-5 dark:border-white/10"
                    >
                        <h2
                            class="text-sm font-semibold text-zinc-950 dark:text-white"
                        >
                            Preços acordados
                        </h2>
                        <p
                            class="mt-1 text-sm/6 text-zinc-500 dark:text-zinc-400"
                        >
                            <template v-if="customer.price_list">
                                Estes preços têm prioridade sobre a tabela
                                <Link
                                    :href="
                                        priceListsIndex.url({
                                            query: {
                                                tabela: customer.price_list
                                                    .public_id,
                                            },
                                        })
                                    "
                                    class="font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300"
                                    >{{ customer.price_list.name }}</Link
                                >
                                deste cliente.
                            </template>
                            <template v-else>
                                Substituem o preço do catálogo quando facturar a
                                este cliente. Não está em nenhuma
                                <Link
                                    :href="priceListsIndex.url()"
                                    class="font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300"
                                    >tabela de preços</Link
                                >.
                            </template>
                        </p>
                    </header>

                    <ul
                        v-if="agreedPrices.length > 0"
                        class="divide-y divide-zinc-100 dark:divide-white/10"
                    >
                        <li
                            v-for="price in agreedPrices"
                            :key="price.id"
                            class="flex flex-wrap items-center gap-x-4 gap-y-1 p-4"
                        >
                            <div class="min-w-0 flex-1">
                                <p
                                    class="text-sm font-medium [overflow-wrap:anywhere] text-zinc-950 dark:text-white"
                                >
                                    {{ price.item }}
                                </p>
                                <p
                                    class="numeric text-xs [overflow-wrap:anywhere] text-zinc-500 dark:text-zinc-400"
                                >
                                    {{ price.code
                                    }}<span v-if="price.note">
                                        · {{ price.note }}</span
                                    >
                                </p>
                            </div>

                            <p class="text-right">
                                <span
                                    class="numeric text-sm font-medium text-zinc-950 dark:text-white"
                                    >{{ money(price.unit_price_minor) }}</span
                                >
                                <span
                                    v-if="
                                        price.list_price_minor !==
                                        price.unit_price_minor
                                    "
                                    class="block numeric text-xs text-zinc-500 line-through dark:text-zinc-400"
                                    >{{ money(price.list_price_minor) }}</span
                                >
                            </p>

                            <button
                                v-if="canUpdateFollowUp"
                                type="button"
                                class="icon-button text-zinc-400 focus-ring transition hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-400/10 dark:hover:text-rose-400"
                                :title="`Remover o preço acordado de ${price.item}`"
                                @click="removePrice(price.id, price.item)"
                            >
                                <span class="sr-only"
                                    >Remover preço de {{ price.item }}</span
                                >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </button>
                        </li>
                    </ul>

                    <p
                        v-else
                        class="px-5 py-10 text-center text-sm/6 text-zinc-500 dark:text-zinc-400"
                    >
                        Ainda não há preços exclusivos para este cliente.
                    </p>

                    <form
                        v-if="canUpdateFollowUp && catalogueOptions.length > 0"
                        class="flex flex-col gap-3 border-t border-zinc-100 p-4 sm:flex-row sm:items-start dark:border-white/10"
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
                                    v-model="priceForm.catalogue_item"
                                    :options="catalogueOptions"
                                    :invalid="!!priceForm.errors.catalogue_item"
                                    :describedby="
                                        priceForm.errors.catalogue_item
                                            ? 'agreed-catalogue-error'
                                            : undefined
                                    "
                                /></div
                        ></FormField>

                        <FormField
                            class="sm:w-40"
                            for="agreed-price"
                            label="Preço"
                            :error="priceError"
                            error-id="agreed-price-error"
                            ><DecimalInput
                                :scale="2"
                                fixed
                                id="agreed-price"
                                v-model="priceForm.unit_price"
                                @update:model-value="
                                    priceForm.clearErrors('unit_price')
                                "
                                placeholder="0,00"
                                :aria-invalid="priceError ? 'true' : undefined"
                                :aria-describedby="
                                    priceError
                                        ? 'agreed-price-error'
                                        : undefined
                                "
                        /></FormField>

                        <AppButton
                            variant="ink"
                            type="submit"
                            :disabled="
                                priceForm.processing ||
                                !priceForm.catalogue_item ||
                                !validAgreedPrice(priceForm.unit_price)
                            "
                            class="sm:mt-[1.65rem]"
                        >
                            <LoaderCircle
                                v-if="priceForm.processing"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />
                            <Plus v-else class="size-4" aria-hidden="true" />
                            Guardar preço
                        </AppButton>
                    </form>
                </section>
                <p
                    v-if="section !== 'follow-up' && section !== 'prices'"
                    class="text-xs/5 text-[var(--ui-ink-3)]"
                >
                    Apenas documentos em {{ currencyLabel(currencyCode) }}. Os
                    saldos reflectem os pagamentos registados até hoje.
                </p>
                <RecordDialog
                    :open="contactsOpen"
                    title="Contactos e condições"
                    :description="customer.name"
                    @close="contactsOpen = false"
                >
                    <section
                        aria-label="Contactos e condições"
                        class="grid gap-4 text-sm"
                    >
                        <a
                            v-if="customer.email"
                            :href="`mailto:${customer.email}`"
                            class="inline-flex min-w-0 items-center gap-3 rounded [overflow-wrap:anywhere] text-zinc-700 focus-ring hover:text-zinc-950 dark:text-zinc-300 dark:hover:text-white"
                        >
                            <Mail
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            {{ customer.email }}
                        </a>
                        <a
                            v-if="customer.phone"
                            :href="`tel:${customer.phone}`"
                            class="inline-flex min-w-0 items-center gap-3 rounded [overflow-wrap:anywhere] text-zinc-700 focus-ring hover:text-zinc-950 dark:text-zinc-300 dark:hover:text-white"
                        >
                            <Phone
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            {{ customer.phone }}
                        </a>
                        <span
                            v-if="customer.address_line"
                            class="inline-flex min-w-0 items-center gap-3 [overflow-wrap:anywhere] text-zinc-700 dark:text-zinc-300"
                        >
                            <MapPin
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            {{ customer.address_line }}
                        </span>
                        <span
                            class="inline-flex min-w-0 items-center gap-3 [overflow-wrap:anywhere] text-zinc-500 dark:text-[var(--ui-ink-3)]"
                        >
                            <Clock
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            Cliente desde
                            {{ formatInstant(customer.created_at) }}
                        </span>

                        <span
                            class="inline-flex min-w-0 items-center gap-3 [overflow-wrap:anywhere] text-zinc-700 dark:text-zinc-300"
                        >
                            <CalendarClock
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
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
                                    ? 'text-rose-700 dark:text-rose-400'
                                    : 'text-zinc-700 dark:text-zinc-300',
                                'inline-flex min-w-0 items-center gap-3 [overflow-wrap:anywhere]',
                            ]"
                        >
                            <Gauge
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            Limite {{ money(customer.credit_limit_minor) }}
                        </span>

                        <span
                            v-if="customer.auto_send_documents"
                            class="inline-flex min-w-0 items-center gap-3 [overflow-wrap:anywhere] text-zinc-700 dark:text-zinc-300"
                        >
                            <Send
                                class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            Envio automático por email activo
                        </span>
                    </section>
                </RecordDialog>
            </div>
        </div>
    </AppLayout>
</template>
<style scoped>
.profile-docs,
.profile-statement {
    column-gap: 1rem;
    grid-template-columns: repeat(2, minmax(0, 1fr));
}
.profile-statement {
    row-gap: 0.375rem;
}
@container (min-width:36rem) {
    .profile-statement {
        grid-template-columns: 1.15fr 1fr 1fr 1fr;
    }
}
@container (min-width:55rem) {
    .profile-docs {
        grid-template-columns:
            minmax(0, 1.35fr) minmax(6.75rem, 1fr) minmax(6rem, 1fr)
            repeat(3, minmax(0, 1fr)) 5.75rem;
    }
}
</style>
