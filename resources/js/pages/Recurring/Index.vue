<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    CalendarSync,
    LoaderCircle,
    Pause,
    Play,
    Plus,
    Trash2,
    Zap,
} from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { localIsoDate } from '@/lib/dates';
import { focusFirstInvalid } from '@/lib/focus';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { useRecordDialog } from '@/lib/use-record-dialog';
import { selectedVat, vatFields } from '@/lib/vat';
import type { VatTreatment } from '@/lib/vat';
import { index as customersIndex } from '@/routes/customers';
import {
    destroy as destroyProfile,
    run as runProfiles,
    store as storeProfile,
    update as updateProfile,
} from '@/routes/recurring';
import type { SelectOption } from '@/types/select';

interface ProfileLine {
    product_code: string | null;
    product_description: string;
    unit_of_measure: string;
    quantity: string;
    unit_price: string;
    tax_type: string;
    tax_code: string | null;
    tax_percentage: string;
    tax_exemption_code: string | null;
}

interface Profile {
    public_id: string;
    name: string;
    customer_name: string;
    customer_public_id: string;
    establishment_public_id: string;
    document_type: string;
    document_type_label: string;
    frequency: string;
    frequency_label: string;
    is_active: boolean;
    auto_issue: boolean;
    starts_on: string;
    ends_on: string | null;
    next_run_on: string;
    last_run_at: string | null;
    generated_count: number;
    estimated_total_minor: number;
    notes: string | null;
    lines: ProfileLine[];
}

const props = defineProps<{
    taxTreatments: VatTreatment[];
    profiles: Profile[];
    customers: SelectOption[];
    establishments: SelectOption[];
    catalogueItems: {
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
    }[];
    frequencies: SelectOption[];
    documentTypes: SelectOption[];
    currencyCode: string;
}>();

const editing = ref<Profile | null>(null);

function setLineVat(line: ProfileLine, value: string) {
    const tax = props.taxTreatments.find((option) => option.value === value);

    if (tax) {
        Object.assign(line, vatFields(tax));
    }
}

function emptyLine(): ProfileLine {
    return {
        product_code: null,
        product_description: '',
        unit_of_measure: 'UN',
        quantity: '1',
        unit_price: '0.00',
        ...vatFields(props.taxTreatments[0]),
    };
}

const freshRecord = () => ({
    name: '',
    customer_public_id: String(props.customers[0]?.value ?? ''),
    establishment_public_id: String(props.establishments[0]?.value ?? ''),
    document_type: 'FT',
    frequency: 'monthly',
    starts_on: localIsoDate(),
    ends_on: '',
    is_active: true,
    auto_issue: false,
    notes: '',
    lines: [emptyLine()],
});
const form = useForm(freshRecord());
const { dialogOpen, confirmation, openRecord, closeDialog, markSave } =
    useRecordDialog(form, freshRecord);

const catalogueOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Escrever manualmente' },
    ...props.catalogueItems.map((item) => ({
        value: item.public_id,
        label: `${item.code} — ${item.name}`,
    })),
]);

function openCreate(): void {
    editing.value = null;
    openRecord();
}

function openEdit(profile: Profile): void {
    editing.value = profile;
    openRecord({
        name: profile.name,
        customer_public_id: profile.customer_public_id,
        establishment_public_id: profile.establishment_public_id,
        document_type: profile.document_type,
        frequency: profile.frequency,
        starts_on: profile.starts_on.slice(0, 10),
        ends_on: profile.ends_on?.slice(0, 10) ?? '',
        is_active: profile.is_active,
        auto_issue: profile.auto_issue,
        notes: profile.notes ?? '',
        lines: profile.lines.map((line) => ({ ...line })),
    });
}

function applyCatalogueItem(line: ProfileLine, publicId: string): void {
    const item = props.catalogueItems.find(
        (candidate) => candidate.public_id === publicId,
    );

    if (item === undefined) {
        line.product_code = null;

        return;
    }

    line.product_code = item.code;
    line.product_description = item.description ?? item.name;
    line.unit_of_measure = item.unit_of_measure;
    line.unit_price = item.unit_price;
    line.tax_type = item.tax_type;
    line.tax_code = item.tax_code;
    line.tax_percentage = item.tax_percentage;
    line.tax_exemption_code = item.tax_exemption_code;
}

function catalogueItemValue(line: ProfileLine): string {
    return (
        props.catalogueItems.find((item) => item.code === line.product_code)
            ?.public_id ?? ''
    );
}

function addLine(): void {
    if (form.lines.length >= 50) {
        return;
    }

    form.lines.push(emptyLine());
    void nextTick(() =>
        document
            .getElementById('recurring-item-' + (form.lines.length - 1))
            ?.focus(),
    );
}

function removeLine(index: number): void {
    form.lines.splice(index, 1);
    const lineKeys = Object.keys(form.errors).filter((key) =>
        key.startsWith('lines.'),
    ) as (keyof typeof form.errors)[];

    if (lineKeys.length) {
        form.clearErrors(...lineKeys);
    }

    const next = Math.min(index, form.lines.length - 1);
    void nextTick(() =>
        document.getElementById('recurring-item-' + next)?.focus(),
    );
}

function submit(): void {
    const options = {
        onBefore: markSave,
        onError: () => {
            void focusFirstInvalid();
        },
        preserveScroll: true,
        onSuccess: () => {
            dialogOpen.value = false;
        },
    };

    if (editing.value === null) {
        form.post(storeProfile.url(), options);

        return;
    }

    form.put(updateProfile.url(editing.value.public_id), options);
}

async function deactivate(profile: Profile): Promise<void> {
    const confirmed = await confirmAction({
        title: `Desactivar “${profile.name}”?`,
        message:
            'Deixa de gerar documentos. Os já emitidos mantêm-se onde estão.',
        confirmLabel: 'Desactivar avença',
    });

    if (!confirmed) {
        return;
    }

    router.delete(destroyProfile.url(profile.public_id), {
        preserveScroll: true,
    });
}

function runNow(): void {
    router.post(runProfiles.url(), {}, { preserveScroll: true });
}

const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function money(minor: number): string {
    return `${moneyFormatter.format(minor / 100)} ${currencyLabel(props.currencyCode)}`;
}

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { dateStyle: 'medium' });

function formatDate(value: string | null): string {
    return value ? dateFormatter.format(new Date(value)) : '—';
}

const dueCount = computed(
    () =>
        props.profiles.filter(
            (profile) =>
                profile.is_active &&
                new Date(profile.next_run_on) <= new Date(),
        ).length,
);
</script>

<template>
    <AppLayout>
        <Head title="Avenças" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <FlashBanner />

                <PageHeader
                    eyebrow="Vender"
                    title="Avenças"
                    description="Escolha a frequência. Por defeito, cada vencimento cria um rascunho para rever."
                >
                    <template #actions>
                        <div class="flex flex-wrap items-center gap-3">
                            <AppButton
                                variant="outline"
                                v-if="dueCount > 0"
                                @click="runNow"
                            >
                                <Zap class="size-4" aria-hidden="true" />
                                Gerar agora ({{ dueCount }})
                            </AppButton>

                            <AppButton
                                variant="gold"
                                v-if="customers.length > 0"
                                @click="openCreate"
                                class="w-fit"
                            >
                                <Plus class="size-4" aria-hidden="true" />
                                Nova avença
                            </AppButton>
                        </div>
                    </template>
                </PageHeader>

                <EmptyState
                    v-if="profiles.length === 0"
                    illustration="calendar"
                    :icon="CalendarSync"
                    title="Ainda não há avenças"
                    :description="
                        customers.length
                            ? 'Programe a próxima cobrança de um serviço regular e escolha a data de início.'
                            : 'Adicione o primeiro cliente para começar a programar cobranças.'
                    "
                >
                    <AppButton
                        v-if="!customers.length"
                        :href="customersIndex.url()"
                        ><Plus class="size-4" aria-hidden="true" />Ir para
                        clientes</AppButton
                    >
                </EmptyState>

                <ul v-else class="space-y-4">
                    <li
                        v-for="profile in profiles"
                        :key="profile.public_id"
                        class="rounded-xl bg-[var(--surface-raised)] p-5 shadow-[var(--ui-card-shadow)]"
                    >
                        <div class="flex flex-wrap items-start gap-x-4 gap-y-2">
                            <div class="min-w-0 flex-1">
                                <p
                                    class="text-sm font-semibold text-zinc-950 dark:text-white"
                                >
                                    {{ profile.name }}
                                </p>
                                <p
                                    class="text-sm text-zinc-500 dark:text-zinc-400"
                                >
                                    {{ profile.customer_name }} ·
                                    {{ profile.frequency_label }} ·
                                    {{ profile.document_type_label }}
                                </p>
                            </div>

                            <StatusBadge
                                :tone="profile.is_active ? 'neutral' : 'draft'"
                                :label="profile.is_active ? 'Activa' : 'Parada'"
                            />
                            <StatusBadge
                                v-if="profile.auto_issue"
                                tone="warning"
                                label="Automática em teste"
                            />

                            <p
                                class="numeric text-sm font-medium text-zinc-950 dark:text-white"
                            >
                                {{ money(profile.estimated_total_minor) }}
                            </p>
                        </div>

                        <dl
                            class="mt-4 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-4"
                        >
                            <div>
                                <dt
                                    class="text-xs text-zinc-500 dark:text-zinc-400"
                                >
                                    Próxima
                                </dt>
                                <dd
                                    class="text-zinc-950 dark:text-white"
                                    :class="
                                        profile.is_active &&
                                        new Date(profile.next_run_on) <=
                                            new Date()
                                            ? 'font-semibold text-amber-700 dark:text-amber-400'
                                            : ''
                                    "
                                >
                                    {{ formatDate(profile.next_run_on) }}
                                </dd>
                            </div>
                            <div>
                                <dt
                                    class="text-xs text-zinc-500 dark:text-zinc-400"
                                >
                                    Início
                                </dt>
                                <dd class="text-zinc-700 dark:text-zinc-300">
                                    {{ formatDate(profile.starts_on) }}
                                </dd>
                            </div>
                            <div>
                                <dt
                                    class="text-xs text-zinc-500 dark:text-zinc-400"
                                >
                                    Fim
                                </dt>
                                <dd class="text-zinc-700 dark:text-zinc-300">
                                    {{
                                        profile.ends_on
                                            ? formatDate(profile.ends_on)
                                            : 'Sem fim definido'
                                    }}
                                </dd>
                            </div>
                            <div>
                                <dt
                                    class="text-xs text-zinc-500 dark:text-zinc-400"
                                >
                                    Já gerou
                                </dt>
                                <dd
                                    class="numeric text-zinc-700 dark:text-zinc-300"
                                >
                                    {{
                                        plural(
                                            profile.generated_count,
                                            'documento',
                                            'documentos',
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>

                        <div class="mt-4 flex flex-wrap justify-end gap-2">
                            <AppButton
                                variant="outline"
                                @click="openEdit(profile)"
                            >
                                Editar
                            </AppButton>
                            <button
                                v-if="profile.is_active"
                                type="button"
                                class="inline-flex h-10 items-center justify-center gap-2 rounded-full px-[1.125rem] text-sm font-semibold text-rose-700 ring-1 ring-rose-300 focus-ring transition ring-inset hover:bg-rose-50 dark:text-rose-300 dark:ring-rose-400/30 dark:hover:bg-rose-400/10"
                                @click="deactivate(profile)"
                            >
                                <Pause class="size-4" aria-hidden="true" />
                                Parar
                            </button>
                            <span
                                v-else
                                class="inline-flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400"
                            >
                                <Play class="size-3.5" aria-hidden="true" />
                                Reactive em Editar
                            </span>
                        </div>
                    </li>
                </ul>
            </div>
        </div>

        <RecordDialog
            eyebrow="Avenças"
            :open="dialogOpen"
            :confirmation="confirmation"
            :title="editing ? `Editar ${editing.name}` : 'Nova avença'"
            description="Escolha o cliente, a frequência e os artigos a incluir em cada rascunho."
            @close="closeDialog"
        >
            <form class="space-y-5" @submit.prevent="submit">
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        class="sm:col-span-2"
                        for="profile-name"
                        label="Nome da avença"
                        :error="form.errors.name"
                        ><input
                            id="profile-name"
                            :aria-invalid="!!form.errors.name"
                            v-model="form.name"
                            type="text"
                            placeholder="Ex.: manutenção mensal"
                            class="form-input"
                    /></FormField>

                    <FormField
                        for="recurring-customer"
                        label="Cliente"
                        :error="form.errors.customer_public_id"
                        ><div>
                            <SelectInput
                                id="recurring-customer"
                                :invalid="!!form.errors.customer_public_id"
                                v-model="form.customer_public_id"
                                :options="customers"
                            /></div
                    ></FormField>

                    <FormField
                        for="recurring-establishment"
                        label="Estabelecimento"
                        ><div>
                            <SelectInput
                                id="recurring-establishment"
                                v-model="form.establishment_public_id"
                                :options="establishments"
                            /></div
                    ></FormField>

                    <FormField for="recurring-frequency" label="Frequência"
                        ><div>
                            <SelectInput
                                id="recurring-frequency"
                                v-model="form.frequency"
                                :options="frequencies"
                            /></div
                    ></FormField>

                    <FormField for="recurring-type" label="Documento a emitir"
                        ><div>
                            <SelectInput
                                id="recurring-type"
                                v-model="form.document_type"
                                :options="documentTypes"
                            /></div
                    ></FormField>

                    <FormField
                        for="profile-start"
                        label="Começa em"
                        :error="form.errors.starts_on"
                        ><DateInput
                            id="profile-start"
                            :invalid="!!form.errors.starts_on"
                            v-model="form.starts_on"
                            :clearable="false"
                            aria-label="Data em que a avença começa"
                    /></FormField>

                    <FormField
                        for="profile-end"
                        label="Termina em"
                        optional
                        :error="form.errors.ends_on"
                        ><DateInput
                            id="profile-end"
                            :invalid="!!form.errors.ends_on"
                            v-model="form.ends_on"
                            :min-date="form.starts_on"
                            placeholder="Sem fim"
                            aria-label="Data em que a avença termina"
                    /></FormField>
                </div>

                <div
                    class="space-y-4 border-y border-[var(--ui-hairline)] py-5"
                >
                    <fieldset
                        v-for="(line, index) in form.lines"
                        :key="index"
                        class="min-w-0 space-y-3 border-[var(--ui-hairline)] not-first:border-t not-first:pt-4"
                    >
                        <legend class="sr-only">Artigo {{ index + 1 }}</legend>
                        <div class="flex items-center justify-between gap-2">
                            <p
                                class="text-sm font-semibold text-[var(--ui-ink)]"
                            >
                                {{
                                    form.lines.length > 1
                                        ? 'Artigo ' + (index + 1)
                                        : 'Artigos e serviços'
                                }}
                            </p>
                            <AppButton
                                v-if="form.lines.length > 1"
                                size="sm"
                                variant="quiet"
                                class="text-rose-700! dark:text-rose-300!"
                                :aria-label="'Remover linha ' + (index + 1)"
                                @click="removeLine(index)"
                            >
                                <Trash2
                                    class="size-4"
                                    aria-hidden="true"
                                />Remover</AppButton
                            >
                        </div>
                        <div class="grid min-w-0 grid-cols-12 gap-x-3 gap-y-4">
                            <FormField
                                class="col-span-12 min-w-0 sm:col-span-6"
                                :for="'recurring-item-' + index"
                                label="Artigo"
                                :error="
                                    form.errors[`lines.${index}.product_code`]
                                "
                            >
                                <SelectInput
                                    :id="'recurring-item-' + index"
                                    :model-value="catalogueItemValue(line)"
                                    :options="catalogueOptions"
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
                                class="col-span-12 min-w-0 sm:col-span-6"
                                :for="'recurring-vat-' + index"
                                label="Tratamento de IVA"
                                :error="
                                    form.errors[
                                        `lines.${index}.tax_percentage`
                                    ] ||
                                    form.errors[`lines.${index}.tax_type`] ||
                                    form.errors[
                                        `lines.${index}.tax_exemption_code`
                                    ] ||
                                    form.errors[`lines.${index}.tax_code`]
                                "
                            >
                                <SelectInput
                                    :id="'recurring-vat-' + index"
                                    :model-value="
                                        selectedVat(taxTreatments, line)
                                            ?.value ?? ''
                                    "
                                    :options="taxTreatments"
                                    @update:model-value="
                                        (value) =>
                                            setLineVat(line, String(value))
                                    "
                                />
                            </FormField>
                            <FormField
                                class="col-span-12 sm:col-span-6"
                                :for="'recurring-description-' + index"
                                label="Descrição"
                                :error="
                                    form.errors[
                                        `lines.${index}.product_description`
                                    ]
                                "
                            >
                                <input
                                    :id="'recurring-description-' + index"
                                    v-model="line.product_description"
                                    type="text"
                                    maxlength="255"
                                    class="form-input"
                                    placeholder="O que vai facturar?"
                                    :aria-invalid="
                                        !!form.errors[
                                            `lines.${index}.product_description`
                                        ]
                                    "
                                />
                            </FormField>
                            <FormField
                                class="col-span-5 min-w-0 sm:col-span-2"
                                :for="'recurring-quantity-' + index"
                                label="Quantidade"
                                :error="form.errors[`lines.${index}.quantity`]"
                            >
                                <DecimalInput
                                    :id="'recurring-quantity-' + index"
                                    v-model="line.quantity"
                                    :scale="4"
                                    class="text-right"
                                    :aria-invalid="
                                        !!form.errors[`lines.${index}.quantity`]
                                    "
                                />
                            </FormField>
                            <FormField
                                class="col-span-7 min-w-0 sm:col-span-4"
                                :for="'recurring-price-' + index"
                                :label="
                                    'Preço unitário (' +
                                    currencyLabel(currencyCode) +
                                    ')'
                                "
                                :error="
                                    form.errors[`lines.${index}.unit_price`]
                                "
                            >
                                <DecimalInput
                                    :id="'recurring-price-' + index"
                                    v-model="line.unit_price"
                                    :scale="2"
                                    fixed
                                    class="text-right"
                                    :aria-invalid="
                                        !!form.errors[
                                            `lines.${index}.unit_price`
                                        ]
                                    "
                                />
                            </FormField>
                        </div>
                    </fieldset>
                    <FormError :message="form.errors.lines" />
                    <AppButton
                        size="sm"
                        :disabled="form.lines.length >= 50"
                        @click="addLine"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        {{
                            form.lines.length >= 50
                                ? 'Limite de 50 linhas'
                                : 'Adicionar linha'
                        }}</AppButton
                    >
                </div>
                <ToggleSwitch v-model="form.is_active">
                    <template #label>Avença activa</template>
                    <template #description>{{
                        form.is_active
                            ? 'Prepara o documento em cada data agendada.'
                            : 'O calendário fica em pausa até reactivar a avença.'
                    }}</template>
                </ToggleSwitch>
                <label
                    v-if="form.is_active"
                    class="flex cursor-pointer items-start! gap-3 text-sm text-[var(--ui-ink)]"
                >
                    <input
                        v-model="form.auto_issue"
                        type="checkbox"
                        class="form-checkbox mt-0.5"
                    />
                    <span class="font-medium"
                        >Autorizar emissão automática de teste por 30 dias
                        <span
                            class="mt-1 block text-xs/5 font-normal text-[var(--ui-ink-3)]"
                        >
                            A autorização só abrange testes. Os documentos reais
                            continuam a precisar de aprovação no dispositivo.
                        </span></span
                    >
                </label>
                <FormError :message="form.errors.auto_issue" />
                <div class="record-actions">
                    <AppButton
                        variant="outline"
                        @click="closeDialog"
                        :disabled="form.processing"
                    >
                        Cancelar
                    </AppButton>
                    <AppButton
                        variant="ink"
                        type="submit"
                        :disabled="form.processing"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        {{
                            form.auto_issue && form.is_active
                                ? 'Guardar e autorizar'
                                : 'Guardar avença'
                        }}
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
