<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ListOrdered,
    LoaderCircle,
    Plus,
    Receipt,
    Save,
    Undo2,
    Trash2,
    UserRound,
} from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import DraftHeader from '@/components/DraftHeader.vue';
import DraftRecoveryNotice from '@/components/DraftRecoveryNotice.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { parseScaled } from '@/lib/decimal';
import { currencyLabel } from '@/lib/pos-ui';
import { useDraftRecovery } from '@/lib/use-draft-recovery';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { selectedVat, vatFields } from '@/lib/vat';
import type { VatTreatment } from '@/lib/vat';
import { index as quotesIndex } from '@/routes/quotes';
import {
    convert as convertQuote,
    transition as transitionQuote,
    store as storeQuote,
    update as updateQuote,
} from '@/routes/quotes';
import type { SelectOption } from '@/types/select';

interface QuoteLineInput {
    product_code: string | null;
    product_description: string;
    unit_of_measure: string;
    quantity: string;
    unit_price: string;
    discount_rate: string;
    tax_type: string;
    tax_code: string | null;
    tax_percentage: string;
    tax_exemption_code: string | null;
}

interface CustomerOption {
    public_id: string;
    name: string;
    tax_identification_number: string | null;
    country_code: string;
    address_line: string | null;
    agreed_prices: Record<string, string>;
}

interface CatalogueOption {
    public_id: string;
    code: string;
    name: string;
    description: string | null;
    unit_of_measure: string;
    unit_price: string;
    tax_type: string;
    tax_code: string | null;
    tax_percentage: string;
    tax_exemption_code: string | null;
}

const props = defineProps<{
    recoveryScope: string;
    recoveryVersion: string;
    quote:
        | (Record<string, unknown> & {
              public_id: string;
              reference: string;
              status: string;
              status_label: string;
              is_editable: boolean;
              can_convert: boolean;
              establishment_public_id: string;
              customer_public_id: string | null;
              customer: {
                  name: string;
                  tax_identification_number: string | null;
                  country_code: string;
                  address_line: string | null;
              };
              notes: string | null;
              issue_date: string;
              valid_until: string;
              lines: QuoteLineInput[];
              gross_total_minor: number;
              converted_document: {
                  public_id: string;
                  document_no: string | null;
              } | null;
          })
        | null;
    establishments: SelectOption[];
    customers: CustomerOption[];
    catalogueItems: CatalogueOption[];
    taxTreatments: VatTreatment[];
    currencyCode: string;
}>();

function emptyLine(): QuoteLineInput {
    return {
        product_code: null,
        product_description: '',
        unit_of_measure: 'UN',
        quantity: '1',
        unit_price: '0.00',
        discount_rate: '0',
        ...vatFields(props.taxTreatments[0]),
    };
}

const todayDate = new Date();
const today = todayDate.toLocaleDateString('sv-SE');
const defaultValidUntil = new Date(todayDate);
defaultValidUntil.setDate(defaultValidUntil.getDate() + 30);

const form = useForm({
    establishment_public_id:
        props.quote?.establishment_public_id ??
        String(props.establishments[0]?.value ?? ''),
    customer_public_id: props.quote?.customer_public_id ?? '',
    customer: props.quote?.customer ?? {
        name: '',
        tax_identification_number: '',
        country_code: 'AO',
        address_line: '',
    },
    issue_date: props.quote?.issue_date.slice(0, 10) ?? today,
    valid_until:
        props.quote?.valid_until.slice(0, 10) ??
        defaultValidUntil.toLocaleDateString('sv-SE'),
    notes: props.quote?.notes ?? '',
    lines: props.quote?.lines ?? [emptyLine()],
});

const readOnly = computed(
    () => props.quote !== null && !props.quote.is_editable,
);

const markOwnVisit = useUnsavedChanges(
    () => !readOnly.value && form.isDirty,
    () => form.processing,
);

const page = usePage();
const recovery = useDraftRecovery({
    scope: () => [
        page.props.auth.user?.id ?? '',
        page.props.currentWorkspace?.public_id ?? '',
        props.recoveryScope,
    ],
    document: () => `quote:${props.quote?.public_id ?? 'new'}`,
    version: () => props.recoveryVersion,
    data: () => form.data(),
    restore: (data) => {
        for (const key of Object.keys(form.data())) {
            if (Object.hasOwn(data, key)) {
                Object.assign(form, { [key]: data[key as keyof typeof data] });
            }
        }
    },
    enabled: () => !readOnly.value,
});

const customerOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Cliente ocasional' },
    ...props.customers.map((customer) => ({
        value: customer.public_id,
        label: customer.name,
    })),
]);

const catalogueOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Escrever manualmente' },
    ...props.catalogueItems.map((item) => ({
        value: item.public_id,
        label: `${item.code} — ${item.name}`,
    })),
]);

const taxTreatmentOptions = computed<SelectOption[]>(() =>
    props.taxTreatments.map((treatment) => ({
        value: treatment.value,
        label: treatment.label,
    })),
);

const selectedCustomer = computed(() =>
    props.customers.find(
        (candidate) => candidate.public_id === form.customer_public_id,
    ),
);

function selectCustomer(): void {
    const customer = selectedCustomer.value;

    form.customer = customer
        ? {
              name: customer.name,
              tax_identification_number: customer.tax_identification_number,
              country_code: customer.country_code,
              address_line: customer.address_line,
          }
        : {
              name: '',
              tax_identification_number: '',
              country_code: 'AO',
              address_line: '',
          };
}

/** Filling a line from the catalogue, at the price agreed with this customer. */
function applyCatalogueItem(line: QuoteLineInput, publicId: string): void {
    const item = props.catalogueItems.find(
        (candidate) => candidate.public_id === publicId,
    );

    if (item === undefined) {
        return;
    }

    line.product_code = item.code;
    line.product_description = item.description ?? item.name;
    line.unit_of_measure = item.unit_of_measure;
    line.unit_price =
        selectedCustomer.value?.agreed_prices[item.public_id] ??
        item.unit_price;
    line.tax_type = item.tax_type;
    line.tax_code = item.tax_code;
    line.tax_percentage = item.tax_percentage;
    line.tax_exemption_code = item.tax_exemption_code;
}

function catalogueItemValue(line: QuoteLineInput): string {
    return (
        props.catalogueItems.find((item) => item.code === line.product_code)
            ?.public_id ?? ''
    );
}

function taxTreatmentValue(line: QuoteLineInput): string {
    return selectedVat(props.taxTreatments, line)?.value ?? '';
}

function applyTaxTreatment(line: QuoteLineInput, value: string): void {
    const treatment = props.taxTreatments.find(
        (candidate) => candidate.value === value,
    );

    if (treatment === undefined) {
        return;
    }

    line.tax_type = treatment.type;
    line.tax_code = treatment.code;
    line.tax_percentage = treatment.percentage;
    line.tax_exemption_code = treatment.exemption_code;
}

const removedLine = ref<{ line: QuoteLineInput; index: number } | null>(null);

function focusLine(index: number): void {
    void nextTick(() =>
        document.getElementById('quote-line-' + index + '-item')?.focus(),
    );
}

function addLine(): void {
    form.lines.push(emptyLine());
    focusLine(form.lines.length - 1);
}

function removeLine(index: number): void {
    const [line] = form.lines.splice(index, 1);

    if (line) {
        removedLine.value = { line, index };
        void nextTick(() =>
            document
                .getElementById('undo-quote-line')
                ?.focus({ preventScroll: true }),
        );
    }
}
function undoRemoval(): void {
    if (!removedLine.value) {
        return;
    }

    const { index, line } = removedLine.value;
    form.lines.splice(index, 0, line);
    removedLine.value = null;
    focusLine(index);
}

interface QuoteLineAmounts {
    base: bigint;
    discount: bigint;
    net: bigint;
    tax: bigint;
    gross: bigint;
}

function roundHalfUp(numerator: bigint, denominator: bigint): bigint {
    return (numerator + denominator / 2n) / denominator;
}

function roundUp(numerator: bigint, denominator: bigint): bigint {
    return numerator === 0n ? 0n : (numerator + denominator - 1n) / denominator;
}

/** Mirrors the server's integer arithmetic so every shown total is the saved one. */
function lineAmounts(line: QuoteLineInput): QuoteLineAmounts {
    const quantity = parseScaled(line.quantity || '0', 4) ?? 0n;
    const unitPrice = parseScaled(line.unit_price || '0', 2) ?? 0n;
    const discountRate = parseScaled(line.discount_rate || '0', 2) ?? 0n;
    const taxBasisPoints = parseScaled(line.tax_percentage || '0', 2) ?? 0n;
    const boundedDiscount = discountRate > 10_000n ? 10_000n : discountRate;
    const base = roundHalfUp(unitPrice * quantity, 10_000n);
    const net = roundHalfUp(
        unitPrice * (10_000n - boundedDiscount) * quantity,
        100_000_000n,
    );
    const discount = base - net;
    const tax = roundUp(net * taxBasisPoints, 10_000n);

    return {
        base,
        discount,
        net,
        tax,
        gross: net + tax,
    };
}

const quoteTotals = computed(() =>
    form.lines.reduce(
        (total, line) => {
            const amounts = lineAmounts(line);

            return {
                base: total.base + amounts.base,
                discount: total.discount + amounts.discount,
                net: total.net + amounts.net,
                tax: total.tax + amounts.tax,
                gross: total.gross + amounts.gross,
            };
        },
        { base: 0n, discount: 0n, net: 0n, tax: 0n, gross: 0n },
    ),
);

const integerFormatter = new Intl.NumberFormat('pt-AO', {
    maximumFractionDigits: 0,
});
const decimalSeparator =
    new Intl.NumberFormat('pt-AO')
        .formatToParts(1.1)
        .find((part) => part.type === 'decimal')?.value ?? ',';

function money(minor: bigint): string {
    const whole = minor / 100n;
    const fraction = (minor % 100n).toString().padStart(2, '0');

    return `${integerFormatter.format(whole)}${decimalSeparator}${fraction} ${currencyLabel(props.currencyCode)}`;
}

function lineError(index: number, field: string): string | undefined {
    return (form.errors as Record<string, string>)[
        'lines.' + index + '.' + field
    ];
}

function submit(): void {
    if (
        readOnly.value ||
        form.processing ||
        !form.lines.length ||
        recovery.pending.value !== null
    ) {
        return;
    }

    const submitted = JSON.parse(JSON.stringify(form.data()));
    recovery.beforeSave();
    const options = {
        preserveScroll: true,
        onBefore: markOwnVisit,
        onSuccess: () => {
            if (page.props.flash.error) {
                return;
            }

            form.defaults(submitted);
            removedLine.value = null;
            recovery.saved();
        },
        onFinish: recovery.finished,
    };

    if (props.quote === null) {
        form.post(storeQuote.url(), options);

        return;
    }

    form.put(updateQuote.url(props.quote.public_id), options);
}

function mark(status: 'sent' | 'accepted' | 'rejected'): void {
    if (props.quote === null || form.isDirty || form.processing) {
        return;
    }

    router.put(
        transitionQuote.url(props.quote.public_id),
        { status },
        { preserveScroll: true },
    );
}

function convert(): void {
    if (props.quote === null || form.isDirty || form.processing) {
        return;
    }

    router.post(convertQuote.url(props.quote.public_id));
}

const statusTone: Record<string, 'success' | 'warning' | 'neutral' | 'danger'> =
    {
        draft: 'neutral',
        sent: 'warning',
        accepted: 'success',
        rejected: 'danger',
        expired: 'neutral',
        converted: 'success',
    };
</script>

<template>
    <AppLayout>
        <Head :title="quote ? quote.reference : 'Novo orçamento'" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-5">
                <DraftHeader
                    :back="quotesIndex.url()"
                    back-label="Voltar a orçamentos"
                    :title="quote ? quote.reference : 'Novo orçamento'"
                >
                    <template #status>
                        <StatusBadge
                            v-if="quote"
                            :tone="statusTone[quote.status] ?? 'neutral'"
                            :label="quote.status_label"
                    /></template>
                    <p
                        class="text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)] tabular-nums"
                    >
                        <span class="sr-only">Total estimado</span
                        >{{ money(quoteTotals.gross) }}
                    </p>
                    <AppButton
                        v-if="!readOnly"
                        type="submit"
                        form="quote-editor"
                        variant="ink"
                        :disabled="
                            form.processing ||
                            !form.lines.length ||
                            recovery.pending.value !== null
                        "
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        <Save v-else class="size-4" aria-hidden="true" />
                        {{ quote ? 'Guardar alterações' : 'Criar orçamento' }}
                    </AppButton></DraftHeader
                >
                <FlashBanner />
                <DraftRecoveryNotice
                    :available="recovery.pending.value !== null"
                    :conflict="recovery.hasConflict.value"
                    :message="recovery.message.value"
                    @restore="recovery.restore"
                    @discard="recovery.discard"
                />

                <div
                    v-if="
                        quote &&
                        (['draft', 'sent'].includes(quote.status) ||
                            quote.can_convert)
                    "
                    class="flex flex-wrap items-center justify-end gap-3"
                >
                    <p
                        v-if="form.isDirty"
                        class="me-auto text-[0.8125rem] text-[var(--ui-ink-2)]"
                    >
                        Guarde as alterações para continuar.
                    </p>
                    <AppButton
                        variant="outline"
                        v-if="quote && quote.status === 'draft'"
                        :disabled="form.isDirty || form.processing"
                        @click="mark('sent')"
                    >
                        Marcar como enviado
                    </AppButton>
                    <AppButton
                        v-if="quote && quote.status === 'sent'"
                        variant="outline"
                        class="text-[var(--ui-positive)]"
                        :disabled="form.isDirty || form.processing"
                        @click="mark('accepted')"
                    >
                        Aceite
                    </AppButton>
                    <AppButton
                        v-if="quote && quote.status === 'sent'"
                        variant="outline"
                        class="text-[var(--ui-critical)]"
                        :disabled="form.isDirty || form.processing"
                        @click="mark('rejected')"
                    >
                        Recusado
                    </AppButton>

                    <AppButton
                        variant="ink"
                        v-if="quote?.can_convert"
                        :disabled="form.isDirty || form.processing"
                        @click="convert"
                    >
                        <Receipt class="size-4" aria-hidden="true" />
                        Criar rascunho de factura
                    </AppButton>
                </div>

                <p
                    v-if="quote?.converted_document"
                    class="rounded-2xl bg-emerald-50 p-4 text-sm/6 text-emerald-900 ring-1 ring-emerald-200 dark:bg-emerald-400/10 dark:text-emerald-200 dark:ring-emerald-400/20"
                >
                    Este orçamento já deu origem a um rascunho de factura.
                    Reveja o rascunho em Documentos.
                </p>

                <form id="quote-editor" @submit.prevent="submit">
                    <fieldset
                        :disabled="readOnly || recovery.pending.value !== null"
                        class="min-w-0 space-y-5"
                    >
                        <section class="rounded-2xl surface p-5">
                            <SectionHeading :icon="UserRound">
                                Cliente e validade
                                <template #description
                                    >Quem recebe o orçamento e até quando
                                    vale.</template
                                >
                            </SectionHeading>

                            <div
                                class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
                            >
                                <FormField
                                    class="xl:col-span-2"
                                    label="Cliente"
                                    for="quote-customer"
                                    :error="form.errors.customer_public_id"
                                    ><div>
                                        <SelectInput
                                            id="quote-customer"
                                            v-model="form.customer_public_id"
                                            :options="customerOptions"
                                            @update:model-value="selectCustomer"
                                        /></div
                                ></FormField>

                                <FormField
                                    for="quote-customer-name"
                                    label="Nome no orçamento"
                                    :error="form.errors['customer.name']"
                                    ><input
                                        id="quote-customer-name"
                                        v-model="form.customer.name"
                                        type="text"
                                        class="form-input"
                                /></FormField>

                                <FormField
                                    for="quote-customer-nif"
                                    :error="
                                        form.errors[
                                            'customer.tax_identification_number'
                                        ]
                                    "
                                    label="NIF"
                                    optional
                                    ><input
                                        id="quote-customer-nif"
                                        v-model="
                                            form.customer
                                                .tax_identification_number
                                        "
                                        type="text"
                                        class="form-input numeric"
                                /></FormField>

                                <FormField
                                    class="xl:col-span-2"
                                    for="quote-place"
                                    label="Estabelecimento"
                                    :error="form.errors.establishment_public_id"
                                    ><div>
                                        <SelectInput
                                            v-model="
                                                form.establishment_public_id
                                            "
                                            id="quote-place"
                                            :options="establishments"
                                        /></div
                                ></FormField>

                                <FormField
                                    for="quote-issue"
                                    label="Data"
                                    :error="form.errors.issue_date"
                                    ><DateInput
                                        id="quote-issue"
                                        v-model="form.issue_date"
                                        :clearable="false"
                                        aria-label="Data do orçamento"
                                /></FormField>

                                <FormField
                                    for="quote-valid"
                                    label="Válido até"
                                    :error="form.errors.valid_until"
                                    ><DateInput
                                        id="quote-valid"
                                        v-model="form.valid_until"
                                        :clearable="false"
                                        :min-date="form.issue_date"
                                        aria-label="Válido até"
                                /></FormField>
                            </div>
                        </section>

                        <section
                            class="@container/quote-lines rounded-2xl surface"
                        >
                            <header
                                class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ui-line)] p-5"
                            >
                                <SectionHeading :icon="ListOrdered"
                                    >Artigos e serviços</SectionHeading
                                >
                                <AppButton
                                    v-if="!readOnly && form.lines.length"
                                    size="sm"
                                    @click="addLine"
                                >
                                    <Plus
                                        class="size-4"
                                        aria-hidden="true"
                                    />Adicionar
                                </AppButton>
                            </header>
                            <p
                                v-if="removedLine"
                                class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ui-line)] bg-[var(--ui-head)] px-5 py-3 text-[0.8125rem] text-[var(--ui-ink-2)]"
                                role="status"
                            >
                                Linha {{ removedLine.index + 1 }} removida.
                                <AppButton
                                    id="undo-quote-line"
                                    size="sm"
                                    @click="undoRemoval"
                                    ><Undo2
                                        class="size-4"
                                        aria-hidden="true"
                                    />Desfazer</AppButton
                                >
                            </p>
                            <FormError
                                class="px-5"
                                :message="form.errors.lines"
                            />
                            <EmptyState
                                v-if="form.lines.length === 0"
                                bare
                                :icon="ListOrdered"
                                title="Ainda sem linhas"
                                description="Adicione o primeiro artigo ou serviço para calcular o total."
                            >
                                <AppButton
                                    v-if="!readOnly"
                                    variant="ink"
                                    size="sm"
                                    @click="addLine"
                                >
                                    <Plus class="size-4" aria-hidden="true" />
                                    Adicionar linha
                                </AppButton>
                            </EmptyState>

                            <ul v-else class="divide-y divide-[var(--ui-line)]">
                                <li
                                    v-for="(line, index) in form.lines"
                                    :key="index"
                                    class="grid min-w-0 grid-cols-12 items-start gap-x-3 gap-y-4 p-4 @min-[46rem]/quote-lines:gap-x-4 @min-[46rem]/quote-lines:p-5"
                                >
                                    <FormField
                                        class="col-span-12 min-w-0 @min-[46rem]/quote-lines:col-span-6"
                                        :for="`quote-line-${index}-item`"
                                        :label="'Artigo ' + (index + 1)"
                                        :error="
                                            lineError(index, 'product_code')
                                        "
                                    >
                                        <SelectInput
                                            :id="`quote-line-${index}-item`"
                                            :model-value="
                                                catalogueItemValue(line)
                                            "
                                            :options="catalogueOptions"
                                            :disabled="readOnly"
                                            @update:model-value="
                                                (value) =>
                                                    applyCatalogueItem(
                                                        line,
                                                        String(value),
                                                    )
                                            "
                                        />
                                    </FormField>
                                    <FormField
                                        class="col-span-3 min-w-0 @min-[46rem]/quote-lines:col-span-2"
                                        :for="`quote-line-${index}-quantity`"
                                        label="Qtd."
                                        :error="lineError(index, 'quantity')"
                                    >
                                        <DecimalInput
                                            :scale="4"
                                            :id="`quote-line-${index}-quantity`"
                                            v-model="line.quantity"
                                            aria-label="Quantidade"
                                        />
                                    </FormField>
                                    <FormField
                                        class="col-span-5 min-w-0 @min-[46rem]/quote-lines:col-span-2"
                                        :for="`quote-line-${index}-price`"
                                        label="Preço"
                                        :error="lineError(index, 'unit_price')"
                                    >
                                        <DecimalInput
                                            :scale="2"
                                            fixed
                                            :id="`quote-line-${index}-price`"
                                            v-model="line.unit_price"
                                        />
                                    </FormField>
                                    <FormField
                                        class="col-span-4 min-w-0 @min-[46rem]/quote-lines:col-span-2"
                                        :for="`quote-line-${index}-discount`"
                                        label="Desc. %"
                                        :error="
                                            lineError(index, 'discount_rate')
                                        "
                                    >
                                        <DecimalInput
                                            :scale="2"
                                            :id="`quote-line-${index}-discount`"
                                            v-model="line.discount_rate"
                                            aria-label="Desconto em percentagem"
                                        />
                                    </FormField>
                                    <FormField
                                        class="col-span-12 min-w-0 @min-[46rem]/quote-lines:col-span-6"
                                        :for="`quote-line-${index}-description`"
                                        label="Descrição"
                                        :error="
                                            lineError(
                                                index,
                                                'product_description',
                                            )
                                        "
                                    >
                                        <input
                                            :id="`quote-line-${index}-description`"
                                            v-model="line.product_description"
                                            type="text"
                                            placeholder="Indique o artigo ou serviço"
                                            :aria-label="`Descrição da linha ${index + 1}`"
                                            class="form-input"
                                        />
                                    </FormField>
                                    <FormField
                                        class="col-span-12 min-w-0 @min-[30rem]/quote-lines:col-span-7 @min-[46rem]/quote-lines:col-span-3"
                                        :for="`quote-line-${index}-tax`"
                                        label="Tratamento fiscal"
                                        :error="
                                            lineError(
                                                index,
                                                'tax_percentage',
                                            ) ??
                                            lineError(index, 'tax_code') ??
                                            lineError(
                                                index,
                                                'tax_exemption_code',
                                            )
                                        "
                                    >
                                        <SelectInput
                                            :id="`quote-line-${index}-tax`"
                                            :model-value="
                                                taxTreatmentValue(line)
                                            "
                                            :options="taxTreatmentOptions"
                                            :disabled="readOnly"
                                            @update:model-value="
                                                (value) =>
                                                    applyTaxTreatment(
                                                        line,
                                                        String(value),
                                                    )
                                            "
                                        />
                                    </FormField>
                                    <div
                                        class="col-span-12 flex min-w-0 items-center justify-between gap-2 self-end @min-[30rem]/quote-lines:col-span-5 @min-[46rem]/quote-lines:col-span-3"
                                    >
                                        <div class="min-w-0">
                                            <span
                                                class="text-xs font-medium text-[var(--ui-ink-3)]"
                                                >Total da linha</span
                                            >
                                            <p
                                                class="mt-1 text-[0.9375rem] font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)] tabular-nums"
                                            >
                                                {{
                                                    money(
                                                        lineAmounts(line).gross,
                                                    )
                                                }}
                                            </p>
                                            <p
                                                v-if="
                                                    lineAmounts(line).discount >
                                                    0n
                                                "
                                                class="mt-0.5 text-xs text-[var(--ui-positive)] tabular-nums"
                                            >
                                                −{{
                                                    money(
                                                        lineAmounts(line)
                                                            .discount,
                                                    )
                                                }}
                                            </p>
                                        </div>
                                        <button
                                            v-if="!readOnly"
                                            type="button"
                                            class="icon-button shrink-0 rounded-lg text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                                            :aria-label="
                                                'Remover linha ' + (index + 1)
                                            "
                                            @click="removeLine(index)"
                                        >
                                            <Trash2
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                        </button>
                                    </div>
                                </li>
                            </ul>
                            <div
                                class="flex flex-wrap items-start justify-between gap-5 rounded-b-2xl border-t border-[var(--ui-line)] bg-[var(--ui-head)] p-5"
                            >
                                <AppButton
                                    v-if="form.lines.length > 1 && !readOnly"
                                    size="sm"
                                    @click="addLine"
                                    ><Plus
                                        class="size-4"
                                        aria-hidden="true"
                                    />Adicionar linha</AppButton
                                >
                                <dl
                                    class="ms-auto w-full max-w-sm space-y-2 text-[0.84375rem]"
                                >
                                    <div
                                        class="flex flex-wrap justify-between gap-x-6 gap-y-1"
                                    >
                                        <dt
                                            class="text-zinc-500 dark:text-zinc-400"
                                        >
                                            Subtotal
                                        </dt>
                                        <dd
                                            class="numeric text-zinc-700 dark:text-zinc-200"
                                        >
                                            {{ money(quoteTotals.base) }}
                                        </dd>
                                    </div>
                                    <div
                                        v-if="quoteTotals.discount > 0n"
                                        class="flex flex-wrap justify-between gap-x-6 gap-y-1"
                                    >
                                        <dt
                                            class="text-zinc-500 dark:text-zinc-400"
                                        >
                                            Descontos
                                        </dt>
                                        <dd
                                            class="numeric text-emerald-700 dark:text-emerald-300"
                                        >
                                            −{{ money(quoteTotals.discount) }}
                                        </dd>
                                    </div>
                                    <div
                                        v-if="quoteTotals.discount > 0n"
                                        class="flex flex-wrap justify-between gap-x-6 gap-y-1"
                                    >
                                        <dt
                                            class="text-zinc-500 dark:text-zinc-400"
                                        >
                                            Líquido
                                        </dt>
                                        <dd
                                            class="numeric text-zinc-700 dark:text-zinc-200"
                                        >
                                            {{ money(quoteTotals.net) }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex flex-wrap justify-between gap-x-6 gap-y-1"
                                    >
                                        <dt
                                            class="text-zinc-500 dark:text-zinc-400"
                                        >
                                            IVA
                                        </dt>
                                        <dd
                                            class="numeric text-zinc-700 dark:text-zinc-200"
                                        >
                                            {{ money(quoteTotals.tax) }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex flex-wrap justify-between gap-x-6 gap-y-1 border-t border-zinc-200 pt-3 dark:border-white/10"
                                    >
                                        <dt
                                            class="font-semibold text-zinc-950 dark:text-white"
                                        >
                                            Total do orçamento
                                        </dt>
                                        <dd
                                            class="numeric text-xl font-semibold [overflow-wrap:anywhere] text-zinc-950 dark:text-white"
                                        >
                                            {{ money(quoteTotals.gross) }}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </section>

                        <section class="rounded-2xl surface p-5">
                            <label for="quote-notes" class="field-label"
                                >Notas
                                <span class="text-[var(--ui-ink-3)]"
                                    >(aparecem no orçamento)</span
                                ></label
                            >
                            <textarea
                                id="quote-notes"
                                v-model="form.notes"
                                rows="3"
                                class="mt-2 form-input"
                            />
                        </section>
                    </fieldset>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
