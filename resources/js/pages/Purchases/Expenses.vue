<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ArrowDownToLine,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    Inbox,
    ListChecks,
    ReceiptText,
    Search,
    Store,
    X,
} from '@lucide/vue';
import { computed, onMounted, reactive, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import DateInput from '@/components/DateInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import ExpenseBreakdown from '@/components/ExpenseBreakdown.vue';
import FormField from '@/components/FormField.vue';
import PeriodShortcuts from '@/components/PeriodShortcuts.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import SupplierNif from '@/components/SupplierNif.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { createConfirmScope } from '@/lib/confirm';
import { displayDate } from '@/lib/dates';
import {
    categoryColor,
    displayMoney,
    purchaseReference,
} from '@/lib/purchases';
import type {
    Category,
    Expense,
    ExpenseTotal,
    Supplier,
} from '@/lib/purchases';
import { useRegisterSearch } from '@/lib/use-register-search';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { inbox } from '@/routes/agt';
import { index, update } from '@/routes/expenses';
import { show as account, statement } from '@/routes/payables';
import { index as suppliers } from '@/routes/suppliers';
import { items as purchaseItems, index as prices } from '@/routes/supply';
import type { Register } from '@/types/register';

interface Filters {
    search?: string;
    category?: string;
    from?: string | null;
    to?: string | null;
    supplier?: string;
    expense?: string;
    selection?: string[];
    payment?: string;
    due_by?: string;
}

const props = defineProps<{
    expenses: Register<Expense>;
    categories: Category[];
    supplier: Supplier | null;
    filters: Filters;
    totals: ExpenseTotal[];
    canImport: boolean;
    today: string;
}>();
const term = ref(props.filters.search ?? '');
const category = ref(props.filters.category ?? '');
const range = reactive({
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});
const datesOpen = ref(false);
const detailsOpen = ref(false);
const expenseConfirm = createConfirmScope();
const selected = ref<Expense | null>(null);
const form = useForm({ category: 'uncategorised', note: '', revision: 1 });
const options = computed(() => [
    { label: 'Todas as categorias', compactLabel: 'Categorias', value: '' },
    ...props.categories,
]);
const hasFilters = computed(() =>
    Object.entries(props.filters).some(
        ([key, value]) =>
            key !== 'supplier' && key !== 'selection' && Boolean(value),
    ),
);
const showingSubset = computed(
    () => hasFilters.value || !!props.filters.selection,
);
const clearUrl = computed(() =>
    index.url({
        query: {
            supplier: props.supplier?.id,
            selection: props.filters.selection,
        },
    }),
);
const allSuppliersUrl = computed(() =>
    index.url({
        query: { ...props.filters, supplier: undefined, expense: undefined },
    }),
);
const position = computed(() =>
    props.expenses.data.findIndex((entry) => entry.id === selected.value?.id),
);
const hasDates = computed(() => props.filters.from || props.filters.to);
const invalidRange = computed(
    () => !!range.from && !!range.to && range.from > range.to,
);
const categoryName = (value: string) =>
    props.categories.find((item) => item.value === value)?.label ??
    'Por classificar';
const queryInbox = inbox.url({ query: { recebidas: 1 } });
const newQuery = (overrides: Filters = {}) => {
    const params = {
        ...props.filters,
        expense: undefined,
        search: term.value.trim().slice(0, 120),
        category: category.value,
        ...overrides,
    };
    router.get(
        index.url(),
        Object.fromEntries(Object.entries(params).filter(([, v]) => v)),
        { preserveState: true, preserveScroll: true, replace: true },
    );
};
const cancelSearch = useRegisterSearch(term, newQuery);
const changed = computed(
    () =>
        selected.value &&
        (form.category !== selected.value.category ||
            form.note.trim() !== (selected.value.note ?? '')),
);
useUnsavedChanges(
    () => detailsOpen.value && !!changed.value,
    () => form.processing,
    expenseConfirm.confirmAction,
);
async function canLeaveDetails(): Promise<boolean> {
    if (form.processing || !selected.value) {
        return false;
    }

    return (
        !changed.value ||
        (await expenseConfirm.confirmAction({
            title: 'Descartar alterações?',
            message:
                'A categoria e a nota só ficam actualizadas quando guardar a despesa.',
            confirmLabel: 'Descartar alterações',
            cancelLabel: 'Continuar a editar',
            tone: 'danger',
        }))
    );
}
async function adjacent(offset: 1 | -1): Promise<void> {
    const next = props.expenses.data[position.value + offset];

    if (position.value < 0 || !next || !(await canLeaveDetails())) {
        return;
    }

    openExpense(next);
}
async function closeExpense(goToSupplier = false) {
    if (!(await canLeaveDetails()) || !selected.value) {
        return;
    }

    detailsOpen.value = false;

    if (goToSupplier) {
        router.get(index.url(), { supplier: selected.value.supplier.id });
    }
}
const balanceOptions = [
    { value: '', label: 'Todos os pagamentos', compactLabel: 'Pagamentos' },
    { value: 'open', label: 'Em aberto' },
    { value: 'pending', label: 'Por conferir' },
    { value: 'paid', label: 'Liquidadas' },
];
function balanceLabel(expense: Expense) {
    if (expense.open == null) {
        return 'Por conferir';
    }

    if (expense.open === 0) {
        return 'Liquidada';
    }

    return (
        displayMoney(expense.open, expense.currency) +
        ' em aberto' +
        (expense.due
            ? ' · ' +
              (expense.due < props.today ? 'Venceu ' : 'Vence ') +
              displayDate(expense.due)
            : '')
    );
}
async function openAccount(items = false) {
    if (!selected.value || !(await canLeaveDetails())) {
        return;
    }

    detailsOpen.value = false;
    router.get(
        items
            ? purchaseItems.url(selected.value.id)
            : account.url(selected.value.id),
    );
}
function selectCategory(value: string) {
    category.value = value;
    newQuery();
}
function togglePeriod(): void {
    range.from = props.filters.from ?? null;
    range.to = props.filters.to ?? null;
    datesOpen.value = !datesOpen.value;
}
function quickPeriod(start: string, end: string): void {
    range.from = start;
    range.to = end;
}
function applyRange() {
    if (invalidRange.value) {
        return;
    }

    datesOpen.value = false;
    newQuery(range);
}
function openExpense(expense: Expense) {
    cancelSearch();
    selected.value = expense;
    form.clearErrors();
    form.category = expense.category;
    form.note = expense.note ?? '';
    form.revision = expense.revision;
    detailsOpen.value = true;
}
function save() {
    if (!selected.value || form.processing || !changed.value) {
        return;
    }

    form.put(update.url(selected.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            detailsOpen.value = false;
        },
    });
}
onMounted(() => {
    if (props.filters.expense && props.expenses.data.length === 1) {
        openExpense(props.expenses.data[0]);
    }
});
</script>

<template>
    <AppLayout>
        <Head title="Despesas" />
        <div class="page-shell pb-14">
            <TitleBar section="Compras" title="Despesas">
                <template #meta>
                    <span
                        class="rounded-md bg-[var(--ui-well)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] tabular-nums"
                        >{{ expenses.total }}</span
                    >
                </template>
                <template #actions>
                    <AppButton
                        :href="suppliers.url()"
                        class="max-[360px]:px-2 max-md:grow"
                        ><Store
                            class="size-4 max-[360px]:hidden"
                            aria-hidden="true"
                        />Fornecedores</AppButton
                    >
                    <AppButton
                        v-if="canImport"
                        variant="ink"
                        :href="queryInbox"
                        class="max-[360px]:px-2 max-md:grow"
                        ><ArrowDownToLine
                            class="size-4"
                            aria-hidden="true"
                        />Importar<span class="-ms-1 max-[360px]:sr-only">
                            da AGT</span
                        ></AppButton
                    >
                </template>
            </TitleBar>
            <div class="space-y-5 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="filters.selection"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-[var(--ui-well)] py-1.5 ps-4 pe-1.5"
                >
                    <h2
                        class="flex items-center gap-2 text-sm font-semibold tracking-tight"
                    >
                        <ListChecks
                            class="size-4 text-[var(--ui-ink-2)] max-[375px]:hidden"
                            aria-hidden="true"
                        />
                        Selecção da Caixa AGT
                    </h2>
                    <AppButton
                        :href="index.url()"
                        variant="quiet"
                        size="sm"
                        aria-label="Ver todas as despesas"
                        >Ver todas<ChevronRight
                            class="size-4"
                            aria-hidden="true"
                    /></AppButton>
                </div>
                <div
                    v-else-if="supplier"
                    class="flex flex-wrap items-center gap-3"
                >
                    <EntityAvatar :name="supplier.name" size="lg" />
                    <div class="min-w-0">
                        <h2
                            class="text-lg font-[650] tracking-[-0.02em] wrap-anywhere"
                        >
                            {{ supplier.name ?? 'Fornecedor' }}
                        </h2>
                        <SupplierNif :nif="supplier.nif" />
                    </div>
                    <AppButton
                        size="sm"
                        variant="quiet"
                        :href="allSuppliersUrl"
                        aria-label="Retirar filtro de fornecedor"
                        ><X class="size-4" aria-hidden="true"
                    /></AppButton>
                </div>
                <div
                    v-if="supplier"
                    role="group"
                    aria-label="Compras do fornecedor"
                    class="flex flex-wrap items-center gap-2 max-[375px]:[&>.btn]:basis-full max-sm:[&>.btn]:grow"
                >
                    <AppButton
                        size="sm"
                        :href="prices.url({ query: { supplier: supplier.id } })"
                        >Preços de compra</AppButton
                    >
                    <AppButton
                        external
                        :href="statement.url(supplier.id)"
                        size="sm"
                    >
                        <ArrowDownToLine
                            class="size-4"
                            aria-hidden="true"
                        />Extracto do fornecedor
                    </AppButton>
                </div>
                <ExpenseBreakdown
                    v-for="total in totals"
                    :key="total.currency"
                    :total="total"
                    :active="category"
                    :categories="categories"
                    :filtered="showingSubset"
                    :supplier="!!supplier"
                    @filter="selectCategory"
                />
                <AppButton
                    v-if="filters.due_by"
                    size="sm"
                    @click="newQuery({ due_by: undefined })"
                    >Vencimento até {{ displayDate(filters.due_by)
                    }}<X class="size-3.5" aria-label="Limpar vencimento"
                /></AppButton>
                <div
                    role="group"
                    aria-label="Filtros de despesas"
                    class="grid grid-cols-1 items-center gap-3 min-[360px]:grid-cols-2 sm:flex sm:flex-wrap"
                >
                    <SearchField
                        v-model="term"
                        label="Procurar despesas"
                        placeholder="Fornecedor, NIF ou número"
                        class="col-span-full xl:me-auto"
                    />
                    <SelectInput
                        :model-value="filters.payment ?? ''"
                        :options="balanceOptions"
                        aria-label="Filtrar pagamentos"
                        class="min-w-0 sm:w-56"
                        @update:model-value="
                            (value: string) =>
                                newQuery({ payment: value, due_by: undefined })
                        "
                    />
                    <SelectInput
                        :model-value="category"
                        :options="options"
                        aria-label="Filtrar por categoria"
                        class="min-w-0 sm:w-56"
                        @update:model-value="selectCategory"
                    />
                    <AppButton
                        :aria-expanded="datesOpen"
                        :variant="hasDates ? 'ink' : 'outline'"
                        @click="togglePeriod"
                        :class="{ 'col-span-full': !hasFilters || hasDates }"
                        aria-controls="expense-period"
                    >
                        <CalendarDays class="size-4" aria-hidden="true" />
                        {{
                            hasDates
                                ? [filters.from, filters.to]
                                      .map((value) =>
                                          value ? displayDate(value) : '…',
                                      )
                                      .join(' – ')
                                : 'Período'
                        }}
                    </AppButton>
                    <AppButton
                        v-if="hasFilters"
                        variant="quiet"
                        :class="{ 'col-span-full': hasDates }"
                        :href="clearUrl"
                        >Limpar</AppButton
                    >
                </div>
                <form
                    v-show="datesOpen"
                    id="expense-period"
                    class="flex flex-wrap items-end gap-4 rounded-xl border border-[var(--ui-hairline)] p-4"
                    @submit.prevent="applyRange"
                >
                    <PeriodShortcuts
                        :today="today"
                        fiscal-year
                        :start="range.from"
                        :end="range.to"
                        class="basis-full"
                        @select="quickPeriod"
                    />
                    <FormField
                        for="purchase-from"
                        label="De"
                        class="min-w-0 grow"
                    >
                        <DateInput
                            id="purchase-from"
                            v-model="range.from"
                            :max-date="range.to ?? undefined"
                        />
                    </FormField>
                    <FormField
                        for="purchase-to"
                        label="Até"
                        class="min-w-0 grow"
                    >
                        <DateInput
                            id="purchase-to"
                            v-model="range.to"
                            :min-date="range.from ?? undefined"
                        />
                    </FormField>
                    <AppButton
                        type="submit"
                        variant="ink"
                        :disabled="invalidRange"
                        >Aplicar período</AppButton
                    >
                    <p
                        v-if="invalidRange"
                        role="alert"
                        class="basis-full text-sm text-[var(--ui-critical)]"
                    >
                        A data final tem de ser igual ou posterior à inicial.
                    </p>
                </form>
                <EmptyState
                    v-if="!expenses.data.length"
                    :illustration="showingSubset ? undefined : 'receipt'"
                    :icon="showingSubset ? Search : ReceiptText"
                    :title="
                        showingSubset
                            ? 'Nenhuma despesa encontrada'
                            : 'A sua primeira despesa começa na Caixa AGT'
                    "
                    :description="
                        hasFilters
                            ? 'Experimente outro período, categoria ou fornecedor.'
                            : filters.selection
                              ? 'Esta selecção não tem despesas disponíveis na empresa actual.'
                              : 'Reveja as facturas recebidas e escolha as que quer guardar. A Facturac regista cada fornecedor pelo NIF.'
                    "
                >
                    <AppButton v-if="hasFilters" :href="clearUrl"
                        >Limpar filtros</AppButton
                    >
                    <AppButton
                        v-else-if="canImport && !showingSubset"
                        :href="queryInbox"
                        variant="ink"
                        ><Inbox class="size-4" aria-hidden="true" />Consultar
                        recebidas</AppButton
                    >
                </EmptyState>
                <div
                    v-else
                    class="overflow-hidden border-b border-[var(--ui-hairline)]"
                >
                    <DataTable
                        interactive
                        class="hidden xl:block"
                        caption="Facturas recebidas importadas como despesas"
                    >
                        <template #head>
                            <th>Fornecedor</th>
                            <th>Documento</th>
                            <th>Data</th>
                            <th>Categoria</th>
                            <th class="text-end">Total</th>
                            <th class="w-10">
                                <span class="sr-only">Detalhes</span>
                            </th>
                        </template>
                        <tr
                            v-for="expense in expenses.data"
                            :key="expense.id"
                            class="group relative"
                        >
                            <td>
                                <button
                                    type="button"
                                    class="flex items-center gap-3 rounded-md text-start font-semibold focus-ring"
                                    :aria-label="
                                        'Ver despesa ' +
                                        purchaseReference(expense)
                                    "
                                    data-nav-row
                                    @click="openExpense(expense)"
                                >
                                    <EntityAvatar
                                        :name="expense.supplier.name"
                                    />
                                    <span class="max-w-72 wrap-anywhere">{{
                                        expense.supplier.name ||
                                        'NIF ' + expense.supplier.nif
                                    }}</span>
                                </button>
                            </td>
                            <td
                                class="text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-2)] tabular-nums"
                            >
                                {{ purchaseReference(expense) }}
                                <span
                                    class="mt-1 block text-xs text-[var(--ui-ink-3)]"
                                    :class="{
                                        'text-[var(--ui-critical)]!':
                                            expense.open &&
                                            expense.due &&
                                            expense.due < today,
                                    }"
                                    >{{ balanceLabel(expense) }}</span
                                >
                            </td>
                            <td
                                class="text-[0.8125rem] whitespace-nowrap text-[var(--ui-ink-2)]"
                            >
                                {{ displayDate(expense.date) }}
                            </td>
                            <td>
                                <span
                                    class="inline-flex items-center gap-2 text-[0.8125rem] text-[var(--ui-ink-2)]"
                                    ><span
                                        class="size-2 shrink-0 rounded-full"
                                        :style="{
                                            backgroundColor: categoryColor(
                                                expense.category,
                                            ),
                                        }"
                                        aria-hidden="true"
                                    />{{ categoryName(expense.category) }}</span
                                >
                            </td>
                            <td class="text-end font-semibold tabular-nums">
                                {{
                                    displayMoney(
                                        expense.gross,
                                        expense.currency,
                                    )
                                }}
                            </td>
                            <td>
                                <ChevronRight
                                    class="size-4 text-[var(--ui-ink-3)] transition-transform motion-safe:group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </td>
                        </tr>
                    </DataTable>
                    <div class="divide-y divide-[var(--ui-line)] xl:hidden">
                        <button
                            v-for="expense in expenses.data"
                            :key="expense.id"
                            type="button"
                            class="flex w-full items-start gap-3 p-4 text-left text-sm focus-ring hover:bg-[var(--ui-wash)]"
                            data-nav-row
                            @click="openExpense(expense)"
                        >
                            <EntityAvatar :name="expense.supplier.name" />
                            <span class="min-w-0 flex-1">
                                <span
                                    class="flex flex-wrap justify-between gap-x-4 gap-y-1 font-semibold"
                                >
                                    <span class="wrap-anywhere">{{
                                        expense.supplier.name ||
                                        'NIF ' + expense.supplier.nif
                                    }}</span>
                                    <span class="tabular-nums">{{
                                        displayMoney(
                                            expense.gross,
                                            expense.currency,
                                        )
                                    }}</span>
                                </span>
                                <span
                                    class="mt-1 block text-xs wrap-anywhere text-[var(--ui-ink-3)]"
                                    >{{ purchaseReference(expense) }} ·
                                    {{ displayDate(expense.date) }}</span
                                >
                                <span
                                    class="mt-1 block text-xs text-[var(--ui-ink-2)]"
                                    >{{ balanceLabel(expense) }}</span
                                >
                                <span
                                    class="mt-2 flex items-center gap-2 text-xs text-[var(--ui-ink-2)]"
                                    ><span
                                        class="size-2 rounded-full"
                                        :style="{
                                            backgroundColor: categoryColor(
                                                expense.category,
                                            ),
                                        }"
                                    />{{ categoryName(expense.category) }}</span
                                >
                            </span>
                        </button>
                    </div>
                </div>
                <RegisterFooter :page="expenses" />
            </div>
        </div>
        <RecordDialog
            :open="detailsOpen"
            :confirmation="expenseConfirm"
            title="Detalhes da despesa"
            eyebrow="Compras"
            @close="closeExpense()"
        >
            <template v-if="position >= 0 && expenses.data.length > 1" #context>
                <div
                    class="-ms-1.5 -mt-2 flex items-center gap-1.5 pe-12 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)]"
                >
                    <button
                        class="icon-button rounded-lg focus-ring enabled:hover:bg-[var(--ui-wash)] disabled:opacity-40"
                        type="button"
                        :disabled="position === 0 || form.processing"
                        aria-label="Despesa anterior"
                        @click="adjacent(-1)"
                    >
                        <ChevronLeft class="size-4" aria-hidden="true" />
                    </button>
                    <span
                        class="tabular-nums"
                        aria-live="polite"
                        aria-atomic="true"
                        >{{ position + 1 }} de {{ expenses.data.length
                        }}<span v-if="expenses.total > expenses.data.length">
                            nesta página</span
                        ><span class="sr-only">
                            ·
                            {{
                                selected ? purchaseReference(selected) : ''
                            }}</span
                        ></span
                    >
                    <button
                        class="icon-button rounded-lg focus-ring enabled:hover:bg-[var(--ui-wash)] disabled:opacity-40"
                        type="button"
                        :disabled="
                            position === expenses.data.length - 1 ||
                            form.processing
                        "
                        aria-label="Despesa seguinte"
                        @click="adjacent(1)"
                    >
                        <ChevronRight class="size-4" aria-hidden="true" />
                    </button>
                </div>
            </template>
            <form v-if="selected" class="space-y-5" @submit.prevent="save">
                <button
                    type="button"
                    @click="closeExpense(true)"
                    aria-label="Ver todas as despesas deste fornecedor"
                    class="flex w-full items-center gap-3 rounded-lg text-start focus-ring"
                >
                    <EntityAvatar :name="selected.supplier.name" size="lg" />
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold wrap-anywhere">
                            {{ selected.supplier.name || 'Fornecedor' }}
                        </p>
                        <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            NIF {{ selected.supplier.nif }}
                        </p>
                    </div>
                    <ChevronRight class="size-4" aria-hidden="true" />
                </button>
                <div
                    class="space-y-2.5 rounded-xl border border-[var(--ui-hairline)] bg-[var(--ui-head)] p-4 text-sm"
                >
                    <div
                        class="flex flex-wrap justify-between gap-2 border-b border-[var(--ui-hairline)] pb-3 font-semibold"
                    >
                        <span class="wrap-anywhere">{{
                            purchaseReference(selected)
                        }}</span
                        ><span>{{ displayDate(selected.date) }}</span>
                    </div>
                    <div
                        class="flex justify-between gap-3 text-[var(--ui-ink-2)]"
                    >
                        <span>Valor líquido</span
                        ><span class="tabular-nums">{{
                            displayMoney(selected.net, selected.currency)
                        }}</span>
                    </div>
                    <div
                        class="flex justify-between gap-3 text-[var(--ui-ink-2)]"
                    >
                        <span>Impostos</span
                        ><span class="tabular-nums">{{
                            displayMoney(selected.tax, selected.currency)
                        }}</span>
                    </div>
                    <div
                        class="flex justify-between gap-3 text-base font-semibold"
                    >
                        <span>Total</span
                        ><span class="tabular-nums">{{
                            displayMoney(selected.gross, selected.currency)
                        }}</span>
                    </div>
                </div>
                <button
                    type="button"
                    class="flex w-full items-center gap-3 rounded-lg border border-[var(--ui-line)] p-3 text-start focus-ring hover:bg-[var(--ui-wash)]"
                    @click="openAccount(false)"
                >
                    <span class="min-w-0 flex-1"
                        ><span class="block text-sm font-semibold"
                            >Pagamentos e comprovativos</span
                        >
                        <span
                            class="mt-1 block text-xs text-[var(--ui-ink-2)]"
                            >{{ balanceLabel(selected) }}</span
                        ></span
                    ><ChevronRight class="size-4 shrink-0" aria-hidden="true" />
                </button>
                <button
                    type="button"
                    class="flex w-full items-center gap-3 rounded-lg border border-[var(--ui-line)] p-3 text-start focus-ring hover:bg-[var(--ui-wash)]"
                    @click="openAccount(true)"
                >
                    <span class="min-w-0 flex-1"
                        ><span class="block text-sm font-semibold"
                            >Artigos da despesa</span
                        ><span class="mt-1 block text-xs text-[var(--ui-ink-2)]"
                            >Associar artigos, comparar preços e dar entrada no
                            stock</span
                        ></span
                    >
                    <ChevronRight class="size-4 shrink-0" aria-hidden="true" />
                </button>
                <FormField
                    label="Categoria"
                    for="expense-category"
                    :error="form.errors.category"
                    ><SelectInput
                        id="expense-category"
                        v-model="form.category"
                        :options="categories"
                /></FormField>
                <FormField
                    label="Nota interna"
                    optional
                    for="expense-note"
                    :error="form.errors.note"
                >
                    <textarea
                        id="expense-note"
                        v-model="form.note"
                        rows="3"
                        maxlength="1000"
                        class="form-input [field-sizing:content] max-h-52 resize-y pointer-coarse:resize-none"
                        placeholder="Acrescente uma nota para a sua equipa…"
                    />
                </FormField>
                <p
                    v-if="form.errors.revision"
                    role="alert"
                    class="text-sm text-[var(--ui-critical)]"
                >
                    {{ form.errors.revision }}
                </p>
                <div class="record-actions flex-wrap items-center">
                    <span
                        class="me-auto text-xs text-[var(--ui-ink-3)] max-sm:basis-full"
                        >Caixa AGT · {{ selected.importedAt }}</span
                    >
                    <AppButton
                        :disabled="form.processing"
                        @click="closeExpense()"
                        >Fechar</AppButton
                    >
                    <AppButton
                        variant="ink"
                        type="submit"
                        :disabled="form.processing || !changed"
                        >{{
                            form.processing ? 'A guardar…' : 'Guardar'
                        }}</AppButton
                    >
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
