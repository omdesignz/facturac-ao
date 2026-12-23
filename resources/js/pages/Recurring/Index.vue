<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    CalendarSync,
    LoaderCircle,
    Pause,
    Plus,
    Trash2,
    Zap,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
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
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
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

const dialogOpen = ref(false);
const editing = ref<Profile | null>(null);

const shortMonth = new Intl.DateTimeFormat('pt-AO', {
    month: 'short',
    timeZone: 'UTC',
});

/** Whether an active profile's date has arrived and it waits to be generated. */
function isDue(profile: Profile): boolean {
    return (
        profile.is_active && profile.next_run_on.slice(0, 10) <= localIsoDate()
    );
}

/** The next date as a calendar leaf, and how far off it is in words. */
function nextRun(profile: Profile): {
    day: number;
    month: string;
    distance: string;
} {
    const next = Date.parse(`${profile.next_run_on.slice(0, 10)}T00:00:00Z`);
    const days = Math.round(
        (next - Date.parse(`${localIsoDate()}T00:00:00Z`)) / 86_400_000,
    );

    return {
        day: new Date(next).getUTCDate(),
        month: shortMonth.format(next).replace('.', ''),
        distance: !profile.is_active
            ? 'não vai gerar'
            : days < 0
              ? `há ${plural(-days, 'dia', 'dias')} à espera`
              : days === 0
                ? 'hoje'
                : days === 1
                  ? 'amanhã'
                  : `daqui a ${plural(days, 'dia', 'dias')}`,
    };
}

function emptyLine(): ProfileLine {
    return {
        product_code: null,
        product_description: '',
        unit_of_measure: 'UN',
        quantity: '1',
        unit_price: '0.00',
        tax_type: 'IVA',
        tax_code: 'NOR',
        tax_percentage: '14.00',
        tax_exemption_code: null,
    };
}

const form = useForm({
    name: '',
    customer_public_id: '',
    establishment_public_id: '',
    document_type: 'FT',
    frequency: 'monthly',
    starts_on: localIsoDate(),
    ends_on: '',
    is_active: true,
    auto_issue: false,
    notes: '',
    lines: [emptyLine()],
});

const catalogueOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Escrever manualmente' },
    ...props.catalogueItems.map((item) => ({
        value: item.public_id,
        label: `${item.code} — ${item.name}`,
    })),
]);

function openCreate(): void {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.customer_public_id = String(props.customers[0]?.value ?? '');
    form.establishment_public_id = String(props.establishments[0]?.value ?? '');
    form.lines = [emptyLine()];
    dialogOpen.value = true;
}

function openEdit(profile: Profile): void {
    editing.value = profile;
    form.clearErrors();
    form.name = profile.name;
    form.customer_public_id = profile.customer_public_id;
    form.establishment_public_id = profile.establishment_public_id;
    form.document_type = profile.document_type;
    form.frequency = profile.frequency;
    form.starts_on = profile.starts_on.slice(0, 10);
    form.ends_on = profile.ends_on?.slice(0, 10) ?? '';
    form.is_active = profile.is_active;
    form.auto_issue = profile.auto_issue;
    form.notes = profile.notes ?? '';
    form.lines = profile.lines.map((line) => ({ ...line }));
    dialogOpen.value = true;
}

function applyCatalogueItem(line: ProfileLine, publicId: string): void {
    const item = props.catalogueItems.find(
        (candidate) => candidate.public_id === publicId,
    );

    if (item === undefined) {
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

function submit(): void {
    const options = {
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

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <FlashBanner />

                <PageHeader
                    eyebrow="Vender"
                    title="Avenças"
                    description="Facturação que se repete sozinha, na frequência que escolher. Por omissão deixamos um rascunho para rever. Emitir é irreversível, por isso só acontece se o pedir."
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
                    :icon="CalendarSync"
                    title="Ainda não há avenças"
                    :description="
                        customers.length > 0
                            ? 'Crie uma para facturar um serviço contínuo sem ter de se lembrar todos os meses.'
                            : 'Uma avença factura sempre o mesmo cliente. Guarde primeiro o cliente e depois volte aqui.'
                    "
                    ><AppButton
                        v-if="customers.length > 0"
                        variant="gold"
                        size="sm"
                        @click="openCreate"
                        >Criar a primeira avença</AppButton
                    ><AppButton
                        v-else
                        variant="gold"
                        size="sm"
                        :href="customersIndex.url()"
                        >Guardar um cliente</AppButton
                    ></EmptyState
                >

                <ul
                    v-else
                    class="divide-y divide-[var(--ui-line)] overflow-clip rounded-xl surface bg-[var(--surface-raised)]"
                >
                    <li
                        v-for="profile in profiles"
                        :key="profile.public_id"
                        class="flex flex-wrap items-center gap-x-5 gap-y-3 px-4 py-4 transition-colors hover:bg-[var(--ui-head)] sm:px-5"
                    >
                        <!-- The next date is the question this page answers, so
                             it leads as a leaf from the calendar. -->
                        <div
                            :class="[
                                'grid size-12 shrink-0 content-center justify-items-center rounded-lg leading-none',
                                !profile.is_active
                                    ? 'bg-[var(--ui-well)] text-[var(--ui-ink-3)]'
                                    : isDue(profile)
                                      ? 'bg-accent-400 text-brand-950'
                                      : 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]',
                            ]"
                            aria-hidden="true"
                        >
                            <span
                                class="numeric text-lg leading-none font-[650] tracking-[-0.02em]"
                                >{{ nextRun(profile).day }}</span
                            >
                            <span class="mt-1 text-[0.6875rem] leading-none">{{
                                nextRun(profile).month
                            }}</span>
                        </div>

                        <div class="min-w-0 flex-1 basis-40">
                            <p
                                class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold text-[var(--ui-ink)]"
                            >
                                {{ profile.name }}
                                <StatusBadge
                                    v-if="!profile.is_active"
                                    tone="draft"
                                    label="Parada"
                                />
                                <StatusBadge
                                    v-else-if="profile.auto_issue"
                                    tone="warning"
                                    label="Emite sozinha"
                                />
                            </p>
                            <p
                                class="mt-0.5 truncate text-[0.8125rem] text-[var(--ui-ink-2)]"
                            >
                                {{ profile.customer_name }}
                            </p>
                        </div>

                        <div
                            class="min-w-0 basis-44 text-[0.8125rem] max-lg:hidden"
                        >
                            <p class="text-[var(--ui-ink)]">
                                {{ profile.document_type_label }},
                                {{ profile.frequency_label.toLowerCase() }}
                            </p>
                            <p class="mt-0.5 text-[var(--ui-ink-3)]">
                                {{
                                    profile.ends_on
                                        ? `até ${formatDate(profile.ends_on)}`
                                        : 'sem data de fim'
                                }}
                            </p>
                        </div>

                        <div class="min-w-0 basis-36 text-[0.8125rem]">
                            <p
                                :class="
                                    isDue(profile)
                                        ? 'font-medium text-[var(--ui-gold-ink)]'
                                        : 'text-[var(--ui-ink)]'
                                "
                            >
                                <span class="sr-only"
                                    >Próxima:
                                    {{ formatDate(profile.next_run_on) }},
                                </span>
                                {{ nextRun(profile).distance }}
                            </p>
                            <p class="mt-0.5 numeric text-[var(--ui-ink-3)]">
                                {{
                                    profile.generated_count === 0
                                        ? 'ainda não gerou'
                                        : `gerou ${plural(profile.generated_count, 'documento', 'documentos')}`
                                }}
                            </p>
                        </div>

                        <p
                            class="basis-32 text-end numeric text-sm font-semibold text-[var(--ui-ink)] max-sm:ms-auto max-sm:basis-auto"
                        >
                            {{ money(profile.estimated_total_minor) }}
                        </p>

                        <div
                            class="flex shrink-0 items-center justify-end gap-1 max-sm:w-full"
                        >
                            <AppButton
                                variant="outline"
                                size="sm"
                                @click="openEdit(profile)"
                            >
                                {{ profile.is_active ? 'Editar' : 'Reactivar' }}
                                <span class="sr-only">{{ profile.name }}</span>
                            </AppButton>
                            <button
                                v-if="profile.is_active"
                                type="button"
                                class="icon-button text-[var(--ui-ink-3)] focus-ring transition hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                                title="Parar"
                                @click="deactivate(profile)"
                            >
                                <span class="sr-only"
                                    >Parar {{ profile.name }}</span
                                >
                                <Pause class="size-4" aria-hidden="true" />
                            </button>
                            <span v-else class="size-8" aria-hidden="true" />
                        </div>
                    </li>
                </ul>
            </div>
        </div>

        <RecordDialog
            eyebrow="Avenças"
            :open="dialogOpen"
            :title="editing ? `Editar ${editing.name}` : 'Nova avença'"
            description="Facturação que se repete sozinha na frequência escolhida."
            @close="dialogOpen = false"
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
                            v-model="form.name"
                            type="text"
                            placeholder="Ex.: manutenção mensal"
                            class="form-input"
                    /></FormField>

                    <FormField
                        label="Cliente"
                        :error="form.errors.customer_public_id"
                        ><div>
                            <SelectInput
                                v-model="form.customer_public_id"
                                :options="customers"
                            /></div
                    ></FormField>

                    <FormField label="Estabelecimento"
                        ><div>
                            <SelectInput
                                v-model="form.establishment_public_id"
                                :options="establishments"
                            /></div
                    ></FormField>

                    <FormField label="Frequência"
                        ><div>
                            <SelectInput
                                v-model="form.frequency"
                                :options="frequencies"
                            /></div
                    ></FormField>

                    <FormField label="Documento a emitir"
                        ><div>
                            <SelectInput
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
                            v-model="form.ends_on"
                            :min-date="form.starts_on"
                            placeholder="Sem fim"
                            aria-label="Data em que a avença termina"
                    /></FormField>
                </div>

                <div class="space-y-3 rounded-xl bg-[var(--ui-head)] p-4">
                    <div
                        v-for="(line, index) in form.lines"
                        :key="index"
                        class="grid gap-3 sm:grid-cols-12"
                    >
                        <div class="sm:col-span-6">
                            <SelectInput
                                :model-value="catalogueItemValue(line)"
                                :options="catalogueOptions"
                                @update:model-value="
                                    (value) =>
                                        applyCatalogueItem(line, String(value))
                                "
                            />
                            <input
                                v-model="line.product_description"
                                type="text"
                                placeholder="Descrição"
                                class="mt-2 form-input"
                            />
                            <FormError
                                :message="
                                    form.errors[
                                        `lines.${index}.product_description`
                                    ]
                                "
                            />
                        </div>
                        <div class="sm:col-span-2">
                            <input
                                v-model="line.quantity"
                                type="text"
                                inputmode="decimal"
                                placeholder="Qtd."
                                class="form-input numeric"
                            />
                        </div>
                        <div class="sm:col-span-3">
                            <input
                                v-model="line.unit_price"
                                type="text"
                                inputmode="decimal"
                                placeholder="Preço"
                                class="form-input numeric"
                            />
                        </div>
                        <div class="flex items-start sm:col-span-1">
                            <button
                                v-if="form.lines.length > 1"
                                type="button"
                                class="icon-button text-[var(--ui-ink-3)] focus-ring transition hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                                @click="form.lines.splice(index, 1)"
                            >
                                <span class="sr-only">Remover linha</span>
                                <Trash2 class="size-4" aria-hidden="true" />
                            </button>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm font-medium text-[var(--ui-ink-2)] ring-1 ring-[var(--ui-line-strong)] focus-ring transition hover:bg-white"
                        @click="form.lines.push(emptyLine())"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        Linha
                    </button>
                </div>

                <ToggleSwitch v-model="form.is_active">
                    <template #label>Activa</template>
                </ToggleSwitch>

                <label
                    class="flex w-fit items-start gap-3 text-sm text-[var(--ui-ink-2)]"
                >
                    <input
                        v-model="form.auto_issue"
                        type="checkbox"
                        class="form-checkbox mt-0.5"
                    />
                    <span>
                        Autorizar emissão automática por 30 dias
                        <span class="block text-xs text-[var(--ui-ink-3)]">
                            Sem isto fica um rascunho para rever. Com isto o
                            documento é comunicado à AGT sem ninguém confirmar.
                        </span>
                    </span>
                </label>

                <div
                    class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end"
                >
                    <AppButton variant="outline" @click="dialogOpen = false">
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
                        Guardar
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
