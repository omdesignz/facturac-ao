<script setup lang="ts">
import { Head, router, useForm, InfiniteScroll } from '@inertiajs/vue3';
import {
    BriefcaseBusiness,
    LoaderCircle,
    Package,
    Plus,
    ScanBarcode,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FormField from '@/components/FormField.vue';
import LoadMore from '@/components/LoadMore.vue';
import RecordActions from '@/components/RecordActions.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { focusFirstInvalid } from '@/lib/focus';
import { withRecordInactive } from '@/lib/optimistic';
import { currencyLabel } from '@/lib/pos-ui';
import { useRecordDialog } from '@/lib/use-record-dialog';
import { selectedVat, vatFields, vatForKind } from '@/lib/vat';
import type { VatTreatment } from '@/lib/vat';
import { destroy, index, store, update } from '@/routes/catalogue';
import type { SelectOption } from '@/types/select';

interface CatalogueItem {
    public_id: string;
    code: string;
    barcode: string | null;
    type: string;
    type_label: string;
    name: string;
    description: string | null;
    unit_of_measure: string;
    unit_price_minor: number;
    unit_price: string;
    currency_code: string;
    tax_type: string;
    tax_code: string | null;
    tax_percentage: string;
    tax_exemption_code: string | null;
    is_active: boolean;
    tracks_stock: boolean;
    reorder_level: string;
}

const props = defineProps<{
    taxTreatments: VatTreatment[];
    items: {
        data: CatalogueItem[];
        total: number;
    };
    filters: { search: string; type: string };
    counts: Record<string, number>;
    types: { value: string; label: string }[];
    currencyCode: string;
    canManage: boolean;
}>();

const search = ref(props.filters.search);
const typeFilter = ref(props.filters.type || 'all');
const editing = ref<CatalogueItem | null>(null);

const typeFilterOptions = computed(() => [
    { value: 'all', label: 'Todos', count: props.counts.all },
    ...props.types.map(({ value, label }) => ({
        value,
        label:
            value === 'service'
                ? 'Serviços'
                : value === 'product'
                  ? 'Produtos'
                  : label,
        count: props.counts[value],
    })),
]);

const typeOptions = computed<SelectOption[]>(() =>
    props.types.map((type) => ({ value: type.value, label: type.label })),
);

let searchTimer: ReturnType<typeof setTimeout> | undefined;

function reload(): void {
    clearTimeout(searchTimer);
    router.get(
        index.url(),
        {
            search: search.value || undefined,
            type: typeFilter.value === 'all' ? undefined : typeFilter.value,
        },
        {
            preserveState: true,
            replace: true,
            only: ['items', 'filters', 'counts'],
            reset: ['items'],
        },
    );
}

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(reload, 300);
});

watch(typeFilter, reload);
const stopWatchingVisits = router.on('before', (event) => {
    if (event.detail.visit.url.pathname !== index.url()) {
        clearTimeout(searchTimer);
    }
});
onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    stopWatchingVisits();
});

function applyVat(value: string) {
    const tax = props.taxTreatments.find((option) => option.value === value);

    if (tax) {
        Object.assign(form, vatFields(tax));
    }
}

const freshRecord = () => ({
    code: '',
    barcode: '',
    type: 'service',
    name: '',
    description: '',
    unit_of_measure: 'UN',
    unit_price: '0.00',
    ...vatFields(props.taxTreatments[0]),
    is_active: true,
    tracks_stock: false,
    reorder_level: '',
});
const form = useForm(freshRecord());
const { dialogOpen, confirmation, openRecord, closeDialog, markSave } =
    useRecordDialog(form, freshRecord);

function formatMoney(minor: number): string {
    return new Intl.NumberFormat('pt-AO', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(minor / 100);
}

function openCreate(): void {
    editing.value = null;
    openRecord();
}

function openEdit(item: CatalogueItem): void {
    editing.value = item;
    openRecord({
        code: item.code,
        barcode: item.barcode ?? '',
        type: item.type,
        name: item.name,
        description: item.description ?? '',
        unit_of_measure: item.unit_of_measure,
        unit_price: item.unit_price,
        tax_type: item.tax_type,
        tax_code: item.tax_code ?? '',
        tax_percentage: item.tax_percentage,
        tax_exemption_code: item.tax_exemption_code ?? '',
        is_active: item.is_active,
        tracks_stock: item.tracks_stock,
        reorder_level: item.reorder_level,
    });
}

function submit(): void {
    const options = {
        onBefore: markSave,
        preserveScroll: true,
        onError: () => {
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
async function deactivate(item: CatalogueItem): Promise<void> {
    const confirmed = await confirmAction({
        title: `Desactivar ${item.name}?`,
        message:
            'Deixa de aparecer ao criar facturas. As já emitidas continuam a mostrá-lo.',
        confirmLabel: 'Desactivar artigo',
    });

    if (!confirmed) {
        return;
    }

    router
        .optimistic<{ items: { data: CatalogueItem[] } }>((pageProps) => ({
            items: withRecordInactive(pageProps.items, item.public_id),
        }))
        .delete(destroy.url(item.public_id), {
            preserveScroll: true,
            only: ['flash'],
        });
}
</script>

<template>
    <AppLayout>
        <Head title="Artigos e serviços" />

        <div class="flex min-h-[calc(100dvh-var(--app-bar-height))] flex-col">
            <TitleBar register section="Registos" title="Artigos e serviços">
                <template #actions>
                    <SearchField
                        class="register-search"
                        v-model="search"
                        label="Procurar artigos"
                        placeholder="Nome, código ou descrição"
                    />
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
                        Novo<span class="max-sm:sr-only"> artigo</span>
                    </AppButton>
                </template>
            </TitleBar>

            <div
                class="mx-4 -mt-1 flex min-w-0 items-center gap-4 border-b border-[var(--ui-hairline)] sm:mx-6 lg:mx-8"
            >
                <FilterTabs
                    v-model="typeFilter"
                    class="flex-1"
                    :options="typeFilterOptions"
                    label="Filtrar por tipo"
                />
            </div>

            <EmptyState
                v-if="items.data.length === 0"
                bare
                class="flex-1 justify-center"
                :illustration="
                    filters.search || filters.type ? undefined : 'box'
                "
                :icon="Package"
                :title="
                    filters.search || filters.type
                        ? 'Nenhum artigo corresponde aos filtros'
                        : 'O catálogo está vazio'
                "
                :description="
                    filters.search || filters.type
                        ? 'Tente outro termo ou outro tipo.'
                        : 'Guarde o que vende com o preço e o IVA. Numa factura basta escolher e os valores entram sozinhos.'
                "
            >
                <AppButton
                    v-if="canManage && !filters.search && !filters.type"
                    variant="gold"
                    size="sm"
                    @click="openCreate"
                >
                    <Plus class="size-4" aria-hidden="true" />
                    Novo artigo
                </AppButton>
            </EmptyState>

            <div v-else class="data-table-host overflow-x-auto">
                <InfiniteScroll
                    data="items"
                    items-element="#items-rows"
                    :buffer="400"
                    :manual-after="4"
                >
                    <template #next="scroll"
                        ><LoadMore
                            :shown="items.data.length"
                            :total="items.total"
                            :loading="scroll.loading"
                            :has-more="scroll.hasMore"
                            :manual-mode="scroll.manualMode"
                            :fetch="scroll.fetch"
                    /></template>
                    <DataTable interactive body-id="items-rows" edge
                        ><template #head>
                            <th>Artigo</th>
                            <th class="hidden sm:table-cell">Tipo</th>
                            <th class="text-right">Preço</th>
                            <th class="hidden text-right md:table-cell">IVA</th>
                            <th class="hidden sm:table-cell">Estado</th>
                            <th>
                                <span class="sr-only">Acções</span>
                            </th>
                        </template>
                        <tr
                            v-for="item in items.data"
                            :key="item.public_id"
                            class="hover:bg-[var(--ui-wash)]"
                        >
                            <td>
                                <div class="flex items-center gap-3">
                                    <span
                                        :class="[
                                            'grid size-9 shrink-0 place-items-center rounded-[10px] max-md:hidden',
                                            item.type === 'service'
                                                ? 'bg-[#eeeaff] text-[#6754ae] dark:bg-violet-400/15 dark:text-violet-200'
                                                : 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]',
                                        ]"
                                        aria-hidden="true"
                                    >
                                        <component
                                            :is="
                                                item.type === 'service'
                                                    ? BriefcaseBusiness
                                                    : Package
                                            "
                                            class="size-[1.125rem]"
                                            :stroke-width="1.75"
                                        />
                                    </span>
                                    <div class="min-w-0">
                                        <button
                                            v-if="canManage"
                                            type="button"
                                            data-nav-row
                                            class="rounded text-start text-sm font-semibold wrap-anywhere text-[var(--ui-ink)] focus-ring hover:underline hover:underline-offset-2"
                                            @click="openEdit(item)"
                                        >
                                            {{ item.name }}
                                        </button>
                                        <p
                                            v-else
                                            class="text-sm font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                        >
                                            {{ item.name }}
                                        </p>
                                        <p
                                            class="mt-0.5 numeric text-xs wrap-anywhere text-[var(--ui-ink-3)]"
                                        >
                                            {{ item.code }} ·
                                            {{ item.unit_of_measure }}
                                            <span class="sm:hidden">
                                                ·
                                                {{
                                                    item.is_active
                                                        ? 'Activo'
                                                        : 'Inactivo'
                                                }}</span
                                            >
                                        </p>
                                        <p
                                            v-if="item.barcode"
                                            class="mt-px flex items-center gap-1 numeric text-xs text-[var(--ui-ink-3)]"
                                        >
                                            <ScanBarcode
                                                class="size-3 shrink-0"
                                                aria-hidden="true"
                                            />
                                            {{ item.barcode }}
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td
                                class="hidden text-[0.8125rem] text-[var(--ui-ink-2)] sm:table-cell"
                            >
                                {{ item.type_label }}
                            </td>
                            <td
                                class="text-right numeric text-sm font-semibold whitespace-nowrap text-[var(--ui-ink)] max-sm:text-[0.8125rem]"
                            >
                                {{ formatMoney(item.unit_price_minor) }}
                                <span
                                    class="text-xs font-normal text-[var(--ui-ink-3)]"
                                    >{{
                                        item.currency_code === 'AOA'
                                            ? 'Kz'
                                            : item.currency_code
                                    }}</span
                                >
                            </td>
                            <td
                                class="hidden text-right numeric text-[0.8125rem] text-[var(--ui-ink-2)] md:table-cell"
                            >
                                {{ Number(item.tax_percentage) }}%
                            </td>
                            <td class="hidden sm:table-cell">
                                <StatusBadge
                                    :label="
                                        item.is_active ? 'Activo' : 'Inactivo'
                                    "
                                    :tone="
                                        item.is_active ? 'active' : 'neutral'
                                    "
                                />
                            </td>
                            <td class="w-12 text-right">
                                <RecordActions
                                    v-if="canManage"
                                    :name="item.name"
                                    :active="item.is_active"
                                    @edit="openEdit(item)"
                                    @deactivate="deactivate(item)"
                                />
                            </td>
                        </tr>
                    </DataTable>
                </InfiniteScroll>
            </div>
        </div>

        <RecordDialog
            eyebrow="Artigos e serviços"
            :open="dialogOpen"
            :confirmation="confirmation"
            :title="editing ? 'Editar artigo' : 'Novo artigo'"
            description="Use um código único para encontrar o artigo e importar actualizações."
            @close="closeDialog"
        >
            <form class="space-y-5" @submit.prevent="submit">
                <div class="grid gap-5 sm:grid-cols-6">
                    <FormField
                        class="sm:col-span-2"
                        for="item-code"
                        label="Código"
                        :error="form.errors.code"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="item-code"
                            v-model="form.code"
                            type="text"
                            required
                            class="block form-input font-mono uppercase"
                    /></FormField>

                    <FormField
                        class="sm:col-span-2"
                        for="item-type"
                        label="Tipo"
                        :error="form.errors.type"
                        ><SelectInput
                            id="item-type"
                            :model-value="form.type"
                            @update:model-value="
                                (value) => {
                                    form.type = String(value);
                                    if (
                                        !selectedVat(
                                            vatForKind(
                                                taxTreatments,
                                                form.type,
                                            ),
                                            form,
                                        )
                                    )
                                        applyVat(taxTreatments[0].value);
                                }
                            "
                            :options="typeOptions"
                    /></FormField>

                    <FormField
                        class="sm:col-span-2"
                        for="item-unit"
                        label="Unidade"
                        :error="form.errors.unit_of_measure"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="item-unit"
                            v-model="form.unit_of_measure"
                            type="text"
                            required
                            placeholder="UN"
                            class="block form-input uppercase"
                    /></FormField>

                    <FormField
                        class="sm:col-span-6"
                        for="item-name"
                        label="Designação"
                        :error="form.errors.name"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="item-name"
                            v-model="form.name"
                            type="text"
                            required
                            class="block form-input"
                    /></FormField>

                    <FormField
                        class="sm:col-span-3"
                        for="item-price"
                        :label="
                            'Preço unitário (' +
                            currencyLabel(currencyCode) +
                            ')'
                        "
                        :error="form.errors.unit_price"
                        #default="{ validation }"
                        ><DecimalInput
                            v-bind="validation"
                            :scale="2"
                            fixed
                            id="item-price"
                            v-model="form.unit_price"
                            required
                            class="block text-right"
                        />
                    </FormField>

                    <FormField
                        class="sm:col-span-3"
                        for="item-tax"
                        label="Tratamento de IVA"
                        :error="
                            form.errors.tax_percentage ||
                            form.errors.tax_exemption_code
                        "
                    >
                        <SelectInput
                            id="item-tax"
                            :model-value="
                                selectedVat(
                                    vatForKind(taxTreatments, form.type),
                                    form,
                                )?.value ?? ''
                            "
                            :options="vatForKind(taxTreatments, form.type)"
                            @update:model-value="
                                (value) => applyVat(String(value))
                            "
                        />
                    </FormField>

                    <FormField
                        class="sm:col-span-6"
                        for="item-description"
                        label="Descrição"
                        optional
                        :error="form.errors.description"
                    >
                        <textarea
                            id="item-description"
                            v-model="form.description"
                            rows="2"
                            class="block form-input [--form-rows:2]"
                        />
                    </FormField>

                    <FormField
                        class="sm:col-span-3"
                        for="item-barcode"
                        label="Código de barras"
                        optional
                        :error="form.errors.barcode"
                        error-id="item-barcode-error"
                        ><input
                            id="item-barcode"
                            v-model="form.barcode"
                            type="text"
                            autocapitalize="characters"
                            spellcheck="false"
                            autocomplete="off"
                            maxlength="64"
                            class="block form-input font-mono"
                            :aria-invalid="
                                form.errors.barcode ? 'true' : undefined
                            "
                            :aria-describedby="
                                form.errors.barcode
                                    ? 'item-barcode-hint item-barcode-error'
                                    : 'item-barcode-hint'
                            "
                            @keydown.enter.prevent
                        />
                        <p id="item-barcode-hint" class="field-hint">
                            Leia o código com o leitor ou escreva-o.
                        </p></FormField
                    >
                </div>

                <ToggleSwitch v-model="form.is_active">
                    <template #label>Disponível ao criar facturas</template>
                </ToggleSwitch>

                <!-- A service has no warehouse balance to draw down, so the
                     option only appears for products. -->
                <div
                    v-if="form.type === 'product'"
                    class="rounded-xl bg-zinc-50 p-4 dark:bg-white/5"
                >
                    <ToggleSwitch v-model="form.tracks_stock">
                        <template #label
                            >Controlar o inventário deste artigo</template
                        >
                        <template #description
                            >Emitir uma factura dá baixa; uma nota de crédito
                            devolve.</template
                        >
                    </ToggleSwitch>

                    <FormField
                        v-if="form.tracks_stock"
                        class="mt-4 max-w-xs"
                        for="item-reorder"
                        label="Nível mínimo"
                        optional
                        :error="form.errors.reorder_level"
                        ><DecimalInput
                            :scale="3"
                            id="item-reorder"
                            v-model="form.reorder_level"
                            placeholder="0,000"
                        />
                        <p class="field-hint">
                            Avisamos quando o saldo chegar a este valor.
                        </p></FormField
                    >
                </div>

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
