<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Ban,
    Box,
    ChevronDown,
    CircleCheck,
    FileDown,
    LoaderCircle,
    MapPin,
    PackagePlus,
    Plus,
    Printer,
    Save,
    Trash2,
    Truck,
    UserRound,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CountInput from '@/components/CountInput.vue';
import DateInput from '@/components/DateInput.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import DraftHeader from '@/components/DraftHeader.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { displayDecimal, parseScaled } from '@/lib/decimal';
import { currencyLabel } from '@/lib/pos-ui';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import {
    cancel as cancelTransportDocument,
    index as transportDocumentsIndex,
    issue as issueTransportDocument,
    pdf as transportDocumentPdf,
    print as printTransportDocument,
    store as storeTransportDocument,
    update as updateTransportDocument,
} from '@/routes/transport-documents';
import type { SelectOption } from '@/types/select';

interface AddressInput {
    address: string;
    city: string;
    province: string | null;
    country_code: string;
}

interface RecipientInput {
    name: string;
    tax_identification_number: string;
    country_code: string;
    address: string;
    city: string;
    province: string | null;
}

interface TransporterInput {
    name: string | null;
    tax_identification_number: string | null;
    vehicle_registration: string | null;
}

interface TransportLineInput {
    order_references?: { document_no: string; document_date: string }[];
    catalogue_item_public_id: string | null;
    product_code: string;
    product_description: string;
    quantity: string;
    unit_of_measure: string;
    unit_price: string;
    net_amount_minor?: number;
}

interface TransportDocumentForm {
    public_id: string;
    document_no: string | null;
    document_type: string;
    document_type_label: string;
    status: 'draft' | 'issued' | 'cancelled';
    status_label: string;
    is_editable: boolean;
    can_issue: boolean;
    can_cancel: boolean;
    revision: number;
    establishment_public_id: string;
    customer_public_id: string | null;
    movement_direction: 'incoming' | 'outgoing' | null;
    movement_date: string;
    movement_start_at: string;
    movement_end_at: string | null;
    recipient: RecipientInput;
    origin: AddressInput;
    destination: AddressInput;
    transporter: TransporterInput;
    gross_weight_kg: string | null;
    package_count: number | null;
    notes: string | null;
    currency_code: string;
    gross_total_minor: number;
    cancellation_reason: string | null;
    issued_at: string | null;
    cancelled_at: string | null;
    lines: TransportLineInput[];
}

interface EstablishmentOption extends SelectOption<string> {
    code: string;
    address: string;
    city: string;
    province: string | null;
    country_code: string;
}

interface CustomerOption {
    public_id: string;
    name: string;
    tax_identification_number: string | null;
    country_code: string;
    address: string;
    city: string;
    province: string | null;
}

interface CatalogueItemOption {
    public_id: string;
    code: string;
    name: string;
    description: string | null;
    unit_of_measure: string;
    unit_price: string;
    tracks_stock: boolean;
}

const props = defineProps<{
    transportDocument: TransportDocumentForm | null;
    types: (SelectOption<string> & { short_label: string })[];
    establishments: EstablishmentOption[];
    customers: CustomerOption[];
    catalogueItems: CatalogueItemOption[];
    currencyCode: string;
}>();

function emptyLine(): TransportLineInput {
    return {
        catalogue_item_public_id: null,
        product_code: '',
        product_description: '',
        quantity: '1.000',
        unit_of_measure: 'UN',
        unit_price: '0.00',
    };
}

function emptyRecipient(): RecipientInput {
    return {
        name: '',
        tax_identification_number: '',
        country_code: 'AO',
        address: '',
        city: '',
        province: '',
    };
}

const now = new Date();
const today = now.toLocaleDateString('sv-SE');
const currentTime = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
const initialEstablishment = props.establishments[0];

const form = useForm({
    document_type: props.transportDocument?.document_type ?? 'GR',
    establishment_public_id:
        props.transportDocument?.establishment_public_id ??
        String(initialEstablishment?.value ?? ''),
    customer_public_id: props.transportDocument?.customer_public_id ?? '',
    movement_direction:
        props.transportDocument?.movement_direction ?? 'outgoing',
    movement_date: props.transportDocument?.movement_date ?? today,
    movement_start_at:
        props.transportDocument?.movement_start_at ?? `${today} ${currentTime}`,
    movement_end_at: props.transportDocument?.movement_end_at ?? '',
    recipient: props.transportDocument?.recipient ?? emptyRecipient(),
    origin: props.transportDocument?.origin ?? {
        address: initialEstablishment?.address ?? '',
        city: initialEstablishment?.city ?? '',
        province: initialEstablishment?.province ?? '',
        country_code: initialEstablishment?.country_code ?? 'AO',
    },
    destination: props.transportDocument?.destination ?? {
        address: '',
        city: '',
        province: '',
        country_code: 'AO',
    },
    transporter: props.transportDocument?.transporter ?? {
        name: '',
        tax_identification_number: '',
        vehicle_registration: '',
    },
    gross_weight_kg: props.transportDocument?.gross_weight_kg ?? '',
    package_count: (props.transportDocument?.package_count ?? null) as
        number | string | null,
    notes: props.transportDocument?.notes ?? '',
    lines: props.transportDocument?.lines ?? [emptyLine()],
});

const readOnly = computed(
    () =>
        props.transportDocument !== null &&
        !props.transportDocument.is_editable,
);
const isReturnNote = computed(() => form.document_type === 'GD');
const customerOptions = computed<SelectOption<string>[]>(() => [
    { value: '', label: 'Destinatário ocasional' },
    ...props.customers.map((customer) => ({
        value: customer.public_id,
        label: customer.name,
        hint: customer.tax_identification_number ?? '',
    })),
]);
const catalogueOptions = computed<SelectOption<string>[]>(() => [
    { value: '', label: 'Linha manual' },
    ...props.catalogueItems.map((item) => ({
        value: item.public_id,
        label: `${item.code} — ${item.name}`,
        hint: item.tracks_stock ? 'Controla inventário' : '',
    })),
]);
const selectedCustomer = computed(() =>
    props.customers.find(
        (customer) => customer.public_id === form.customer_public_id,
    ),
);

function selectCustomer(): void {
    const customer = selectedCustomer.value;

    if (customer === undefined) {
        form.recipient = emptyRecipient();

        return;
    }

    form.recipient = {
        name: customer.name,
        tax_identification_number: customer.tax_identification_number ?? '',
        country_code: customer.country_code,
        address: customer.address,
        city: customer.city,
        province: customer.province,
    };
    form.destination = {
        address: customer.address,
        city: customer.city,
        province: customer.province,
        country_code: customer.country_code,
    };
}

watch(
    () => form.document_type,
    (documentType, previousDocumentType) => {
        if (documentType !== 'GD' || previousDocumentType === 'GD') {
            return;
        }

        form.customer_public_id = '';
        form.recipient = emptyRecipient();
    },
);

function selectEstablishment(): void {
    const selected = props.establishments.find(
        (establishment) => establishment.value === form.establishment_public_id,
    );

    if (selected === undefined) {
        return;
    }

    form.origin = {
        address: selected.address,
        city: selected.city,
        province: selected.province,
        country_code: selected.country_code,
    };
}

function applyCatalogueItem(line: TransportLineInput): void {
    const item = props.catalogueItems.find(
        (candidate) => candidate.public_id === line.catalogue_item_public_id,
    );

    if (item === undefined) {
        return;
    }

    line.product_code = item.code;
    line.product_description = item.description ?? item.name;
    line.unit_of_measure = item.unit_of_measure;
    line.unit_price = item.unit_price;
}

function addLine(): void {
    form.lines.push(emptyLine());
    focusGuideField('guide-line-' + (form.lines.length - 1));
}

function removeLine(index: number): void {
    if (form.lines.length > 1) {
        form.lines.splice(index, 1);
    }
}

function lineTotalMinor(line: TransportLineInput): bigint | null {
    const quantity = parseScaled(line.quantity, 3);
    const price = parseScaled(line.unit_price || '0', 2);

    return quantity === null || price === null
        ? null
        : (quantity * price) / 1000n;
}

const totalMinor = computed(() => {
    let total = 0n;

    for (const line of form.lines) {
        const amount = lineTotalMinor(line);

        if (amount === null) {
            return null;
        }

        total += amount;
    }

    return total;
});

function money(minor: bigint | null): string {
    if (minor === null) {
        return '—';
    }

    const value =
        (minor / 100n).toString() +
        '.' +
        (minor % 100n).toString().padStart(2, '0');

    return (
        displayDecimal(value, 2, true) + ' ' + currencyLabel(props.currencyCode)
    );
}

const markOwnVisit = useUnsavedChanges(
    () => !readOnly.value && form.isDirty,
    () => form.processing,
);

function focusGuideField(id: string) {
    void nextTick(() => {
        const element = document.getElementById(id);
        element?.focus({ preventScroll: true });
        element?.scrollIntoView({ block: 'center' });
    });
}

const validateDecimals = ref(false);
function lineError(index: number, field: 'quantity' | 'unit_price') {
    const value = form.lines[index][field];

    if (
        validateDecimals.value &&
        parseScaled(
            value || (field === 'quantity' ? '' : '0'),
            field === 'quantity' ? 3 : 2,
        ) === null
    ) {
        return field === 'quantity'
            ? 'Use uma quantidade com até três casas decimais.'
            : 'Use um preço com até duas casas decimais.';
    }

    return fieldError('lines.' + index + '.' + field);
}

const volumesError = computed(() =>
    typeof form.package_count === 'string'
        ? 'Indique um número inteiro de 0 a 1 000 000 000.'
        : form.errors.package_count,
);

function submit(): void {
    validateDecimals.value = true;

    if (totalMinor.value === null) {
        const index = form.lines.findIndex(
            (line) => lineTotalMinor(line) === null,
        );
        const field =
            parseScaled(form.lines[index].quantity, 3) === null
                ? 'quantity'
                : 'unit_price';
        focusGuideField('guide-line-' + index + '-' + field);

        return;
    }

    if (form.gross_weight_kg && parseScaled(form.gross_weight_kg, 3) === null) {
        form.setError(
            'gross_weight_kg',
            'Use um peso com até três casas decimais.',
        );
        focusGuideField('guide-weight');

        return;
    }

    if (typeof form.package_count === 'string') {
        form.setError(
            'package_count',
            'Indique um número inteiro de 0 a 1 000 000 000.',
        );
        focusGuideField('guide-volumes');

        return;
    }

    if (props.transportDocument === null) {
        form.post(storeTransportDocument.url(), {
            preserveScroll: true,
            onBefore: markOwnVisit,
        });

        return;
    }

    form.put(updateTransportDocument.url(props.transportDocument.public_id), {
        onBefore: markOwnVisit,
        preserveScroll: true,
    });
}

async function issueDocument(): Promise<void> {
    if (props.transportDocument === null || form.isDirty) {
        return;
    }

    const confirmed = await confirmAction({
        title: 'Emitir esta guia?',
        message:
            'A emissão atribui o número legal e congela destinatário, percurso e mercadorias. Depois só será possível anular com motivo.',
        confirmLabel: 'Emitir guia',
    });

    if (!confirmed) {
        return;
    }

    router.post(
        issueTransportDocument.url(props.transportDocument.public_id),
        { expected_revision: props.transportDocument.revision },
        { preserveScroll: true },
    );
}

const cancelDialogOpen = ref(false);
const cancelForm = useForm({ reason: '' });

function submitCancellation(): void {
    if (props.transportDocument === null) {
        return;
    }

    cancelForm.post(
        cancelTransportDocument.url(props.transportDocument.public_id),
        {
            preserveScroll: true,
            onSuccess: () => {
                cancelDialogOpen.value = false;
                cancelForm.reset();
            },
        },
    );
}

function fieldError(name: string): string | undefined {
    return (form.errors as Record<string, string>)[name];
}

const statusTone = computed<'success' | 'warning' | 'danger' | 'neutral'>(
    () => {
        if (props.transportDocument?.status === 'issued') {
            return 'success';
        }

        if (props.transportDocument?.status === 'cancelled') {
            return 'danger';
        }

        return 'warning';
    },
);
</script>

<template>
    <AppLayout>
        <Head :title="transportDocument?.document_no ?? 'Nova guia'" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-5">
                <DraftHeader
                    :back="transportDocumentsIndex.url()"
                    back-label="Voltar a guias e transporte"
                    :title="transportDocument?.document_no ?? 'Nova guia'"
                >
                    <template #status
                        ><StatusBadge
                            v-if="transportDocument"
                            :label="transportDocument.status_label"
                            :tone="statusTone"
                    /></template>
                    <template v-if="transportDocument?.document_no">
                        <AppButton
                            size="sm"
                            external
                            :href="
                                printTransportDocument.url(
                                    transportDocument.public_id,
                                )
                            "
                            target="_blank"
                            ><Printer
                                class="size-4"
                                aria-hidden="true"
                            />Imprimir</AppButton
                        >
                        <AppButton
                            size="sm"
                            external
                            :href="
                                transportDocumentPdf.url(
                                    transportDocument.public_id,
                                )
                            "
                            target="_blank"
                            ><FileDown
                                class="size-4"
                                aria-hidden="true"
                            />PDF</AppButton
                        >
                    </template>
                    <AppButton
                        v-if="!readOnly"
                        :variant="
                            transportDocument?.can_issue && !form.isDirty
                                ? 'outline'
                                : 'ink'
                        "
                        type="submit"
                        form="guide-editor"
                        :disabled="form.processing"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        /><Save v-else class="size-4" aria-hidden="true" />{{
                            transportDocument
                                ? 'Guardar alterações'
                                : 'Guardar rascunho'
                        }}
                    </AppButton>
                    <AppButton
                        variant="ink"
                        v-if="transportDocument?.can_issue"
                        :disabled="form.isDirty || form.processing"
                        @click="issueDocument"
                    >
                        <CircleCheck class="size-4" aria-hidden="true" />Emitir
                        guia
                    </AppButton>
                </DraftHeader>
                <FlashBanner />
                <div
                    class="flex flex-wrap items-center justify-between gap-3 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
                >
                    <p v-if="readOnly">
                        Os dados ficam bloqueados após a emissão.
                    </p>
                    <p v-else-if="form.isDirty && transportDocument">
                        Guarde as alterações antes de emitir.
                    </p>
                    <p v-else>
                        Confirme o percurso, as datas e as quantidades antes de
                        emitir.
                    </p>
                    <AppButton
                        v-if="transportDocument?.can_cancel"
                        variant="quiet"
                        size="sm"
                        class="text-[var(--ui-critical)]!"
                        @click="cancelDialogOpen = true"
                        ><Ban class="size-4" aria-hidden="true" />Anular
                        guia</AppButton
                    >
                </div>
                <div
                    v-if="transportDocument?.status === 'cancelled'"
                    class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200"
                >
                    <p class="font-semibold">Documento anulado</p>
                    <p class="mt-1">
                        {{ transportDocument.cancellation_reason }}
                    </p>
                </div>

                <form id="guide-editor" @submit.prevent="submit">
                    <fieldset
                        :disabled="readOnly"
                        class="min-w-0 space-y-5 disabled:opacity-90"
                    >
                        <section class="rounded-2xl surface p-5 sm:p-6">
                            <SectionHeading :icon="Truck">
                                Documento e horário
                                <template #description>
                                    O início do transporte deve ocorrer na data
                                    indicada.
                                </template></SectionHeading
                            >

                            <div
                                class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3"
                            >
                                <FormField
                                    for="guide-type"
                                    label="Tipo de guia"
                                    :error="fieldError('document_type')"
                                    ><SelectInput
                                        id="guide-type"
                                        v-model="form.document_type"
                                        :options="types"
                                        :disabled="readOnly"
                                /></FormField>
                                <FormField
                                    class="min-w-0"
                                    for="guide-place"
                                    label="Estabelecimento emissor"
                                    :error="
                                        fieldError('establishment_public_id')
                                    "
                                    ><SelectInput
                                        id="guide-place"
                                        v-model="form.establishment_public_id"
                                        :options="establishments"
                                        :disabled="readOnly"
                                        @change="selectEstablishment"
                                /></FormField>
                                <FormField
                                    for="guide-direction"
                                    label="Sentido do movimento"
                                    :error="fieldError('movement_direction')"
                                    ><SelectInput
                                        :disabled="readOnly"
                                        id="guide-direction"
                                        v-model="form.movement_direction"
                                        :options="[
                                            {
                                                value: 'outgoing',
                                                label: 'Saída de mercadorias',
                                            },
                                            {
                                                value: 'incoming',
                                                label: 'Entrada de mercadorias',
                                            },
                                        ]"
                                /></FormField>
                                <FormField
                                    for="guide-date"
                                    label="Data de emissão"
                                    :error="fieldError('movement_date')"
                                    ><DateInput
                                        id="guide-date"
                                        v-model="form.movement_date"
                                        :disabled="readOnly"
                                        :clearable="false"
                                /></FormField>
                                <FormField
                                    for="guide-start"
                                    label="Início"
                                    :error="fieldError('movement_start_at')"
                                    ><DateInput
                                        id="guide-start"
                                        v-model="form.movement_start_at"
                                        with-time
                                        :disabled="readOnly"
                                        :clearable="false"
                                /></FormField>
                                <FormField
                                    class="min-w-0"
                                    for="guide-end"
                                    label="Fim previsto"
                                    optional
                                    :error="fieldError('movement_end_at')"
                                    ><DateInput
                                        id="guide-end"
                                        v-model="form.movement_end_at"
                                        with-time
                                        :disabled="readOnly"
                                /></FormField>
                            </div>
                        </section>

                        <section class="grid grid-cols-1 gap-5 xl:grid-cols-2">
                            <article class="rounded-2xl surface p-5 sm:p-6">
                                <SectionHeading :icon="UserRound">
                                    {{
                                        isReturnNote
                                            ? 'Fornecedor da devolução'
                                            : 'Destinatário'
                                    }}
                                    <template #description>
                                        <template v-if="isReturnNote">
                                            Identifique o fornecedor a quem vai
                                            devolver os bens.
                                        </template>
                                        <template v-else>
                                            Seleccione um cliente ou registe os
                                            dados desta entrega.
                                        </template>
                                    </template></SectionHeading
                                >
                                <div class="mt-5 space-y-4">
                                    <FormField
                                        for="guide-customer"
                                        v-if="!isReturnNote"
                                        label="Cliente guardado"
                                        :error="
                                            fieldError('customer_public_id')
                                        "
                                        ><SelectInput
                                            id="guide-customer"
                                            v-model="form.customer_public_id"
                                            :options="customerOptions"
                                            :disabled="readOnly"
                                            @change="selectCustomer"
                                    /></FormField>
                                    <div
                                        class="grid grid-cols-1 gap-4 sm:grid-cols-2"
                                    >
                                        <label class="block sm:col-span-2">
                                            <span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Nome ou razão social</span
                                            >
                                            <input
                                                v-model="form.recipient.name"
                                                type="text"
                                                class="form-input"
                                            />
                                            <FormError
                                                :message="
                                                    fieldError('recipient.name')
                                                "
                                            />
                                        </label>
                                        <label class="block">
                                            <span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >NIF</span
                                            >
                                            <input
                                                v-model="
                                                    form.recipient
                                                        .tax_identification_number
                                                "
                                                type="text"
                                                class="form-input numeric"
                                            />
                                            <FormError
                                                :message="
                                                    fieldError(
                                                        'recipient.tax_identification_number',
                                                    )
                                                "
                                            />
                                        </label>
                                        <label class="block">
                                            <span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >País</span
                                            >
                                            <input
                                                v-model="
                                                    form.recipient.country_code
                                                "
                                                type="text"
                                                maxlength="2"
                                                class="form-input uppercase"
                                            />
                                        </label>
                                    </div>
                                </div>
                            </article>

                            <article class="rounded-2xl surface p-5 sm:p-6">
                                <SectionHeading :icon="MapPin">
                                    {{
                                        isReturnNote
                                            ? 'Morada do fornecedor'
                                            : 'Morada do destinatário'
                                    }}
                                    <template #description>
                                        Esta morada identifica a contraparte,
                                        mesmo quando o destino físico é outro.
                                    </template></SectionHeading
                                >
                                <div
                                    class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2"
                                >
                                    <label class="block sm:col-span-2">
                                        <span
                                            class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                            >Morada</span
                                        >
                                        <input
                                            v-model="form.recipient.address"
                                            type="text"
                                            class="form-input"
                                        />
                                        <FormError
                                            :message="
                                                fieldError('recipient.address')
                                            "
                                        />
                                    </label>
                                    <label class="block">
                                        <span
                                            class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                            >Localidade</span
                                        >
                                        <input
                                            v-model="form.recipient.city"
                                            type="text"
                                            class="form-input"
                                        />
                                        <FormError
                                            :message="
                                                fieldError('recipient.city')
                                            "
                                        />
                                    </label>
                                    <label class="block">
                                        <span
                                            class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                            >Província</span
                                        >
                                        <input
                                            v-model="form.recipient.province"
                                            type="text"
                                            class="form-input"
                                        />
                                    </label>
                                </div>
                            </article>
                        </section>

                        <section class="rounded-2xl surface p-5 sm:p-6">
                            <SectionHeading :icon="MapPin">
                                Percurso
                                <template #description>
                                    Registe o ponto exacto de carga e o local
                                    onde a mercadoria será entregue.
                                </template></SectionHeading
                            >
                            <div
                                class="mt-5 grid grid-cols-1 gap-6 lg:grid-cols-2"
                            >
                                <div
                                    class="rounded-xl border border-zinc-200 p-4 dark:border-white/10"
                                >
                                    <p class="eyebrow text-[var(--ui-ink-3)]">
                                        Origem / carga
                                    </p>
                                    <div
                                        class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2"
                                    >
                                        <label class="block sm:col-span-2"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Morada</span
                                            ><input
                                                v-model="form.origin.address"
                                                type="text"
                                                class="form-input" /><FormError
                                                :message="
                                                    fieldError('origin.address')
                                                "
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Localidade</span
                                            ><input
                                                v-model="form.origin.city"
                                                type="text"
                                                class="form-input" /><FormError
                                                :message="
                                                    fieldError('origin.city')
                                                "
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Província</span
                                            ><input
                                                v-model="form.origin.province"
                                                type="text"
                                                class="form-input"
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >País</span
                                            ><input
                                                v-model="
                                                    form.origin.country_code
                                                "
                                                type="text"
                                                maxlength="2"
                                                class="form-input uppercase"
                                        /></label>
                                    </div>
                                </div>
                                <div
                                    class="rounded-xl border border-zinc-200 p-4 dark:border-white/10"
                                >
                                    <p class="eyebrow text-[var(--ui-ink-3)]">
                                        Destino / descarga
                                    </p>
                                    <div
                                        class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2"
                                    >
                                        <label class="block sm:col-span-2"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Morada</span
                                            ><input
                                                v-model="
                                                    form.destination.address
                                                "
                                                type="text"
                                                class="form-input" /><FormError
                                                :message="
                                                    fieldError(
                                                        'destination.address',
                                                    )
                                                "
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Localidade</span
                                            ><input
                                                v-model="form.destination.city"
                                                type="text"
                                                class="form-input" /><FormError
                                                :message="
                                                    fieldError(
                                                        'destination.city',
                                                    )
                                                "
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >Província</span
                                            ><input
                                                v-model="
                                                    form.destination.province
                                                "
                                                type="text"
                                                class="form-input"
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                >País</span
                                            ><input
                                                v-model="
                                                    form.destination
                                                        .country_code
                                                "
                                                type="text"
                                                maxlength="2"
                                                class="form-input uppercase"
                                        /></label>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <section class="rounded-2xl surface p-5 sm:p-6">
                            <div
                                class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
                            >
                                <SectionHeading :icon="Box">
                                    Mercadorias
                                    <template #description>
                                        Indique a quantidade e a unidade de cada
                                        artigo.
                                    </template></SectionHeading
                                >
                                <AppButton variant="outline" @click="addLine">
                                    <Plus class="size-4" aria-hidden="true" />
                                    Nova linha
                                </AppButton>
                            </div>

                            <div class="mt-5 space-y-3">
                                <article
                                    v-for="(line, index) in form.lines"
                                    :key="index"
                                    class="@container/goods rounded-xl border border-[var(--ui-line)] p-4"
                                >
                                    <div
                                        class="grid grid-cols-12 items-start gap-x-3 gap-y-4 @min-[42rem]/goods:gap-x-4"
                                    >
                                        <div
                                            class="col-span-12 min-w-0 @min-[42rem]/goods:col-span-5"
                                        >
                                            <label
                                                :for="`guide-line-${index}`"
                                                class="mb-1.5 block text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                                >Artigo</label
                                            >
                                            <SelectInput
                                                :id="`guide-line-${index}`"
                                                :model-value="
                                                    line.catalogue_item_public_id ??
                                                    ''
                                                "
                                                :options="catalogueOptions"
                                                :disabled="readOnly"
                                                @update:model-value="
                                                    line.catalogue_item_public_id =
                                                        String($event) || null
                                                "
                                                @change="
                                                    applyCatalogueItem(line)
                                                "
                                            />
                                        </div>
                                        <label
                                            class="col-span-12 min-w-0 @min-[42rem]/goods:col-span-2"
                                            ><span
                                                class="mb-1.5 block text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                                >Código</span
                                            ><input
                                                v-model="line.product_code"
                                                type="text"
                                                class="form-input numeric" /><FormError
                                                :message="
                                                    fieldError(
                                                        `lines.${index}.product_code`,
                                                    )
                                                "
                                        /></label>
                                        <label
                                            class="col-span-12 min-w-0 @min-[42rem]/goods:col-span-5"
                                            ><span
                                                class="mb-1.5 block text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                                >Descrição</span
                                            ><input
                                                v-model="
                                                    line.product_description
                                                "
                                                type="text"
                                                class="form-input" /><FormError
                                                :message="
                                                    fieldError(
                                                        `lines.${index}.product_description`,
                                                    )
                                                "
                                        /></label>
                                        <label
                                            class="col-span-6 min-w-0 @min-[42rem]/goods:col-span-2"
                                            ><span
                                                class="mb-1.5 block text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                                >Qtd.</span
                                            ><DecimalInput
                                                :id="`guide-line-${index}-quantity`"
                                                :scale="3"
                                                v-model="line.quantity"
                                                :aria-invalid="
                                                    lineError(index, 'quantity')
                                                        ? true
                                                        : undefined
                                                "
                                                class="text-right" /><FormError
                                                :message="
                                                    lineError(index, 'quantity')
                                                "
                                        /></label>
                                        <label
                                            class="col-span-6 min-w-0 @min-[42rem]/goods:col-span-2"
                                            ><span
                                                class="mb-1.5 block text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                                >Un.</span
                                            ><input
                                                v-model="line.unit_of_measure"
                                                type="text"
                                                class="form-input text-center uppercase"
                                        /></label>

                                        <label
                                            class="col-span-12 min-w-0 @min-[42rem]/goods:col-span-3"
                                            ><span
                                                class="mb-1.5 block text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                                >Preço unitário</span
                                            ><DecimalInput
                                                :id="`guide-line-${index}-unit_price`"
                                                :scale="2"
                                                fixed
                                                v-model="line.unit_price"
                                                :aria-invalid="
                                                    lineError(
                                                        index,
                                                        'unit_price',
                                                    )
                                                        ? true
                                                        : undefined
                                                "
                                                class="text-right" /><FormError
                                                :message="
                                                    lineError(
                                                        index,
                                                        'unit_price',
                                                    )
                                                "
                                        /></label>
                                        <div
                                            class="col-span-9 min-w-0 self-center [overflow-wrap:anywhere] @min-[42rem]/goods:col-span-4 @min-[42rem]/goods:text-end"
                                        >
                                            <p
                                                class="mb-1.5 text-xs font-semibold text-zinc-600 dark:text-zinc-400"
                                            >
                                                Valor da linha
                                            </p>
                                            <p
                                                class="numeric text-sm font-semibold text-zinc-950 dark:text-white"
                                            >
                                                {{
                                                    money(lineTotalMinor(line))
                                                }}
                                            </p>
                                        </div>
                                        <div
                                            class="col-span-3 flex items-end justify-end self-end @min-[42rem]/goods:col-span-1"
                                        >
                                            <button
                                                type="button"
                                                class="icon-button text-zinc-400 focus-ring hover:bg-rose-50 hover:text-rose-700 disabled:hidden dark:hover:bg-rose-500/10 dark:hover:text-rose-300"
                                                :disabled="
                                                    form.lines.length === 1
                                                "
                                                :aria-label="
                                                    'Remover linha ' +
                                                    (index + 1)
                                                "
                                                @click="removeLine(index)"
                                            >
                                                <Trash2
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />
                                            </button>
                                        </div>
                                    </div>
                                </article>
                            </div>
                            <details class="group mt-4">
                                <summary
                                    class="flex min-h-10 cursor-pointer list-none items-center gap-2 rounded-lg text-sm font-semibold text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] [&::-webkit-details-marker]:hidden"
                                >
                                    <ChevronDown
                                        class="size-4 shrink-0 text-[var(--ui-ink-3)] group-open:rotate-180 motion-safe:transition-transform"
                                        aria-hidden="true"
                                    />Documentos de origem por artigo
                                </summary>
                                <div
                                    v-for="(line, index) in form.lines"
                                    :key="index"
                                    class="mt-3 space-y-2"
                                >
                                    <p class="text-sm">
                                        {{ index + 1 }} ·
                                        {{
                                            line.product_description || 'Artigo'
                                        }}
                                    </p>
                                    <div
                                        v-for="(
                                            reference, referenceIndex
                                        ) in line.order_references"
                                        :key="referenceIndex"
                                        class="flex flex-wrap items-end gap-2"
                                    >
                                        <label class="block"
                                            ><span class="text-xs"
                                                >Número do documento</span
                                            ><input
                                                v-model="reference.document_no"
                                                class="form-input"
                                                maxlength="60" /><FormError
                                                :message="
                                                    fieldError(
                                                        `lines.${index}.order_references.${referenceIndex}.document_no`,
                                                    )
                                                "
                                        /></label>
                                        <label class="block"
                                            ><span class="text-xs"
                                                >Data do documento</span
                                            ><DateInput
                                                v-model="
                                                    reference.document_date
                                                " /><FormError
                                                :message="
                                                    fieldError(
                                                        `lines.${index}.order_references.${referenceIndex}.document_date`,
                                                    )
                                                "
                                        /></label>
                                        <button
                                            type="button"
                                            class="text-sm underline"
                                            @click="
                                                line.order_references?.splice(
                                                    referenceIndex,
                                                    1,
                                                )
                                            "
                                        >
                                            Remover
                                        </button>
                                    </div>
                                    <button
                                        type="button"
                                        class="text-sm underline pointer-coarse:min-h-11"
                                        @click="
                                            (line.order_references ??= []).push(
                                                {
                                                    document_no: '',
                                                    document_date:
                                                        form.movement_date,
                                                },
                                            )
                                        "
                                    >
                                        Adicionar referência
                                    </button>
                                </div>
                            </details>
                            <FormError :message="fieldError('lines')" />

                            <div
                                class="mt-5 flex justify-end border-t border-zinc-100 pt-5 dark:border-white/10"
                            >
                                <div class="w-full max-w-sm">
                                    <div
                                        class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1"
                                    >
                                        <span
                                            class="text-sm font-medium text-zinc-600 dark:text-zinc-400"
                                        >
                                            Valor total da mercadoria
                                        </span>
                                        <span
                                            class="numeric text-xl font-semibold text-zinc-950 dark:text-white"
                                        >
                                            {{ money(totalMinor) }}
                                        </span>
                                    </div>
                                    <p
                                        class="mt-1 text-right text-xs text-[var(--ui-ink-3)]"
                                    >
                                        Esta guia regista a movimentação dos
                                        bens.
                                    </p>
                                </div>
                            </div>
                        </section>

                        <section class="grid grid-cols-1 gap-5 xl:grid-cols-2">
                            <article class="rounded-2xl surface p-5 sm:p-6">
                                <SectionHeading :icon="PackagePlus">
                                    Transporte e carga
                                    <template #description>
                                        Dados úteis para identificar o veículo e
                                        a carga.
                                    </template></SectionHeading
                                >
                                <div
                                    class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2"
                                >
                                    <label class="block sm:col-span-2"
                                        ><span
                                            class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                            >Transportador</span
                                        ><input
                                            v-model="form.transporter.name"
                                            type="text"
                                            class="form-input"
                                    /></label>
                                    <label class="block"
                                        ><span
                                            class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                            >NIF do transportador</span
                                        ><input
                                            v-model="
                                                form.transporter
                                                    .tax_identification_number
                                            "
                                            type="text"
                                            class="form-input numeric"
                                    /></label>
                                    <label class="block"
                                        ><span
                                            class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                            >Matrícula</span
                                        ><input
                                            v-model="
                                                form.transporter
                                                    .vehicle_registration
                                            "
                                            type="text"
                                            class="form-input numeric uppercase"
                                    /></label>
                                    <FormField
                                        for="guide-weight"
                                        label="Peso bruto (kg)"
                                        :error="form.errors.gross_weight_kg"
                                        error-id="guide-weight-error"
                                    >
                                        <DecimalInput
                                            id="guide-weight"
                                            v-model="form.gross_weight_kg"
                                            :scale="3"
                                            placeholder="0,000"
                                            :aria-invalid="
                                                !!form.errors.gross_weight_kg
                                            "
                                            :aria-describedby="
                                                form.errors.gross_weight_kg
                                                    ? 'guide-weight-error'
                                                    : undefined
                                            "
                                            @update:model-value="
                                                form.clearErrors(
                                                    'gross_weight_kg',
                                                )
                                            "
                                        />
                                    </FormField>
                                    <FormField
                                        for="guide-volumes"
                                        label="Volumes"
                                        :error="volumesError"
                                        error-id="guide-volumes-error"
                                    >
                                        <CountInput
                                            id="guide-volumes"
                                            v-model="form.package_count"
                                            label="número de volumes"
                                            :max="1000000000"
                                            :aria-invalid="!!volumesError"
                                            :aria-describedby="
                                                volumesError
                                                    ? 'guide-volumes-error'
                                                    : undefined
                                            "
                                            @update:model-value="
                                                form.clearErrors(
                                                    'package_count',
                                                )
                                            "
                                        />
                                    </FormField>
                                </div>
                            </article>
                            <article class="rounded-2xl surface p-5 sm:p-6">
                                <label class="block"
                                    ><span
                                        class="mb-1.5 block font-semibold text-zinc-950 dark:text-white"
                                        >Observações</span
                                    ><textarea
                                        v-model="form.notes"
                                        rows="7"
                                        class="form-input [--form-resize:vertical] [--form-rows:7]"
                                        placeholder="Instruções de entrega, referência interna ou condição da mercadoria."
                                    />
                                </label>
                                <p class="mt-2 text-xs text-[var(--ui-ink-3)]">
                                    Depois de emitir, já não pode alterar as
                                    observações.
                                </p>
                            </article>
                        </section>
                    </fieldset>
                </form>
            </div>
        </div>

        <RecordDialog
            eyebrow="Guias e transporte"
            :open="cancelDialogOpen"
            title="Anular guia"
            description="A guia fica no registo com o estado anulado e o motivo indicado."
            @close="cancelDialogOpen = false"
        >
            <form class="space-y-4" @submit.prevent="submitCancellation">
                <label class="block"
                    ><span
                        class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                        >Motivo da anulação</span
                    ><textarea
                        v-model="cancelForm.reason"
                        rows="3"
                        maxlength="50"
                        class="form-input"
                        placeholder="Transporte cancelado pelo destinatário" /><FormError
                        :message="cancelForm.errors.reason"
                /></label>
                <div class="flex flex-wrap justify-end gap-2">
                    <AppButton @click="cancelDialogOpen = false"
                        >Manter guia</AppButton
                    >
                    <AppButton
                        variant="danger"
                        type="submit"
                        :disabled="cancelForm.processing"
                        ><LoaderCircle
                            v-if="cancelForm.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        /><Ban
                            v-else
                            class="size-4"
                            aria-hidden="true"
                        />Confirmar anulação</AppButton
                    >
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
