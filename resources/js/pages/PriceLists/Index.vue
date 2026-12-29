<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    Check,
    ChevronDown,
    Percent,
    Undo2,
    LoaderCircle,
    Plus,
    Star,
    Tags,
    Trash2,
    Users,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { parseScaled } from '@/lib/decimal';
import { focusFirstInvalid } from '@/lib/focus';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { useListPrices } from '@/lib/use-list-prices';
import type { PriceRow } from '@/lib/use-list-prices';
import { useRecordDialog } from '@/lib/use-record-dialog';
import { index as catalogue } from '@/routes/catalogue';
import { show as customerProfile } from '@/routes/customers';
import {
    index as priceListsIndex,
    store as storeList,
} from '@/routes/price-lists';
import {
    update as updateList,
    destroy as destroyList,
} from '@/routes/price-lists';

interface ListRow {
    public_id: string;
    name: string;
    description: string | null;
    is_default: boolean;
    is_active: boolean;
    item_count: number;
    customer_count: number;
}

const props = defineProps<{
    lists: ListRow[];
    selected: {
        public_id: string;
        name: string;
        description: string | null;
        is_default: boolean;
        is_active: boolean;
        rows: PriceRow[];
        customers: { public_id: string; name: string }[];
    } | null;
    currencyCode: string;
    canManage: boolean;
}>();

const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function money(minor: number): string {
    return `${moneyFormatter.format(minor / 100)} ${currencyLabel(props.currencyCode)}`;
}

const freshRecord = () => ({
    name: '',
    description: '',
    is_default: false,
    is_active: true,
});
const listForm = useForm(freshRecord());
const { dialogOpen, confirmation, openRecord, closeDialog, markSave } =
    useRecordDialog(listForm, freshRecord);

function openDialog(): void {
    openRecord();
}

function createList(): void {
    listForm.post(storeList.url(), {
        onBefore: markSave,
        onError: () => void focusFirstInvalid(),
        onSuccess: () => {
            dialogOpen.value = false;
        },
    });
}

function selectList(publicId: string): void {
    if (publicId === props.selected?.public_id || pricesForm.processing) {
        return;
    }

    router.get(
        priceListsIndex.url(),
        { tabela: publicId },
        { preserveScroll: false },
    );
}

const currency = computed(() => currencyLabel(props.currencyCode));
const listOptions = computed(() =>
    props.lists.map((list) => ({
        label: list.name + (list.is_active ? '' : ' · Inactiva'),
        value: list.public_id,
        hint:
            plural(list.customer_count, 'cliente', 'clientes') +
            ' · ' +
            plural(list.item_count, 'preço', 'preços'),
    })),
);
const customersOpen = ref(false);
const {
    pricesForm,
    changed,
    changedIds,
    hasChanges,
    draft,
    editPrice,
    matches,
    pageSize,
    shown,
    pricesTable,
    visible,
    pricedCount,
    query,
    bulkDiscount,
    discountOpen,
    discount,
    canApply,
    bulkCount,
    applyBulkDiscount,
    maximumChanges,
    undo,
    undoDiscount,
    invalidPrice,
    invalidRows,
    showFirstInvalid,
    difference,
    overLimit,
    canSave,
    savePrices,
    confirmReset,
} = useListPrices(props);

async function removeList(): Promise<void> {
    if (props.selected === null) {
        return;
    }

    const confirmed = await confirmAction({
        title: `Remover a tabela “${props.selected.name}”?`,
        message:
            props.selected.customers.length === 1
                ? 'O cliente nela volta ao preço do catálogo.'
                : `Os ${plural(props.selected.customers.length, 'cliente', 'clientes')} nela voltam ao preço do catálogo.`,
        confirmLabel: 'Remover tabela',
    });

    if (!confirmed) {
        return;
    }

    router.delete(destroyList.url({ priceList: props.selected.public_id }));
}

function toggleDefault(): void {
    if (props.selected === null) {
        return;
    }

    router.put(updateList.url({ priceList: props.selected.public_id }), {
        name: props.selected.name,
        description: props.selected.description ?? '',
        is_default: !props.selected.is_default,
        is_active: props.selected.is_active,
    });
}
</script>

<template>
    <AppLayout>
        <Head title="Tabelas de preços" />

        <div class="flex min-h-[calc(100dvh-var(--app-bar-height))] flex-col">
            <TitleBar register section="Registos" title="Tabelas de preços">
                <template #actions>
                    <AppButton
                        variant="ink"
                        v-if="canManage && lists.length"
                        @click="openDialog"
                        :disabled="hasChanges || pricesForm.processing"
                        aria-label="Nova tabela"
                    >
                        <Plus class="size-4" aria-hidden="true" /><span
                            class="max-sm:sr-only"
                            >Nova tabela</span
                        >
                    </AppButton>
                </template>
            </TitleBar>
            <div class="space-y-4 px-4 pb-6 sm:px-6 lg:px-8">
                <FlashBanner />
                <EmptyState
                    v-if="lists.length === 0"
                    :icon="Tags"
                    illustration="book"
                    title="Ainda não há tabelas"
                    description="Defina preços para um grupo de clientes e associe a tabela à ficha de cada um."
                >
                    <AppButton
                        variant="gold"
                        v-if="canManage"
                        @click="openDialog"
                        :disabled="hasChanges || pricesForm.processing"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        Criar a primeira tabela
                    </AppButton>
                </EmptyState>

                <section v-else-if="selected" class="min-w-0 space-y-4">
                    <div
                        v-if="lists.length > 1"
                        class="-mt-2 border-b border-[var(--ui-hairline)]"
                    >
                        <FilterTabs
                            v-if="lists.length <= 6"
                            nav-rows
                            label="Tabelas"
                            :options="listOptions"
                            :model-value="selected.public_id"
                            @update:model-value="selectList"
                        />
                        <SelectInput
                            v-else
                            class="max-w-sm pb-5"
                            data-nav-row
                            aria-label="Tabela de preços"
                            :options="listOptions"
                            :model-value="selected.public_id"
                            @update:model-value="selectList"
                        />
                    </div>
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0 space-y-1.5">
                            <h2
                                :class="
                                    lists.length > 1
                                        ? 'sr-only'
                                        : 'text-lg font-[650] tracking-[-0.02em] text-[var(--ui-ink)]'
                                "
                            >
                                {{ selected.name
                                }}<template v-if="!selected.is_active">
                                    · Inactiva</template
                                >
                            </h2>
                            <p
                                v-if="selected.description"
                                class="text-sm/5 font-medium [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                            >
                                {{ selected.description }}
                            </p>
                            <div
                                class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                <span
                                    class="flex items-center gap-1.5 tabular-nums"
                                    ><Tags
                                        aria-hidden="true"
                                        class="size-4"
                                    />{{ pricedCount }} de
                                    {{ selected.rows.length }}
                                    {{
                                        selected.rows.length === 1
                                            ? 'artigo'
                                            : 'artigos'
                                    }}
                                    com preço</span
                                >
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded-md py-1 focus-ring enabled:hover:text-[var(--ui-ink)]"
                                    :disabled="!selected.customers.length"
                                    :aria-expanded="customersOpen"
                                    @click="customersOpen = !customersOpen"
                                >
                                    <Users
                                        class="size-4"
                                        aria-hidden="true"
                                    />{{
                                        plural(
                                            selected.customers.length,
                                            'cliente',
                                            'clientes',
                                        )
                                    }}<ChevronDown
                                        v-if="selected.customers.length"
                                        class="size-3.5"
                                        :class="{ 'rotate-180': customersOpen }"
                                        aria-hidden="true"
                                    />
                                </button>
                            </div>
                        </div>
                        <div v-if="canManage" class="flex items-center gap-2">
                            <AppButton
                                size="sm"
                                :aria-pressed="selected.is_default"
                                :aria-label="
                                    selected.is_default
                                        ? 'Por omissão'
                                        : 'Tornar por omissão'
                                "
                                :title="
                                    selected.is_default
                                        ? 'Por omissão'
                                        : 'Tornar por omissão'
                                "
                                :disabled="hasChanges || pricesForm.processing"
                                @click="toggleDefault"
                            >
                                <Star
                                    class="size-4"
                                    :class="{
                                        'fill-accent-400 text-[var(--ui-gold-ink)]':
                                            selected.is_default,
                                    }"
                                    aria-hidden="true"
                                />
                                <span class="max-md:sr-only">{{
                                    selected.is_default
                                        ? 'Por omissão'
                                        : 'Tornar por omissão'
                                }}</span>
                            </AppButton>
                            <button
                                type="button"
                                class="icon-button rounded-lg text-[var(--ui-ink-3)] focus-ring enabled:hover:bg-[var(--ui-critical-wash)] enabled:hover:text-[var(--ui-critical)] disabled:opacity-50"
                                aria-label="Remover tabela"
                                title="Remover tabela"
                                :disabled="hasChanges || pricesForm.processing"
                                @click="removeList"
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </button>
                        </div>
                    </div>
                    <ul
                        v-if="customersOpen && selected.customers.length"
                        class="flex flex-wrap gap-2"
                        aria-label="Clientes nesta tabela"
                    >
                        <li
                            v-for="customer in selected.customers"
                            :key="customer.public_id"
                        >
                            <Link
                                :href="customerProfile.url(customer.public_id)"
                                class="inline-flex rounded-lg bg-[var(--ui-wash)] px-3 py-2 text-[0.8125rem] font-medium [overflow-wrap:anywhere] text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                                >{{ customer.name }}</Link
                            >
                        </li>
                    </ul>
                    <EmptyState
                        v-if="!selected.rows.length"
                        :icon="Tags"
                        illustration="book"
                        title="Sem artigos nesta moeda"
                        description="Inclua um artigo activo no catálogo com a moeda desta tabela."
                    >
                        <AppButton :href="catalogue.url()"
                            >Ver catálogo</AppButton
                        >
                    </EmptyState>
                    <div
                        v-else
                        class="@container rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                    >
                        <div class="space-y-3 px-4 py-4 sm:px-5">
                            <div
                                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3"
                            >
                                <div
                                    class="flex items-center gap-2 max-md:w-full"
                                >
                                    <SearchField
                                        v-model="query"
                                        label="Procurar artigo por nome ou código"
                                        placeholder="Procurar artigo ou código"
                                    />
                                    <AppButton
                                        v-if="canManage"
                                        class="shrink-0 md:hidden"
                                        aria-label="Desconto em lote"
                                        aria-controls="bulk-price"
                                        :aria-expanded="discountOpen"
                                        @click="discountOpen = !discountOpen"
                                    >
                                        <Percent
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </AppButton>
                                </div>
                                <div
                                    v-if="canManage"
                                    id="bulk-price"
                                    :class="
                                        discountOpen ? 'flex' : 'hidden md:flex'
                                    "
                                    class="flex-wrap items-center gap-2 max-md:w-full"
                                >
                                    <label
                                        for="discount"
                                        class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)] max-sm:w-full"
                                        >Desconto sobre o catálogo</label
                                    >
                                    <div
                                        class="relative w-[6.25rem] max-sm:grow"
                                    >
                                        <DecimalInput
                                            id="discount"
                                            v-model="bulkDiscount"
                                            :scale="2"
                                            placeholder="0"
                                            class="pe-8 text-end"
                                            :aria-invalid="
                                                bulkDiscount !== '' &&
                                                discount === null
                                            "
                                            :disabled="pricesForm.processing"
                                            @keydown.enter.prevent="
                                                applyBulkDiscount
                                            "
                                        />
                                        <Percent
                                            class="pointer-events-none absolute end-3 top-1/2 size-3.5 -translate-y-1/2 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                    </div>
                                    <AppButton
                                        :disabled="!canApply"
                                        @click="applyBulkDiscount"
                                        >Aplicar a
                                        {{
                                            plural(
                                                visible.length,
                                                'artigo',
                                                'artigos',
                                            )
                                        }}</AppButton
                                    >
                                </div>
                            </div>
                            <div
                                v-if="canManage"
                                class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                            >
                                <p
                                    v-if="
                                        bulkDiscount !== '' && discount === null
                                    "
                                    class="text-[var(--ui-critical)]"
                                    role="alert"
                                >
                                    Use um desconto entre 0,01% e 99,99%.
                                </p>
                                <p
                                    v-else-if="
                                        bulkDiscount &&
                                        bulkCount > maximumChanges
                                    "
                                    role="status"
                                >
                                    Filtre os artigos para editar até
                                    {{ maximumChanges }} preços de cada vez.
                                </p>
                                <p v-else-if="bulkDiscount && canApply">
                                    O desconto substitui os preços dos artigos
                                    visíveis. Reveja antes de guardar.
                                </p>
                                <p v-else-if="undo" role="status">
                                    Desconto aplicado.
                                </p>
                                <p v-else>
                                    Deixe o campo vazio para usar o preço do
                                    catálogo. Zero significa gratuito.
                                </p>
                                <button
                                    type="button"
                                    v-if="undo"
                                    class="inline-flex items-center gap-1.5 rounded-md py-1 font-semibold text-[var(--ui-ink)] focus-ring hover:underline"
                                    :disabled="pricesForm.processing"
                                    @click="undoDiscount"
                                >
                                    <Undo2
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Desfazer desconto
                                </button>
                            </div>
                        </div>
                        <p
                            v-if="!visible.length"
                            class="border-t border-[var(--ui-hairline)] px-4 py-12 text-center text-sm text-[var(--ui-ink-3)]"
                            role="status"
                        >
                            Nenhum artigo encontrado. Procure por outro nome ou
                            código.
                        </p>
                        <table
                            ref="pricesTable"
                            v-else
                            class="w-full table-fixed text-[0.84375rem]"
                        >
                            <caption class="sr-only">
                                Preços de
                                {{
                                    selected.name
                                }}
                                em
                                {{
                                    currency
                                }}
                            </caption>
                            <thead
                                class="border-y border-[var(--ui-hairline)] bg-[var(--ui-wash)] text-end text-[0.75rem] font-medium text-[var(--ui-ink-3)]"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="py-3 ps-4 pe-2 text-start font-medium sm:ps-5"
                                    >
                                        Artigo
                                    </th>
                                    <th
                                        scope="col"
                                        class="hidden w-[22%] px-3 text-end font-medium @2xl:table-cell"
                                    >
                                        Catálogo
                                    </th>
                                    <th
                                        scope="col"
                                        class="w-[46%] ps-1 pe-4 text-end font-medium sm:pe-5 @2xl:w-[28%]"
                                    >
                                        Nesta tabela ({{ currency }})
                                    </th>
                                    <th
                                        scope="col"
                                        class="hidden w-[17%] pe-5 text-end font-medium @2xl:table-cell"
                                    >
                                        Diferença
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[var(--ui-hairline)]">
                                <tr
                                    v-for="row in visible"
                                    :key="row.catalogue_item"
                                    class="focus-within:bg-[var(--ui-wash)]"
                                    :class="{
                                        'shadow-[inset_3px_0_var(--color-accent-400)]':
                                            changedIds.has(row.catalogue_item),
                                    }"
                                >
                                    <th
                                        scope="row"
                                        class="py-3 ps-4 pe-2 text-start align-middle text-[var(--ui-ink)] sm:ps-5"
                                    >
                                        <div
                                            class="font-[550] [overflow-wrap:anywhere]"
                                        >
                                            {{ row.name }}
                                        </div>
                                        <div
                                            class="mt-1 text-xs font-normal [overflow-wrap:anywhere] text-[var(--ui-ink-3)]"
                                        >
                                            {{ row.code }} ·
                                            {{ row.unit_of_measure }}
                                        </div>
                                        <div
                                            class="mt-1 text-xs font-normal text-[var(--ui-ink-3)] tabular-nums @2xl:hidden"
                                        >
                                            {{ money(row.list_price_minor) }}
                                        </div>
                                    </th>
                                    <td
                                        class="hidden px-3 py-3 text-end text-[var(--ui-ink-3)] tabular-nums @2xl:table-cell"
                                    >
                                        {{ money(row.list_price_minor) }}
                                    </td>
                                    <td
                                        class="py-2 ps-1 pe-4 text-end align-middle sm:pe-5"
                                    >
                                        <div
                                            v-if="canManage"
                                            class="ms-auto max-w-48"
                                        >
                                            <DecimalInput
                                                :model-value="
                                                    draft[row.catalogue_item]
                                                "
                                                @update:model-value="
                                                    editPrice(
                                                        row.catalogue_item,
                                                        $event,
                                                    )
                                                "
                                                :scale="2"
                                                fixed
                                                :disabled="
                                                    pricesForm.processing
                                                "
                                                :aria-label="
                                                    'Preço de ' +
                                                    row.name +
                                                    ' nesta tabela'
                                                "
                                                :aria-invalid="
                                                    invalidPrice(row)
                                                "
                                                :aria-describedby="
                                                    invalidPrice(row)
                                                        ? 'invalid-' +
                                                          row.catalogue_item
                                                        : undefined
                                                "
                                                placeholder="—"
                                                class="scroll-mb-48 form-input-sm text-end text-sm"
                                            />
                                            <p
                                                v-if="invalidPrice(row)"
                                                :id="
                                                    'invalid-' +
                                                    row.catalogue_item
                                                "
                                                class="mt-1 text-xs text-[var(--ui-critical)]"
                                            >
                                                Use até duas casas decimais
                                                entre 0 e 1 000 000 000.
                                            </p>
                                        </div>
                                        <span
                                            v-else
                                            class="font-medium text-[var(--ui-ink)] tabular-nums"
                                            >{{
                                                row.unit_price
                                                    ? money(
                                                          Number(
                                                              parseScaled(
                                                                  row.unit_price,
                                                                  2,
                                                              ),
                                                          ),
                                                      )
                                                    : '—'
                                            }}</span
                                        >
                                        <span
                                            class="mt-1 block text-xs text-[var(--ui-ink-3)] tabular-nums @2xl:hidden"
                                            >{{ difference(row) }}</span
                                        >
                                    </td>
                                    <td
                                        class="hidden pe-5 text-end text-[0.8125rem] font-medium tabular-nums @2xl:table-cell"
                                        :class="
                                            difference(row).startsWith('−')
                                                ? 'text-emerald-700 dark:text-emerald-400'
                                                : difference(row).startsWith(
                                                        '+',
                                                    )
                                                  ? 'text-[var(--ui-gold-ink)]'
                                                  : 'text-[var(--ui-ink-3)]'
                                        "
                                    >
                                        {{ difference(row) || '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <div
                            v-if="visible.length < matches.length"
                            class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ui-hairline)] px-4 py-3 text-[0.8125rem] text-[var(--ui-ink-3)] sm:px-5"
                        >
                            <span role="status"
                                >{{ visible.length }} de
                                {{ matches.length }} artigos</span
                            >
                            <AppButton size="sm" @click="shown += pageSize"
                                >Mostrar mais
                                {{
                                    Math.min(
                                        pageSize,
                                        matches.length - visible.length,
                                    )
                                }}
                                <ChevronDown class="size-4" aria-hidden="true"
                            /></AppButton>
                        </div>
                        <footer
                            v-if="canManage"
                            class="bottom-[calc(4rem+env(safe-area-inset-bottom))] z-10 rounded-b-2xl border-t border-[var(--ui-hairline)] bg-[var(--surface-raised)] px-4 py-3 sm:px-5 lg:bottom-0"
                            :class="{ sticky: hasChanges }"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <div
                                    aria-live="polite"
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    <button
                                        v-if="invalidRows.length"
                                        type="button"
                                        class="rounded-md font-medium text-[var(--ui-critical)] underline underline-offset-4 focus-ring"
                                        @click="showFirstInvalid"
                                    >
                                        Corrigir
                                        {{
                                            plural(
                                                invalidRows.length,
                                                'preço',
                                                'preços',
                                            )
                                        }}
                                    </button>
                                    <p
                                        v-else-if="overLimit"
                                        class="text-[var(--ui-critical)]"
                                    >
                                        Guarde até
                                        {{ maximumChanges }} alterações de cada
                                        vez.
                                    </p>
                                    <p v-else>
                                        {{
                                            hasChanges
                                                ? plural(
                                                      changed.length,
                                                      'alteração por guardar',
                                                      'alterações por guardar',
                                                  )
                                                : 'Sem alterações por guardar'
                                        }}
                                    </p>
                                </div>
                                <div
                                    class="ms-auto flex flex-wrap items-center justify-end gap-2"
                                >
                                    <AppButton
                                        v-if="hasChanges"
                                        variant="quiet"
                                        :disabled="pricesForm.processing"
                                        @click="confirmReset"
                                        >Repor</AppButton
                                    >
                                    <AppButton
                                        variant="ink"
                                        :disabled="!canSave"
                                        @click="savePrices"
                                    >
                                        <LoaderCircle
                                            v-if="pricesForm.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        /><Check
                                            v-else
                                            class="size-4"
                                            aria-hidden="true"
                                        />Guardar preços
                                    </AppButton>
                                </div>
                            </div>
                            <FormError
                                :message="Object.values(pricesForm.errors)[0]"
                            />
                        </footer>
                    </div>
                    <p
                        v-if="selected.rows.length"
                        class="px-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        O preço acordado com o cliente tem prioridade sobre a
                        tabela e o catálogo.
                    </p>
                </section>
            </div>
        </div>
        <RecordDialog
            eyebrow="Tabelas de preços"
            :open="dialogOpen"
            :confirmation="confirmation"
            title="Nova tabela de preços"
            description="Escolha um nome que identifique o grupo de clientes ou o contrato."
            @close="closeDialog"
        >
            <form class="space-y-5" @submit.prevent="createList">
                <FormField
                    for="price-list-name"
                    label="Nome"
                    :error="listForm.errors.name"
                    #default="{ validation }"
                    ><input
                        v-bind="validation"
                        id="price-list-name"
                        v-model="listForm.name"
                        type="text"
                        required
                        placeholder="Revenda"
                        class="form-input"
                /></FormField>

                <FormField
                    for="price-list-description"
                    label="Descrição"
                    optional
                    :error="listForm.errors.description"
                    ><input
                        id="price-list-description"
                        v-model="listForm.description"
                        type="text"
                        placeholder="Quem compra em quantidade"
                        class="form-input"
                /></FormField>

                <ToggleSwitch v-model="listForm.is_default">
                    <template #label
                        >Usar esta tabela nos clientes novos</template
                    >
                </ToggleSwitch>

                <div class="flex justify-end gap-3 pt-2">
                    <AppButton
                        variant="outline"
                        @click="closeDialog"
                        :disabled="listForm.processing"
                    >
                        Cancelar
                    </AppButton>
                    <AppButton
                        variant="ink"
                        type="submit"
                        :disabled="listForm.processing"
                    >
                        <LoaderCircle
                            v-if="listForm.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        Criar tabela
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
