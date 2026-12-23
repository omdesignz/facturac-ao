<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Printer, SlidersHorizontal, Truck } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import DateInput from '@/components/DateInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { currencyLabel } from '@/lib/pos-ui';
import {
    create as createTransportDocument,
    edit as editTransportDocument,
    index as transportDocumentsIndex,
    print as printTransportDocument,
} from '@/routes/transport-documents';
import type { SelectOption } from '@/types/select';

interface TransportDocumentRow {
    public_id: string;
    document_no: string | null;
    document_type: string;
    document_type_label: string;
    status: 'draft' | 'issued' | 'cancelled';
    status_label: string;
    movement_date: string;
    movement_start_at: string;
    recipient_name: string;
    recipient_tax_identification_number: string;
    destination: string;
    vehicle_registration: string | null;
    establishment: { public_id: string; name: string; code: string };
    gross_total_minor: number;
    currency_code: string;
    can_edit: boolean;
    can_print: boolean;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

const props = defineProps<{
    documents: {
        data: TransportDocumentRow[];
        links: PaginationLink[];
        total: number;
        from: number | null;
        to: number | null;
    };
    summary: {
        total: number;
        draft: number;
        issued: number;
        cancelled: number;
    };
    filters: {
        q: string;
        status: string;
        type: string;
        establishment: string;
        from: string;
        to: string;
    };
    options: {
        types: SelectOption<string>[];
        establishments: SelectOption<string>[];
    };
    permissions: { create: boolean };
}>();

const search = ref(props.filters.q);
const status = ref(props.filters.status);
const type = ref(props.filters.type);
const establishment = ref(props.filters.establishment);
const from = ref<string | null>(props.filters.from || null);
const to = ref<string | null>(props.filters.to || null);

const statusOptions = computed(() => [
    { value: 'all', label: 'Todas', count: props.summary.total },
    { value: 'draft', label: 'Rascunhos', count: props.summary.draft },
    { value: 'issued', label: 'Emitidas', count: props.summary.issued },
    { value: 'cancelled', label: 'Anuladas', count: props.summary.cancelled },
]);
const typeOptions = computed<SelectOption<string>[]>(() => [
    { value: '', label: 'Todos os tipos' },
    ...props.options.types,
]);
const establishmentOptions = computed<SelectOption<string>[]>(() => [
    { value: '', label: 'Todos os estabelecimentos' },
    ...props.options.establishments,
]);
/** The filters behind the button; the search and the state are always in view. */
const activeFilterCount = computed(
    () =>
        [type.value, establishment.value, from.value, to.value].filter(Boolean)
            .length,
);
const showFilters = ref(activeFilterCount.value > 0);

function applyFilters(): void {
    router.get(
        transportDocumentsIndex.url(),
        {
            q: search.value.trim() || undefined,
            status: status.value === 'all' ? undefined : status.value,
            type: type.value || undefined,
            establishment: establishment.value || undefined,
            from: from.value || undefined,
            to: to.value || undefined,
        },
        { preserveState: true, replace: true, preserveScroll: true },
    );
}

let searchTimer: ReturnType<typeof setTimeout> | undefined;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyFilters, 250);
});
watch([status, type, establishment, from, to], applyFilters);
onBeforeUnmount(() => clearTimeout(searchTimer));

function clearFilters(): void {
    type.value = '';
    establishment.value = '';
    from.value = null;
    to.value = null;
}

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { dateStyle: 'medium' });
const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function formatDate(value: string): string {
    return dateFormatter.format(new Date(`${value}T12:00:00`));
}

function money(document: TransportDocumentRow): string {
    return `${moneyFormatter.format(document.gross_total_minor / 100)} ${currencyLabel(document.currency_code)}`;
}

function decodeEntities(label: string): string {
    return label
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&nbsp;/g, ' ')
        .trim();
}

const statusTone: Record<string, 'success' | 'draft' | 'neutral' | 'danger'> = {
    draft: 'draft',
    issued: 'success',
    cancelled: 'danger',
};
</script>

<template>
    <AppLayout>
        <Head title="Guias e transporte" />

        <div class="flex min-h-[calc(100dvh-4rem)] flex-col">
            <div class="px-4 empty:hidden sm:px-6"><FlashBanner /></div>

            <TitleBar section="Vender" title="Guias e transporte">
                <template #actions>
                    <SearchField
                        v-if="summary.total > 0"
                        v-model="search"
                        label="Procurar guias"
                        placeholder="Número, cliente ou matrícula"
                    />
                    <AppButton
                        v-if="permissions.create"
                        variant="gold"
                        size="sm"
                        class="h-[1.875rem] ps-2.5"
                        :href="createTransportDocument.url()"
                    >
                        <Plus
                            class="size-3.5"
                            :stroke-width="2.2"
                            aria-hidden="true"
                        />
                        Nova guia
                    </AppButton>
                </template>
            </TitleBar>

            <div
                v-if="summary.total > 0"
                class="flex min-h-11 items-center gap-2 border-b border-[var(--ui-line)] px-4 py-1.5 sm:px-6"
            >
                <div
                    class="flex min-w-0 flex-1 [scrollbar-width:none] items-center gap-0.5 overflow-x-auto"
                    role="group"
                    aria-label="Filtrar por estado"
                >
                    <button
                        v-for="option in statusOptions"
                        :key="option.value"
                        type="button"
                        :aria-pressed="status === option.value"
                        class="inline-flex h-[1.625rem] shrink-0 items-center gap-1.5 rounded-md px-2 text-[0.78125rem] focus-ring transition-colors pointer-coarse:h-9"
                        :class="
                            status === option.value
                                ? 'bg-[var(--ui-well)] font-semibold text-[var(--ui-ink)]'
                                : 'font-medium text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]'
                        "
                        @click="status = option.value"
                    >
                        {{ option.label }}
                        <span
                            v-if="option.count > 0"
                            class="numeric font-normal text-[var(--ui-ink-3)]"
                            >{{ option.count }}</span
                        >
                    </button>
                </div>
                <button
                    type="button"
                    :aria-expanded="showFilters"
                    aria-controls="guide-filters"
                    class="inline-flex h-[1.625rem] shrink-0 items-center gap-1.5 rounded-md px-2 text-[0.78125rem] font-medium text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] pointer-coarse:h-9"
                    @click="showFilters = !showFilters"
                >
                    <SlidersHorizontal class="size-3.5" aria-hidden="true" />
                    <span class="max-sm:sr-only">Filtros</span>
                    <span
                        v-if="activeFilterCount > 0"
                        class="grid h-4 min-w-4 place-items-center rounded-full bg-[var(--color-accent-400)] px-1 numeric text-[0.6875rem] font-semibold text-[#171717]"
                        >{{ activeFilterCount }}</span
                    >
                </button>
            </div>

            <section
                v-if="summary.total > 0 && showFilters"
                id="guide-filters"
                class="grid grid-cols-2 gap-2 px-4 pt-3 sm:px-6 lg:flex lg:items-center"
                aria-label="Filtros"
            >
                <SelectInput
                    v-model="type"
                    :options="typeOptions"
                    aria-label="Tipo de guia"
                    class="max-lg:col-span-2 lg:w-52"
                />
                <SelectInput
                    v-if="options.establishments.length > 1"
                    v-model="establishment"
                    :options="establishmentOptions"
                    aria-label="Estabelecimento"
                    class="max-lg:col-span-2 lg:w-60"
                />
                <DateInput
                    v-model="from"
                    placeholder="Desde"
                    aria-label="Data inicial"
                    class="lg:w-40"
                />
                <DateInput
                    v-model="to"
                    placeholder="Até"
                    aria-label="Data final"
                    class="lg:w-40"
                />
                <AppButton
                    v-if="activeFilterCount > 0"
                    variant="quiet"
                    size="sm"
                    class="justify-self-start"
                    @click="clearFilters"
                >
                    Limpar filtros
                </AppButton>
            </section>

            <EmptyState
                v-if="documents.data.length === 0"
                bare
                class="flex-1 justify-center"
                :icon="Truck"
                :title="
                    summary.total === 0
                        ? 'Ainda não há guias'
                        : 'Nenhuma guia neste filtro'
                "
                :description="
                    summary.total === 0
                        ? 'A primeira guia começa como rascunho e só circula depois de a emitir.'
                        : 'Ajuste os filtros para ver outros movimentos.'
                "
            />

            <section v-else>
                <div class="overflow-x-auto">
                    <DataTable edge
                        ><template #head>
                            <th>Documento</th>
                            <th class="max-md:hidden">Destinatário</th>
                            <th class="max-lg:hidden">Destino</th>
                            <th class="max-md:hidden">Data</th>
                            <th class="max-md:hidden">Estado</th>
                            <th class="text-right">Valor</th>
                            <th class="w-0">
                                <span class="sr-only">Imprimir</span>
                            </th>
                        </template>
                        <tr
                            v-for="document in documents.data"
                            :key="document.public_id"
                            class="hover:bg-[var(--ui-wash)]"
                        >
                            <td>
                                <Link
                                    data-nav-row
                                    :href="
                                        editTransportDocument.url(
                                            document.public_id,
                                        )
                                    "
                                    class="rounded text-[0.8125rem] font-semibold text-[var(--ui-ink)] focus-ring hover:underline hover:decoration-[var(--ui-line-strong)] hover:underline-offset-2"
                                >
                                    {{
                                        document.document_no ??
                                        `Rascunho · ${document.document_type}`
                                    }}
                                </Link>
                                <p class="mt-px text-xs text-[var(--ui-ink-3)]">
                                    {{ document.document_type_label }} ·
                                    {{ document.establishment.code }}
                                </p>
                                <!-- Phone: who receives it, when and its state, under the number. -->
                                <p
                                    class="mt-1 truncate text-xs text-[var(--ui-ink-2)] md:hidden"
                                >
                                    {{ document.recipient_name }}
                                </p>
                                <p
                                    class="mt-1 flex items-center gap-2 text-xs text-[var(--ui-ink-3)] md:hidden"
                                >
                                    <StatusBadge
                                        :label="document.status_label"
                                        :tone="
                                            statusTone[document.status] ??
                                            'neutral'
                                        "
                                        quiet
                                    />
                                    <span class="numeric">{{
                                        formatDate(document.movement_date)
                                    }}</span>
                                </p>
                            </td>
                            <td class="max-md:hidden">
                                <p
                                    class="text-[0.8125rem] font-medium text-[var(--ui-ink)]"
                                >
                                    {{ document.recipient_name }}
                                </p>
                                <p
                                    class="mt-px numeric text-xs text-[var(--ui-ink-3)]"
                                >
                                    NIF
                                    {{
                                        document.recipient_tax_identification_number
                                    }}
                                </p>
                            </td>
                            <td
                                class="text-[0.8125rem] text-[var(--ui-ink-2)] max-lg:hidden"
                            >
                                <p>
                                    {{
                                        document.destination ||
                                        'Destino registado'
                                    }}
                                </p>
                                <p
                                    v-if="document.vehicle_registration"
                                    class="mt-px numeric text-xs text-[var(--ui-ink-3)]"
                                >
                                    Matrícula
                                    {{ document.vehicle_registration }}
                                </p>
                            </td>
                            <td
                                class="numeric text-[0.8125rem] whitespace-nowrap text-[var(--ui-ink-2)] max-md:hidden"
                            >
                                {{ formatDate(document.movement_date) }}
                            </td>
                            <td class="max-md:hidden">
                                <StatusBadge
                                    :label="document.status_label"
                                    :tone="
                                        statusTone[document.status] ?? 'neutral'
                                    "
                                    quiet
                                />
                            </td>
                            <td
                                class="text-right numeric text-[0.8125rem] font-semibold whitespace-nowrap text-[var(--ui-ink)]"
                            >
                                <span
                                    v-if="document.gross_total_minor === 0"
                                    class="font-normal text-[var(--ui-ink-3)]"
                                    >Sem valor</span
                                >
                                <template v-else>{{
                                    money(document)
                                }}</template>
                            </td>
                            <td class="w-0 ps-0 text-right">
                                <a
                                    v-if="document.can_print"
                                    :href="
                                        printTransportDocument.url(
                                            document.public_id,
                                        )
                                    "
                                    class="inline-grid size-7 place-items-center rounded-md text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-well)] hover:text-[var(--ui-ink)] pointer-coarse:size-11"
                                    :title="`Imprimir ${document.document_no}`"
                                >
                                    <Printer
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    <span class="sr-only"
                                        >Imprimir
                                        {{ document.document_no }}</span
                                    >
                                </a>
                            </td>
                        </tr>
                    </DataTable>
                </div>

                <nav
                    v-if="documents.links.length > 3"
                    class="flex flex-wrap gap-1 px-4 py-3 sm:px-6"
                    aria-label="Paginação"
                >
                    <Link
                        v-for="link in documents.links"
                        :key="link.label"
                        :href="link.url ?? '#'"
                        :class="[
                            link.active
                                ? 'bg-[var(--ui-well)] font-semibold text-[var(--ui-ink)]'
                                : 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)]',
                            link.url === null
                                ? 'pointer-events-none opacity-40'
                                : '',
                            'rounded-md px-2.5 py-1 text-[0.78125rem] focus-ring',
                        ]"
                    >
                        <span v-text="decodeEntities(link.label)" />
                    </Link>
                </nav>
            </section>
        </div>
    </AppLayout>
</template>
