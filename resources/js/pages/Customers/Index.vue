<script setup lang="ts">
import { Head, Link, router, useForm, InfiniteScroll } from '@inertiajs/vue3';
import {
    LoaderCircle,
    Mail,
    Phone,
    Plus,
    ChevronDown,
    FileUp,
    Users,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CountInput from '@/components/CountInput.vue';
import DataTable from '@/components/DataTable.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import LoadMore from '@/components/LoadMore.vue';
import RecordActions from '@/components/RecordActions.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TaxpayerLookup from '@/components/TaxpayerLookup.vue';
import TitleBar from '@/components/TitleBar.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { focusFirstInvalid } from '@/lib/focus';
import { withRecordInactive } from '@/lib/optimistic';
import { useRecordDialog } from '@/lib/use-record-dialog';
import { destroy, index, show, store, update } from '@/routes/customers';
import { index as importsIndex } from '@/routes/imports';
import { index as portalIndex } from '@/routes/portal-management';
import { index as priceListsIndex } from '@/routes/price-lists';
import type { SelectOption } from '@/types/select';

interface Customer {
    public_id: string;
    name: string;
    tax_identification_number: string;
    country_code: string;
    address_line: string | null;
    email: string | null;
    phone: string | null;
    is_active: boolean;
    payment_terms_days: number;
    credit_limit: string;
    price_list: string;
    auto_send_documents: boolean;
    withholding_type: string;
    withholding_rate: string;
}

const props = defineProps<{
    canViewPortal?: boolean;
    customers: {
        data: Customer[];
        total: number;
    };
    filters: { search: string; status: string };
    counts: { all: number; active: number; inactive: number };
    priceLists: { value: string; label: string }[];
    withholdingTypes: {
        value: string;
        label: string;
        suggested_rate: string;
    }[];
    canManage: boolean;
}>();

/** A blank choice is meaningful here: it means the catalogue price. */
const priceListOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Preço do catálogo' },
    ...props.priceLists,
]);

/** Likewise: blank means this buyer pays the whole invoice. */
const withholdingTypeOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Não retém' },
    ...props.withholdingTypes.map((type) => ({
        value: type.value,
        label: type.label,
    })),
]);

const search = ref(props.filters.search);
const status = ref(props.filters.status);
const statusOptions = computed(() => [
    { value: 'all', label: 'Todos', count: props.counts.all },
    { value: 'active', label: 'Activos', count: props.counts.active },
    { value: 'inactive', label: 'Inactivos', count: props.counts.inactive },
]);
const accountOpen = ref(false);
const editing = ref<Customer | null>(null);

const searchInput = ref<InstanceType<typeof SearchField> | null>(null);
const searching = ref(false);

let searchTimer: ReturnType<typeof setTimeout> | undefined;

function applyFilters() {
    clearTimeout(searchTimer);
    router.get(
        index.url(),
        {
            search: search.value || undefined,
            status: status.value === 'all' ? undefined : status.value,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['customers', 'filters', 'counts'],
            reset: ['customers'],
            onStart: () => {
                searching.value = true;
            },
            onFinish: () => {
                searching.value = false;
            },
        },
    );
}
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyFilters, 300);
});
watch(status, applyFilters);

/**
 * A pending search must not fire after the user has gone elsewhere, either
 * because this page is already gone or because a click on another page has
 * started a visit that is still on its way.
 */
const stopWatchingVisits = router.on('before', (event) => {
    if (event.detail.visit.url.pathname !== index.url()) {
        clearTimeout(searchTimer);
    }
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    stopWatchingVisits();
});

function clearSearch(): void {
    search.value = '';
    searchInput.value?.focus();
}

const freshRecord = () => ({
    name: '',
    tax_identification_number: '',
    country_code: 'AO',
    address_line: '',
    email: '',
    phone: '',
    is_active: true,
    payment_terms_days: 0 as number | string | null,
    credit_limit: '',
    price_list: '',
    auto_send_documents: false,
    withholding_type: '',
    withholding_rate: '',
});
const form = useForm(freshRecord());
const { dialogOpen, confirmation, openRecord, closeDialog, markSave } =
    useRecordDialog(form, freshRecord);

/**
 * Fills in the customary rate when a tax is chosen and none is set.
 *
 * Leaves a rate already typed alone — what was agreed with this buyer beats
 * what is usual.
 */
const termsError = computed(() =>
    typeof form.payment_terms_days === 'string'
        ? 'Indique um número inteiro de 0 a 365 dias.'
        : form.errors.payment_terms_days,
);

watch(
    () => form.withholding_type,
    (value) => {
        if (value === '') {
            form.withholding_rate = '';

            return;
        }

        if (form.withholding_rate === '') {
            form.withholding_rate =
                props.withholdingTypes.find((type) => type.value === value)
                    ?.suggested_rate ?? '';
        }
    },
    { flush: 'sync' },
);

const countryOptions = [
    { value: 'AO', label: 'Angola' },
    { value: 'PT', label: 'Portugal' },
    { value: 'BR', label: 'Brasil' },
    { value: 'ZA', label: 'África do Sul' },
    { value: 'CN', label: 'China' },
    { value: 'US', label: 'Estados Unidos' },
];

function openCreate(): void {
    editing.value = null;
    accountOpen.value = false;
    openRecord();
}

function openEdit(customer: Customer): void {
    editing.value = customer;
    accountOpen.value = false;
    openRecord({
        name: customer.name,
        tax_identification_number: customer.tax_identification_number,
        country_code: customer.country_code,
        address_line: customer.address_line ?? '',
        email: customer.email ?? '',
        phone: customer.phone ?? '',
        is_active: customer.is_active,
        payment_terms_days: customer.payment_terms_days,
        credit_limit: customer.credit_limit,
        price_list: customer.price_list,
        auto_send_documents: customer.auto_send_documents,
        withholding_type: customer.withholding_type,
        withholding_rate: customer.withholding_rate,
    });
}

function submit(): void {
    if (typeof form.payment_terms_days !== 'number') {
        form.setError(
            'payment_terms_days',
            'Indique um número inteiro de 0 a 365 dias.',
        );
        accountOpen.value = true;
        void focusFirstInvalid();

        return;
    }

    const options = {
        onBefore: markSave,
        preserveScroll: true,
        onError: () => {
            if (
                Object.keys(form.errors).some((field) =>
                    [
                        'payment_terms_days',
                        'credit_limit',
                        'price_list',
                        'withholding_type',
                        'withholding_rate',
                        'auto_send_documents',
                    ].includes(field),
                )
            ) {
                accountOpen.value = true;
            }

            void focusFirstInvalid();
        },
        onSuccess: () => {
            dialogOpen.value = false;
        },
    };

    if (editing.value === null) {
        form.post(store.url(), options);

        return;
    }

    form.put(update.url(editing.value.public_id), options);
}

/** Laravel's pagination labels arrive as HTML entities (&laquo; Anterior). */
async function deactivate(customer: Customer): Promise<void> {
    const confirmed = await confirmAction({
        title: `Desactivar ${customer.name}?`,
        message:
            'Deixa de aparecer ao criar facturas. As já emitidas continuam a mostrá-lo.',
        confirmLabel: 'Desactivar cliente',
    });

    if (!confirmed) {
        return;
    }

    router
        .optimistic<{ customers: { data: Customer[] } }>((pageProps) => ({
            customers: withRecordInactive(
                pageProps.customers,
                customer.public_id,
            ),
        }))
        .delete(destroy.url(customer.public_id), {
            preserveScroll: true,
            only: ['flash'],
        });
}
</script>

<template>
    <AppLayout>
        <Head title="Clientes" />

        <div class="flex min-h-[calc(100dvh-var(--app-bar-height))] flex-col">
            <TitleBar register section="Cobrar" title="Clientes">
                <template #actions>
                    <SearchField
                        class="register-search"
                        ref="searchInput"
                        v-model="search"
                        label="Procurar clientes"
                        placeholder="Nome, NIF ou email"
                    />
                    <AppButton v-if="canViewPortal" :href="portalIndex.url()"
                        >Portal do Cliente</AppButton
                    >
                    <AppButton
                        v-if="canManage"
                        variant="ink"
                        @click="openCreate"
                    >
                        <Plus
                            class="size-4"
                            :stroke-width="2.2"
                            aria-hidden="true"
                        />
                        Novo cliente
                    </AppButton>
                </template>
            </TitleBar>
            <div
                class="mx-4 -mt-1 flex min-w-0 items-center gap-4 border-b border-[var(--ui-hairline)] sm:mx-6 lg:mx-8"
            >
                <FilterTabs
                    v-model="status"
                    class="flex-1"
                    :options="statusOptions"
                    label="Filtrar clientes por estado"
                />
                <AppButton
                    v-if="canManage"
                    class="max-md:hidden"
                    variant="quiet"
                    size="sm"
                    :href="importsIndex.url()"
                    ><FileUp class="size-4" aria-hidden="true" />Importar
                    clientes</AppButton
                >
            </div>

            <EmptyState
                v-if="customers.data.length === 0"
                bare
                class="flex-1 justify-center"
                :illustration="
                    filters.search || status !== 'all' ? undefined : 'book'
                "
                :icon="Users"
                :role="
                    filters.search || status !== 'all' ? 'status' : undefined
                "
                :title="
                    filters.search
                        ? 'Nenhum cliente corresponde à procura'
                        : status === 'inactive'
                          ? 'Não há clientes inactivos'
                          : status === 'active'
                            ? 'Não há clientes activos'
                            : 'Ainda não guardou nenhum cliente'
                "
                :description="
                    filters.search
                        ? 'Tente outro nome ou NIF.'
                        : status !== 'all'
                          ? 'Seleccione Todos para ver a lista completa.'
                          : 'Guarde um cliente uma vez e escolha-o na factura, sem voltar a escrever o NIF. Também pode importar a sua lista a partir do Excel.'
                "
            >
                <div class="flex flex-wrap items-center justify-center gap-2">
                    <AppButton
                        v-if="filters.search"
                        variant="outline"
                        size="sm"
                        @click="clearSearch"
                    >
                        Limpar procura
                    </AppButton>
                    <AppButton
                        v-else-if="status !== 'all'"
                        @click="status = 'all'"
                        >Ver todos</AppButton
                    >
                    <template v-else>
                        <AppButton
                            v-if="canManage"
                            variant="gold"
                            size="sm"
                            @click="openCreate"
                        >
                            <Plus class="size-4" aria-hidden="true" />
                            Novo cliente
                        </AppButton>
                        <AppButton
                            variant="outline"
                            size="sm"
                            :href="importsIndex.url()"
                        >
                            Importar
                        </AppButton>
                    </template>
                </div>
            </EmptyState>

            <div
                v-else
                class="data-table-host relative overflow-x-auto overscroll-x-contain transition-opacity"
                :aria-busy="searching"
                :class="searching ? 'opacity-60' : ''"
            >
                <InfiniteScroll
                    data="customers"
                    items-element="#customers-rows"
                    :buffer="400"
                    :manual-after="4"
                >
                    <template #next="scroll"
                        ><LoadMore
                            :shown="customers.data.length"
                            :total="customers.total"
                            :loading="scroll.loading"
                            :has-more="scroll.hasMore"
                            :manual-mode="scroll.manualMode"
                            :fetch="scroll.fetch"
                    /></template>
                    <DataTable interactive body-id="customers-rows" edge
                        ><template #head>
                            <th>Cliente</th>
                            <th class="hidden sm:table-cell">NIF</th>
                            <th class="hidden lg:table-cell">Contacto</th>
                            <th class="hidden md:table-cell">Estado</th>
                            <th>
                                <span class="sr-only">Acções</span>
                            </th>
                        </template>
                        <tr
                            v-for="customer in customers.data"
                            :key="customer.public_id"
                            class="group/row hover:bg-[var(--ui-wash)]"
                        >
                            <td>
                                <span class="flex items-center gap-2.5">
                                    <EntityAvatar
                                        :name="customer.name"
                                        class="max-[330px]:hidden"
                                    />
                                    <span class="min-w-0">
                                        <Link
                                            data-nav-row
                                            :href="show.url(customer.public_id)"
                                            class="rounded text-sm font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)] focus-ring hover:underline hover:decoration-[var(--ui-line-strong)] hover:underline-offset-2"
                                        >
                                            {{ customer.name }}
                                        </Link>
                                        <span
                                            class="mt-px block numeric text-xs text-[var(--ui-ink-3)] sm:hidden"
                                        >
                                            {{
                                                customer.tax_identification_number
                                            }}
                                        </span>
                                        <span
                                            v-if="customer.address_line"
                                            class="mt-0.5 block max-w-[min(24vw,22rem)] truncate text-[0.78125rem] text-[var(--ui-ink-3)] max-sm:hidden"
                                        >
                                            {{ customer.address_line }} ·
                                            {{ customer.country_code }}
                                        </span>
                                    </span>
                                </span>
                            </td>
                            <td
                                class="hidden numeric text-[0.8125rem] text-[var(--ui-ink-2)] sm:table-cell"
                            >
                                {{ customer.tax_identification_number }}
                            </td>
                            <td
                                class="hidden text-xs text-[var(--ui-ink-2)] lg:table-cell"
                            >
                                <a
                                    v-if="customer.email"
                                    :href="
                                        'mailto:' +
                                        encodeURIComponent(
                                            customer.email,
                                        ).replace('%40', '@')
                                    "
                                    class="flex w-fit max-w-[min(21vw,21rem)] items-center gap-2 rounded text-[0.8125rem] focus-ring hover:text-[var(--ui-ink)] hover:underline"
                                >
                                    <Mail
                                        class="size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    <span
                                        class="truncate"
                                        :title="customer.email"
                                        >{{ customer.email }}</span
                                    >
                                </a>
                                <a
                                    v-if="customer.phone"
                                    :href="
                                        'tel:' +
                                        customer.phone.replace(/[^+0-9]/g, '')
                                    "
                                    class="mt-1 flex w-fit items-center gap-2 rounded numeric text-[0.8125rem] focus-ring hover:underline"
                                >
                                    <Phone
                                        class="size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    {{ customer.phone }}
                                </a>
                                <span
                                    v-if="!customer.email && !customer.phone"
                                    class="text-[var(--ui-ink-3)]"
                                    >—</span
                                >
                            </td>
                            <td class="hidden md:table-cell">
                                <StatusBadge
                                    :label="
                                        customer.is_active
                                            ? 'Activo'
                                            : 'Inactivo'
                                    "
                                    :tone="
                                        customer.is_active
                                            ? 'active'
                                            : 'neutral'
                                    "
                                />
                            </td>
                            <td class="w-12 text-right">
                                <RecordActions
                                    v-if="canManage"
                                    :name="customer.name"
                                    :active="customer.is_active"
                                    @edit="openEdit(customer)"
                                    @deactivate="deactivate(customer)"
                                />
                            </td>
                        </tr>
                    </DataTable>
                </InfiniteScroll>
            </div>
        </div>

        <RecordDialog
            eyebrow="Clientes"
            :open="dialogOpen"
            :confirmation="confirmation"
            :title="editing ? 'Editar cliente' : 'Novo cliente'"
            description="Cada NIF identifica um único cliente na sua empresa."
            @close="closeDialog"
        >
            <form class="space-y-5" @submit.prevent="submit">
                <div class="grid gap-5 sm:grid-cols-2">
                    <FormField
                        for="customer-nif"
                        label="NIF"
                        :error="form.errors.tax_identification_number"
                        error-id="customer-nif-error"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="customer-nif"
                            v-model="form.tax_identification_number"
                            type="text"
                            required
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck="false"
                            class="block form-input font-mono uppercase"
                    /></FormField>

                    <FormField
                        for="customer-country"
                        label="País"
                        :error="form.errors.country_code"
                        error-id="customer-country-error"
                        ><SelectInput
                            id="customer-country"
                            v-model="form.country_code"
                            :options="countryOptions"
                            :invalid="!!form.errors.country_code"
                            :describedby="
                                form.errors.country_code
                                    ? 'customer-country-error'
                                    : undefined
                            "
                    /></FormField>

                    <TaxpayerLookup
                        v-if="!editing && dialogOpen"
                        class="sm:col-span-2"
                        purpose="customer"
                        :number="form.tax_identification_number"
                        :country="form.country_code"
                        v-model:name="form.name"
                    />
                    <FormField
                        class="sm:col-span-2"
                        for="customer-name"
                        :filled="!!form.name"
                        label="Nome ou denominação"
                        :error="form.errors.name"
                        error-id="customer-name-error"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="customer-name"
                            v-model="form.name"
                            type="text"
                            required
                            autocomplete="off"
                            class="block form-input"
                    /></FormField>

                    <FormField
                        class="sm:col-span-2"
                        for="customer-address"
                        label="Morada"
                        optional
                        :error="form.errors.address_line"
                        error-id="customer-address-error"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="customer-address"
                            v-model="form.address_line"
                            type="text"
                            autocomplete="off"
                            class="block form-input"
                        />
                    </FormField>

                    <FormField
                        for="customer-email"
                        label="Email"
                        optional
                        :error="form.errors.email"
                        error-id="customer-email-error"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="customer-email"
                            v-model="form.email"
                            type="email"
                            autocomplete="off"
                            autocapitalize="none"
                            spellcheck="false"
                            class="block form-input"
                        />
                    </FormField>

                    <FormField
                        for="customer-phone"
                        label="Telefone"
                        optional
                        :error="form.errors.phone"
                        error-id="customer-phone-error"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="customer-phone"
                            v-model="form.phone"
                            type="tel"
                            autocomplete="off"
                            class="block form-input"
                        />
                    </FormField>
                </div>

                <div class="rounded-xl bg-[var(--ui-head)]">
                    <button
                        type="button"
                        class="flex min-h-14 w-full items-center gap-3 rounded-xl p-4 text-start focus-ring transition-colors hover:bg-[var(--ui-wash)]"
                        :aria-expanded="accountOpen"
                        aria-controls="customer-account"
                        @click="accountOpen = !accountOpen"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-semibold"
                                >Condições comerciais</span
                            >
                            <span
                                class="mt-0.5 block text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                {{
                                    typeof form.payment_terms_days !== 'number'
                                        ? 'Rever prazo de pagamento'
                                        : form.payment_terms_days
                                          ? 'Pagamento em ' +
                                            form.payment_terms_days +
                                            ' ' +
                                            (form.payment_terms_days === 1
                                                ? 'dia'
                                                : 'dias')
                                          : 'Pronto pagamento'
                                }}
                                ·
                                {{
                                    form.credit_limit
                                        ? 'Com limite de crédito'
                                        : 'Sem limite de crédito'
                                }}
                                <template v-if="form.withholding_type">
                                    · Com retenção</template
                                >
                                <template v-if="form.auto_send_documents">
                                    · Envio automático</template
                                >
                            </span>
                        </span>
                        <ChevronDown
                            class="size-4 shrink-0 text-[var(--ui-ink-3)] motion-safe:transition-transform"
                            :class="{ 'rotate-180': accountOpen }"
                            aria-hidden="true"
                        />
                    </button>
                    <div
                        v-show="accountOpen"
                        id="customer-account"
                        class="border-t border-[var(--ui-hairline)] px-4 pb-4"
                    >
                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            <FormField
                                for="customer-terms"
                                label="Prazo de pagamento"
                                :error="termsError"
                                error-id="customer-terms-error"
                                ><div class="flex items-center gap-2">
                                    <CountInput
                                        id="customer-terms"
                                        v-model="form.payment_terms_days"
                                        @update:model-value="
                                            form.clearErrors(
                                                'payment_terms_days',
                                            )
                                        "
                                        label="prazo de pagamento"
                                        :max="365"
                                        class="w-14!"
                                        :aria-invalid="
                                            termsError ? 'true' : undefined
                                        "
                                        :aria-describedby="
                                            termsError
                                                ? 'customer-terms-error'
                                                : undefined
                                        "
                                    />
                                    <span
                                        class="text-sm text-zinc-500 dark:text-zinc-400"
                                        >dias</span
                                    >
                                </div>
                                <p class="field-hint">
                                    Zero significa pronto pagamento.
                                </p></FormField
                            >

                            <div>
                                <label for="customer-limit" class="field-label">
                                    Limite de crédito
                                    <span
                                        class="text-zinc-500 dark:text-zinc-400"
                                        >(opcional)</span
                                    >
                                </label>
                                <DecimalInput
                                    :scale="2"
                                    fixed
                                    id="customer-limit"
                                    v-model="form.credit_limit"
                                    placeholder="Sem limite"
                                    class="mt-2 block"
                                    :aria-invalid="
                                        form.errors.credit_limit
                                            ? 'true'
                                            : undefined
                                    "
                                    :aria-describedby="
                                        form.errors.credit_limit
                                            ? 'customer-limit-error'
                                            : undefined
                                    "
                                />
                                <p class="field-hint">
                                    Avisamos quando a dívida se aproximar deste
                                    valor.
                                </p>
                                <FormError
                                    id="customer-limit-error"
                                    :message="form.errors.credit_limit"
                                />
                            </div>

                            <FormField
                                class="sm:col-span-2"
                                for="customer-price-list"
                                label="Tabela de preços"
                                :error="form.errors.price_list"
                                error-id="customer-price-list-error"
                                ><div>
                                    <SelectInput
                                        id="customer-price-list"
                                        v-model="form.price_list"
                                        :options="priceListOptions"
                                        placeholder="Preço do catálogo"
                                        :invalid="!!form.errors.price_list"
                                        :describedby="
                                            form.errors.price_list
                                                ? 'customer-price-list-error'
                                                : undefined
                                        "
                                    />
                                </div>
                                <p class="field-hint">
                                    <template v-if="priceLists.length === 0">
                                        Ainda não há tabelas.
                                        <Link
                                            :href="priceListsIndex.url()"
                                            class="font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300"
                                            >Crie uma</Link
                                        >
                                        para praticar o mesmo preço com um grupo
                                        de clientes.
                                    </template>
                                    <template v-else>
                                        O que combinar só com este cliente vale
                                        sempre mais que a tabela.
                                    </template>
                                </p></FormField
                            >

                            <div class="sm:col-span-2">
                                <label
                                    for="customer-withholding"
                                    class="field-label"
                                >
                                    Retenção habitual
                                </label>
                                <div
                                    class="mt-2 grid gap-3 sm:grid-cols-[minmax(0,1fr)_8rem]"
                                >
                                    <SelectInput
                                        id="customer-withholding"
                                        v-model="form.withholding_type"
                                        :options="withholdingTypeOptions"
                                        placeholder="Não retém"
                                        :invalid="
                                            !!form.errors.withholding_type
                                        "
                                        :describedby="
                                            form.errors.withholding_type
                                                ? 'customer-withholding-error'
                                                : undefined
                                        "
                                    />
                                    <DecimalInput
                                        :scale="2"
                                        v-model="form.withholding_rate"
                                        :disabled="form.withholding_type === ''"
                                        placeholder="%"
                                        aria-label="Taxa de retenção em percentagem"
                                        class="block text-right"
                                        :aria-invalid="
                                            form.errors.withholding_rate
                                                ? 'true'
                                                : undefined
                                        "
                                        :aria-describedby="
                                            form.errors.withholding_rate
                                                ? 'customer-withholding-rate-error'
                                                : undefined
                                        "
                                    />
                                </div>
                                <p class="field-hint">
                                    Para clientes que entregam o imposto
                                    directamente à AGT — o Estado, grandes
                                    contribuintes, bancos. Fica sugerida em cada
                                    documento.
                                </p>
                                <FormError
                                    id="customer-withholding-error"
                                    :message="form.errors.withholding_type"
                                />
                                <FormError
                                    id="customer-withholding-rate-error"
                                    :message="form.errors.withholding_rate"
                                />
                            </div>
                        </div>

                        <ToggleSwitch
                            v-model="form.auto_send_documents"
                            class="mt-4"
                        >
                            <template #label
                                >Enviar os documentos por email assim que forem
                                emitidos</template
                            >
                        </ToggleSwitch>
                    </div>
                </div>

                <ToggleSwitch v-model="form.is_active">
                    <template #label>Disponível ao criar facturas</template>
                </ToggleSwitch>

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
                        Guardar
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
