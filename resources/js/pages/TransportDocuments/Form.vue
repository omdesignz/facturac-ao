<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Ban,
    CircleCheck,
    FileDown,
    LoaderCircle,
    Plus,
    Printer,
    Save,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { currencyLabel } from '@/lib/pos-ui';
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
    package_count: props.transportDocument?.package_count ?? null,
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
}

function removeLine(index: number): void {
    if (form.lines.length > 1) {
        form.lines.splice(index, 1);
    }
}

function numeric(value: string | number | null): number {
    const parsed = Number(String(value ?? '0').replace(',', '.'));

    return Number.isFinite(parsed) ? parsed : 0;
}

function lineTotalMinor(line: TransportLineInput): number {
    const quantityUnits = Math.round(numeric(line.quantity) * 1000);
    const unitPriceMinor = Math.round(numeric(line.unit_price) * 100);

    return Math.trunc((quantityUnits * unitPriceMinor) / 1000);
}

const totalMinor = computed(() =>
    form.lines.reduce((total, line) => total + lineTotalMinor(line), 0),
);
const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function money(minor: number): string {
    return `${moneyFormatter.format(minor / 100)} ${currencyLabel(props.currencyCode)}`;
}

function submit(): void {
    if (props.transportDocument === null) {
        form.post(storeTransportDocument.url(), { preserveScroll: true });

        return;
    }

    form.put(updateTransportDocument.url(props.transportDocument.public_id), {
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

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <FlashBanner />

                <header
                    class="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between"
                >
                    <div>
                        <Link
                            :href="transportDocumentsIndex.url()"
                            class="inline-flex items-center gap-2 rounded text-sm font-semibold text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                        >
                            <ArrowLeft class="size-4" aria-hidden="true" />
                            Guias e transporte
                        </Link>
                        <div class="mt-4 flex flex-wrap items-center gap-3">
                            <h1
                                class="text-[1.375rem] leading-[1.2] font-[650] tracking-[-0.025em] text-balance text-[var(--ui-ink)]"
                            >
                                {{
                                    transportDocument?.document_no ??
                                    'Nova guia'
                                }}
                            </h1>
                            <StatusBadge
                                v-if="transportDocument"
                                :label="transportDocument.status_label"
                                :tone="statusTone"
                            />
                        </div>
                        <p
                            class="mt-1.5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            A guia acompanha a mercadoria desde a origem ao
                            destino. Confirme datas, moradas e quantidades antes
                            de emitir.
                        </p>
                    </div>

                    <div
                        v-if="transportDocument?.document_no"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <AppButton
                            variant="outline"
                            external
                            :href="
                                printTransportDocument.url(
                                    transportDocument.public_id,
                                )
                            "
                            target="_blank"
                        >
                            <Printer class="size-4" aria-hidden="true" />
                            Imprimir
                        </AppButton>
                        <AppButton
                            variant="outline"
                            external
                            :href="
                                transportDocumentPdf.url(
                                    transportDocument.public_id,
                                )
                            "
                            target="_blank"
                        >
                            <FileDown class="size-4" aria-hidden="true" />
                            PDF
                        </AppButton>
                    </div>
                </header>

                <div
                    v-if="transportDocument?.status === 'cancelled'"
                    class="notice notice-critical"
                >
                    <p class="font-semibold">Documento anulado</p>
                    <p class="mt-1">
                        {{ transportDocument.cancellation_reason }}
                    </p>
                </div>

                <form class="space-y-6" @submit.prevent="submit">
                    <!-- One sheet, like the printed guide: a hairline between parts,
                         the part named on the left. -->
                    <fieldset
                        :disabled="readOnly"
                        class="divide-y divide-[var(--ui-line)] rounded-xl bg-[var(--surface-raised)] shadow-[var(--ui-paper-shadow)] disabled:opacity-90"
                    >
                        <section
                            class="grid gap-x-10 gap-y-5 p-5 sm:p-7 xl:grid-cols-[13rem_minmax(0,1fr)]"
                        >
                            <SectionHeading class="items-start! self-start">
                                Documento e horário
                                <template #description>
                                    O início do transporte deve ocorrer na data
                                    indicada.
                                </template></SectionHeading
                            >

                            <div
                                class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"
                            >
                                <FormField
                                    label="Tipo de guia"
                                    :error="fieldError('document_type')"
                                    ><SelectInput
                                        v-model="form.document_type"
                                        :options="types"
                                        :disabled="readOnly"
                                /></FormField>
                                <FormField
                                    label="Estabelecimento emissor"
                                    :error="
                                        fieldError('establishment_public_id')
                                    "
                                    ><SelectInput
                                        v-model="form.establishment_public_id"
                                        :options="establishments"
                                        :disabled="readOnly"
                                        @change="selectEstablishment"
                                /></FormField>
                                <FormField
                                    label="Sentido do movimento"
                                    :error="fieldError('movement_direction')"
                                    ><SelectInput
                                        :disabled="readOnly"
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

                        <section
                            class="grid gap-x-10 gap-y-5 p-5 sm:p-7 xl:grid-cols-[13rem_minmax(0,1fr)]"
                        >
                            <SectionHeading class="items-start! self-start">
                                {{
                                    isReturnNote
                                        ? 'Fornecedor da devolução'
                                        : 'Destinatário'
                                }}
                                <template #description>
                                    <template v-if="isReturnNote">
                                        A quem os bens são devolvidos. A morada
                                        identifica o fornecedor, mesmo que o
                                        destino seja outro.
                                    </template>
                                    <template v-else>
                                        Escolha um cliente ou escreva os dados
                                        desta entrega. A morada identifica quem
                                        recebe, mesmo que o destino seja outro.
                                    </template>
                                </template></SectionHeading
                            >
                            <div class="space-y-4">
                                <FormField
                                    v-if="!isReturnNote"
                                    label="Cliente guardado"
                                    :error="fieldError('customer_public_id')"
                                    ><SelectInput
                                        v-model="form.customer_public_id"
                                        :options="customerOptions"
                                        :disabled="readOnly"
                                        @change="selectCustomer"
                                /></FormField>
                                <div class="grid grid-cols-2 gap-4">
                                    <label class="col-span-2 block">
                                        <span
                                            class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                            class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                            class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                <div class="grid grid-cols-2 gap-4">
                                    <label class="col-span-2 block">
                                        <span
                                            class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                            class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                            class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                            >Província</span
                                        >
                                        <input
                                            v-model="form.recipient.province"
                                            type="text"
                                            class="form-input"
                                        />
                                    </label>
                                </div>
                            </div>
                        </section>

                        <section
                            class="grid gap-x-10 gap-y-5 p-5 sm:p-7 xl:grid-cols-[13rem_minmax(0,1fr)]"
                        >
                            <SectionHeading class="items-start! self-start">
                                Percurso
                                <template #description>
                                    De onde sai a mercadoria e onde é entregue.
                                </template></SectionHeading
                            >
                            <div
                                class="relative grid gap-x-8 gap-y-7 lg:grid-cols-2"
                            >
                                <div class="relative">
                                    <!-- The road: an open ring where the goods
                                         are loaded, the gold dot where they arrive. -->
                                    <span
                                        class="absolute start-5 -end-8 top-2.5 h-px bg-[var(--ui-line-strong)] max-lg:hidden"
                                        aria-hidden="true"
                                    />
                                    <p
                                        class="relative flex items-center gap-2.5 text-[0.8125rem]/5 font-semibold text-[var(--ui-ink)]"
                                    >
                                        <span
                                            class="size-3 rounded-full bg-[var(--surface-raised)] shadow-[inset_0_0_0_2px_var(--ui-ink)]"
                                            aria-hidden="true"
                                        />
                                        <span
                                            class="bg-[var(--surface-raised)] pe-3"
                                            >Local de carga</span
                                        >
                                    </p>
                                    <div class="mt-4 grid grid-cols-2 gap-4">
                                        <label class="col-span-2 block"
                                            ><span
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                                >Província</span
                                            ><input
                                                v-model="form.origin.province"
                                                type="text"
                                                class="form-input"
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                <div class="relative">
                                    <p
                                        class="relative flex items-center gap-2.5 text-[0.8125rem]/5 font-semibold text-[var(--ui-ink)]"
                                    >
                                        <span
                                            class="size-3 rounded-full bg-accent-400"
                                            aria-hidden="true"
                                        />
                                        Local de descarga
                                    </p>
                                    <div class="mt-4 grid grid-cols-2 gap-4">
                                        <label class="col-span-2 block"
                                            ><span
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                                class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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

                        <section class="p-5 sm:p-7">
                            <div
                                class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
                            >
                                <SectionHeading class="items-start! self-start">
                                    Mercadorias
                                    <template #description>
                                        Indique a quantidade e a unidade de cada
                                        artigo. O preço vai para o SAF-T.
                                    </template></SectionHeading
                                >
                                <AppButton variant="outline" @click="addLine">
                                    <Plus class="size-4" aria-hidden="true" />
                                    Nova linha
                                </AppButton>
                            </div>

                            <div
                                class="mt-4 divide-y divide-[var(--ui-line)] border-t border-[var(--ui-line)]"
                            >
                                <article
                                    v-for="(line, index) in form.lines"
                                    :key="index"
                                    class="py-4"
                                >
                                    <div
                                        class="grid gap-x-3 gap-y-4 max-sm:grid-cols-2 lg:grid-cols-[minmax(0,1.5fr)_7.5rem_minmax(0,1.7fr)_5rem_4rem_8rem_7rem_2.25rem] lg:items-start"
                                    >
                                        <div class="max-sm:col-span-2">
                                            <label
                                                class="mb-1.5 block text-xs font-medium text-[var(--ui-ink-3)]"
                                                >Artigo</label
                                            >
                                            <SelectInput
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
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-xs font-medium text-[var(--ui-ink-3)]"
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
                                        <label class="block max-sm:col-span-2"
                                            ><span
                                                class="mb-1.5 block text-xs font-medium text-[var(--ui-ink-3)]"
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
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-xs font-medium text-[var(--ui-ink-3)]"
                                                >Qtd.</span
                                            ><input
                                                v-model="line.quantity"
                                                inputmode="decimal"
                                                class="form-input text-right numeric" /><FormError
                                                :message="
                                                    fieldError(
                                                        `lines.${index}.quantity`,
                                                    )
                                                "
                                        /></label>
                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-xs font-medium text-[var(--ui-ink-3)]"
                                                >Un.</span
                                            ><input
                                                v-model="line.unit_of_measure"
                                                type="text"
                                                class="form-input text-center uppercase"
                                        /></label>

                                        <label class="block"
                                            ><span
                                                class="mb-1.5 block text-xs font-medium text-[var(--ui-ink-3)]"
                                                >Preço</span
                                            ><input
                                                v-model="line.unit_price"
                                                inputmode="decimal"
                                                class="form-input text-right numeric" /><FormError
                                                :message="
                                                    fieldError(
                                                        `lines.${index}.unit_price`,
                                                    )
                                                "
                                        /></label>
                                        <div class="text-right">
                                            <p
                                                class="mb-1.5 text-xs font-medium text-[var(--ui-ink-3)]"
                                            >
                                                Valor
                                            </p>
                                            <p
                                                class="flex h-9 items-center justify-end numeric text-sm font-semibold text-[var(--ui-ink)]"
                                            >
                                                {{
                                                    money(lineTotalMinor(line))
                                                }}
                                            </p>
                                        </div>
                                        <div
                                            class="flex justify-end max-sm:col-span-2 lg:pt-[1.625rem]"
                                        >
                                            <button
                                                type="button"
                                                class="icon-button text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)] disabled:hidden"
                                                :disabled="
                                                    form.lines.length === 1
                                                "
                                                aria-label="Remover linha"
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
                            <details
                                class="border-t border-[var(--ui-line)] py-3"
                            >
                                <summary
                                    class="w-fit cursor-pointer text-[0.8125rem] font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                                >
                                    Documentos de origem por artigo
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
                                            ><span
                                                class="mb-1.5 block text-xs text-[var(--ui-ink-3)]"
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
                                            ><span
                                                class="mb-1.5 block text-xs text-[var(--ui-ink-3)]"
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
                                class="mt-1 flex justify-end border-t border-[var(--ui-line)] pt-5"
                            >
                                <dl class="w-full max-w-sm">
                                    <div
                                        class="flex items-baseline justify-between gap-4"
                                    >
                                        <dt
                                            class="text-sm font-medium text-[var(--ui-ink-2)]"
                                        >
                                            Valor total da mercadoria
                                        </dt>
                                        <dd
                                            class="numeric text-xl font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{ money(totalMinor) }}
                                        </dd>
                                    </div>
                                    <p
                                        class="mt-1 text-right text-xs text-[var(--ui-ink-3)]"
                                    >
                                        Sem imposto: a guia só acompanha a
                                        mercadoria.
                                    </p>
                                </dl>
                            </div>
                        </section>

                        <section
                            class="grid gap-x-10 gap-y-5 p-5 sm:p-7 xl:grid-cols-[13rem_minmax(0,1fr)]"
                        >
                            <SectionHeading class="items-start! self-start">
                                Transporte e carga
                                <template #description>
                                    Quem leva a mercadoria e em que veículo.
                                </template></SectionHeading
                            >
                            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                                <label class="col-span-2 block"
                                    ><span
                                        class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                        >Transportador</span
                                    ><input
                                        v-model="form.transporter.name"
                                        type="text"
                                        class="form-input"
                                /></label>
                                <label class="block"
                                    ><span
                                        class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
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
                                        class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                        >Matrícula</span
                                    ><input
                                        v-model="
                                            form.transporter
                                                .vehicle_registration
                                        "
                                        type="text"
                                        class="form-input numeric uppercase"
                                /></label>
                                <label class="block"
                                    ><span
                                        class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                        >Peso bruto (kg)</span
                                    ><input
                                        v-model="form.gross_weight_kg"
                                        inputmode="decimal"
                                        class="form-input numeric"
                                /></label>
                                <label class="block"
                                    ><span
                                        class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                        >Volumes</span
                                    ><input
                                        v-model="form.package_count"
                                        type="number"
                                        min="0"
                                        class="form-input numeric"
                                /></label>
                            </div>
                        </section>

                        <section
                            class="grid gap-x-10 gap-y-5 p-5 sm:p-7 xl:grid-cols-[13rem_minmax(0,1fr)]"
                        >
                            <SectionHeading class="items-start! self-start">
                                Observações
                                <template #description
                                    >Aparecem na guia e não mudam depois de
                                    emitir.</template
                                >
                            </SectionHeading>
                            <textarea
                                id="guide-notes"
                                aria-label="Observações"
                                v-model="form.notes"
                                rows="3"
                                class="form-input [--form-resize:vertical] [--form-rows:3]"
                                placeholder="Instruções de entrega, referência interna ou condição da mercadoria."
                            />
                        </section>
                    </fieldset>

                    <section
                        class="sticky bottom-4 z-20 rounded-xl bg-[var(--surface-raised)] px-5 py-3 shadow-[0_0_0_1px_var(--ui-line),0_12px_32px_-12px_rgb(0_0_0/0.22)]"
                    >
                        <div
                            class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div
                                class="text-[0.8125rem]/5 text-[var(--ui-ink-3)] max-sm:hidden"
                            >
                                <template v-if="readOnly"
                                    >Guia emitida. Já não pode ser
                                    alterada.</template
                                >
                                <template
                                    v-else-if="
                                        form.isDirty && transportDocument
                                    "
                                    >Guarde as alterações antes de
                                    emitir.</template
                                >
                                <template v-else
                                    >Confirme o percurso e as quantidades antes
                                    de emitir.</template
                                >
                            </div>
                            <div
                                class="flex flex-wrap items-center gap-2 max-sm:*:flex-1"
                            >
                                <button
                                    v-if="transportDocument?.can_cancel"
                                    type="button"
                                    class="inline-flex h-9 items-center justify-center gap-2 rounded-lg px-3.5 text-[0.8125rem] font-medium text-[var(--ui-critical)] ring-1 ring-[color-mix(in_oklch,var(--ui-critical)_28%,transparent)] focus-ring ring-inset hover:bg-[var(--ui-critical-wash)] pointer-coarse:h-11"
                                    @click="cancelDialogOpen = true"
                                >
                                    <Ban
                                        class="size-4"
                                        aria-hidden="true"
                                    />Anular
                                </button>
                                <AppButton
                                    variant="outline"
                                    v-if="!readOnly"
                                    type="submit"
                                    :disabled="form.processing"
                                >
                                    <LoaderCircle
                                        v-if="form.processing"
                                        class="size-4 animate-spin"
                                        aria-hidden="true"
                                    /><Save
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />{{
                                        transportDocument
                                            ? 'Guardar alterações'
                                            : 'Guardar rascunho'
                                    }}
                                </AppButton>
                                <AppButton
                                    variant="ink"
                                    v-if="transportDocument?.can_issue"
                                    :disabled="form.isDirty"
                                    @click="issueDocument"
                                >
                                    <CircleCheck
                                        class="size-4"
                                        aria-hidden="true"
                                    />Emitir guia
                                </AppButton>
                            </div>
                        </div>
                    </section>
                </form>
            </div>
        </div>

        <RecordDialog
            eyebrow="Guias e transporte"
            :open="cancelDialogOpen"
            title="Anular guia"
            description="A guia continuará no registo e no SAF-T com estado anulado."
            @close="cancelDialogOpen = false"
        >
            <form class="space-y-4" @submit.prevent="submitCancellation">
                <label class="block"
                    ><span
                        class="mb-1.5 block text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                        >Motivo da anulação</span
                    ><textarea
                        v-model="cancelForm.reason"
                        rows="3"
                        maxlength="50"
                        class="form-input"
                        placeholder="Ex.: Transporte cancelado pelo destinatário" /><FormError
                        :message="cancelForm.errors.reason"
                /></label>
                <div class="flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded-lg px-3.5 py-2 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)]"
                        @click="cancelDialogOpen = false"
                    >
                        Manter guia</button
                    ><button
                        type="submit"
                        :disabled="cancelForm.processing"
                        class="inline-flex items-center gap-2 rounded-lg bg-[var(--ui-critical)] px-3.5 py-2 text-[0.8125rem] font-semibold text-[var(--surface-raised)] focus-ring hover:opacity-90 disabled:opacity-60"
                    >
                        <LoaderCircle
                            v-if="cancelForm.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        /><Ban
                            v-else
                            class="size-4"
                            aria-hidden="true"
                        />Confirmar anulação
                    </button>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
