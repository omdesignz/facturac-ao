<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    CalendarDays,
    FileSpreadsheet,
    ListFilter,
    ListChecks,
    X,
    SlidersHorizontal,
    ArrowUpRight,
    ArrowDownToLine,
    CircleCheck,
    ReceiptText,
    ShieldCheck,
} from '@lucide/vue';
import {
    computed,
    ref,
    watch,
    nextTick,
    onMounted,
    onBeforeUnmount,
} from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import ExpenseReview from '@/components/ExpenseReview.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FormField from '@/components/FormField.vue';
import InboxDecision from '@/components/InboxDecision.vue';
import InboxDocument from '@/components/InboxDocument.vue';
import InboxHistory from '@/components/InboxHistory.vue';
import InboxIllustration from '@/components/InboxIllustration.vue';
import InboxLookup from '@/components/InboxLookup.vue';
import PeriodShortcuts from '@/components/PeriodShortcuts.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import SelectionTray from '@/components/SelectionTray.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    compare,
    mergeListing,
    purchases,
    purchaseIdentity,
    correctionReasons,
} from '@/lib/agt-inbox';
import type {
    Direction,
    DetailResult,
    HistoryState,
    Scope,
    DocumentRow,
    ReviewedExpense,
    Listing,
    InboxResult,
} from '@/lib/agt-inbox';
import { displayDate } from '@/lib/dates';
import {
    displayMoney,
    purchaseReference,
    totalsByCurrency,
} from '@/lib/purchases';
import type { Category } from '@/lib/purchases';
import { show as connection } from '@/routes/agt/connection';
import { index as monitor } from '@/routes/agt/submissions';
import { index as expenses } from '@/routes/expenses';
import { index as suppliers } from '@/routes/suppliers';
import { items as expenseItems } from '@/routes/supply';

const props = defineProps<{
    company: string;
    categories?: Category[];
    receivedOnly?: boolean;
    companyName: string;
    nif: string;
    connected: boolean;
    start: string;
    today: string;
}>();
type InboxMode = 'period' | 'detail' | 'history';
const mode = ref<InboxMode>('period');
const lookup = ref<InstanceType<typeof InboxLookup>>();
const views = computed<{ value: InboxMode; label: string }[]>(() => [
    { value: 'period', label: 'Por período' },
    ...(props.connected
        ? [{ value: 'detail' as const, label: 'QR ou número' }]
        : []),
    { value: 'history', label: 'Histórico' },
]);
function changeMode(value: InboxMode) {
    if (mode.value === value) {
        return;
    }

    clearReceipt();
    mode.value = value;
}
async function inspect(row: DocumentRow) {
    changeMode('detail');
    await nextTick();
    await lookup.value?.open(row);
}
function rowMatches(row: DocumentRow, from: DocumentRow) {
    return purchaseIdentity(row) === purchaseIdentity(from);
}
function refreshDetail({ direction, row }: DetailResult) {
    const target = lists.value[direction]?.rows.filter((candidate) =>
        rowMatches(candidate, row),
    );

    if (target?.length === 1) {
        const previous = target[0];

        if (direction === 'RECEBIDAS') {
            selected.value = selected.value.filter(
                (key) => key !== purchaseIdentity(previous),
            );
        }

        previous.expense = row.expense;
        previous.itemSuggestions = undefined;
        previous.lines = undefined;
        previous.history = row.history;
        previous.status = row.status;
        previous.acceptance = row.acceptance;
        previous.corrects = row.corrects;
        previous.references = row.references ?? previous.references;
        previous.payments = row.payments ?? previous.payments;

        if (previous.date === row.date) {
            Object.assign(previous, row, { number: previous.number });
        } else {
            previous.expense = undefined;
            previous.summary = true;
        }
    }
}
function saved(row: DocumentRow, state: HistoryState) {
    row.history = state;

    for (const key of directions) {
        for (const candidate of lists.value[key]?.rows ?? []) {
            if (rowMatches(candidate, row)) {
                candidate.history = state;
            }
        }
    }
}
const start = ref(props.start);
const end = ref(props.today);
const direction = ref<Scope>(props.receivedOnly ? 'RECEBIDAS' : 'BOTH');
const active = ref<Direction>('EMITIDAS');
const lists = ref<Partial<Record<Direction, Listing>>>({});
const local = ref<DocumentRow[] | null>(null);
const pasted = ref('');
const imported = ref<DocumentRow[] | null>(null);
const warning = ref('');
const search = ref('');
const filter = ref('all');
const directions: Direction[] = ['EMITIDAS', 'RECEBIDAS'];
const names = { EMITIDAS: 'Emitidas', RECEBIDAS: 'Recebidas' };
const changingQuery = ref(false);
const comparingPurchases = ref(false);
const mobileFilters = ref(false);
const tabs = computed(() =>
    directions
        .filter((key) => lists.value[key])
        .map((key) => ({
            label: names[key] + (lists.value[key]?.error ? ' · Erro' : ''),
            value: key,
            count: lists.value[key]?.error
                ? undefined
                : lists.value[key]?.total,
        })),
);
function setPeriod(from: string, to: string): void {
    start.value = from;
    end.value = to;
}

const directionOptions: { label: string; value: Scope }[] = [
    { value: 'BOTH', label: 'Emitidas e recebidas' },
    { value: 'EMITIDAS', label: 'Emitidas' },
    { value: 'RECEBIDAS', label: 'Recebidas' },
];
const toReview = ref<DocumentRow[]>([]);
const selected = ref<string[]>([]);
const outcome = ref('');
const receiptIds = ref<string[]>([]);
const receiptUrl = computed(() =>
    expenses.url({
        query:
            receiptIds.value.length === 1
                ? { expense: receiptIds.value[0] }
                : { selection: receiptIds.value },
    }),
);
const newSuppliers = ref<{ id: string; label: string }[]>([]);
function clearReceipt() {
    outcome.value = '';
    receiptIds.value = [];
    newSuppliers.value = [];
}
const receiptNotice = ref<HTMLElement | null>(null);
const queryHeading = ref<HTMLElement | null>(null);
function reopenQuery() {
    if (mode.value === 'detail') {
        toReview.value = [];
        lookup.value?.reset();

        return;
    }

    selected.value = [];
    toReview.value = [];
    changingQuery.value = true;
}

function revealImport() {
    if (changingQuery.value && queryHeading.value) {
        queryHeading.value.focus({ preventScroll: true });
        queryHeading.value.scrollIntoView({ block: 'center' });

        return;
    }

    if (outcome.value && receiptNotice.value) {
        receiptNotice.value.focus({ preventScroll: true });
        receiptNotice.value.scrollIntoView({ block: 'nearest' });
    }
}
const filterOptions = computed(() => [
    { label: 'Todos os resultados', value: 'all' },
    ...(!issued.value
        ? [
              { value: 'ready', label: 'Por importar' },
              { value: 'imported', label: 'Já importadas' },
          ]
        : []),
    { label: 'A rever', value: 'review' },
    { label: 'Alterações e notas', value: 'corrections' },
    ...(book.value
        ? [
              'Confere',
              'Divergência',
              'Só na AGT',
              issued.value ? 'Só na Facturac' : 'Só nas compras',
              ...(!issued.value ? ['Possível correspondência'] : []),
          ]
        : []
    ).map((label) => ({ label, value: label })),
    { label: 'Duplicado', value: 'Duplicado' },
    { label: 'Dados parciais', value: 'Dados parciais' },
    { label: 'Por confirmar pelo comprador', value: 'pending' },
    { label: 'Rejeitadas pelo comprador', value: 'rejected' },
]);
const periodOk = computed(
    () =>
        !!start.value &&
        !!end.value &&
        start.value <= end.value &&
        end.value <= props.today &&
        start.value >= '2000-01-01' &&
        Date.parse(end.value) - Date.parse(start.value) <= 30 * 86400000,
);
const listing = computed(() => lists.value[active.value]);
const issued = computed(() => active.value === 'EMITIDAS');
const book = computed(() => (issued.value ? local.value : imported.value));
const matches = computed(() =>
    listing.value ? compare(listing.value, book.value, active.value) : [],
);
const matched = computed(
    () => matches.value.filter((match) => match.label === 'Confere').length,
);
function searchable(value: string) {
    return value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}
const query = computed(() => searchable(search.value.trim()));
const searchLabel = computed(() =>
    issued.value ? 'Número ou NIF do emitente' : 'Fornecedor, NIF ou número',
);
type Match = ReturnType<typeof compare>[number];

function expenseStatus({ agt, external }: Match) {
    return external.length === 1 ? agt?.expense?.state : undefined;
}

function needsReview(match: Match) {
    if (correctionReasons(match.agt).length || match.agt?.acceptance === 'R') {
        return true;
    }

    if (issued.value || book.value) {
        return match.label !== 'Confere';
    }

    return !['ready', 'imported'].includes(expenseStatus(match) ?? '');
}

const ready = computed(() =>
    matches.value.filter((match) => expenseStatus(match) === 'ready'),
);
const importedCount = computed(
    () =>
        matches.value.filter((match) => expenseStatus(match) === 'imported')
            .length,
);
const stats = computed(() => {
    const checking = issued.value || !!book.value;

    return [
        {
            label: checking ? 'Na AGT' : 'Todas',
            count: listing.value?.total ?? 0,
            filter: 'all',
        },
        checking
            ? {
                  label: issued.value ? 'No Facturac' : 'Nas compras',
                  count: book.value?.length ?? '—',
                  filter: null,
              }
            : {
                  label: 'Por importar',
                  count: ready.value.length,
                  filter: 'ready',
              },
        checking
            ? {
                  label: 'Conferem',
                  count: book.value ? matched.value : '—',
                  filter: book.value ? 'Confere' : null,
              }
            : {
                  label: 'Já importadas',
                  count: importedCount.value,
                  filter: 'imported',
              },
        {
            label: 'A rever',
            count:
                checking && !book.value
                    ? '—'
                    : matches.value.filter(needsReview).length,
            filter: checking && !book.value ? null : 'review',
        },
    ];
});
const visible = computed(() =>
    matches.value.filter((match) => {
        const { row, label } = match;
        const matchesFilter =
            filter.value === 'all' ||
            filter.value === expenseStatus(match) ||
            (filter.value === 'review' && needsReview(match)) ||
            (filter.value === 'corrections' &&
                correctionReasons(match.agt).length > 0) ||
            filter.value === label ||
            (filter.value === 'pending' && row.acceptance === 'N') ||
            (filter.value === 'rejected' && row.acceptance === 'R');
        const savedName = row.expense?.supplierLabel;

        return (
            matchesFilter &&
            (!query.value ||
                searchable(
                    [
                        issued.value ? row.number : purchaseReference(row),
                        row.expenseKey,
                        row.supplier,
                        row.supplierName,
                        savedName,
                    ].join(' '),
                ).includes(query.value))
        );
    }),
);
const selectable = computed(() =>
    listing.value?.error || issued.value
        ? []
        : visible.value.filter((match) => expenseStatus(match) === 'ready'),
);
/** A filter narrows the list, but a review always shows every invoice that will be imported. */
const selectedRows = computed(() =>
    listing.value?.error || issued.value
        ? []
        : ready.value
              .filter(({ key }) => selected.value.includes(key))
              .slice(0, 10),
);
const checked = computed(() =>
    selectedRows.value.flatMap(({ agt }) => (agt ? [agt] : [])),
);
const hiddenRows = computed(() => {
    const shown = new Set(selectable.value.map(({ key }) => key));

    return selectedRows.value.filter(({ key }) => !shown.has(key));
});
const hiddenInReview = computed(
    () =>
        hiddenRows.value.filter(
            ({ agt }) => agt && toReview.value.includes(agt),
        ).length,
);
const capacity = computed(() => 10 - hiddenRows.value.length);
const allSelected = computed(() => {
    const limit = Math.min(selectable.value.length, capacity.value);

    return (
        limit > 0 && checked.value.length - hiddenRows.value.length === limit
    );
});
const selectionLabel = computed(() => {
    if (!capacity.value) {
        return 'Limite de 10 facturas';
    }

    if (allSelected.value) {
        return hiddenRows.value.length ? 'Desmarcar visíveis' : 'Desmarcar';
    }

    if (selectable.value.length > capacity.value) {
        return 'Seleccionar ' + capacity.value;
    }

    return hiddenRows.value.length
        ? 'Seleccionar visíveis'
        : 'Seleccionar todas';
});
function showAllReceipts() {
    search.value = '';
    filter.value = 'all';
    mobileFilters.value = false;
}
function excludeFromReview(row: DocumentRow) {
    if (toReview.value.length < 2 || !toReview.value.includes(row)) {
        return;
    }

    toReview.value = toReview.value.filter((item) => item !== row);
    selected.value = selectedRows.value
        .filter(({ agt }) => agt !== row)
        .map(({ key }) => key);
}
const selectedAmount = computed(() => {
    const totals = totalsByCurrency(checked.value);

    return totals.length === 1
        ? displayMoney(totals[0][1], totals[0][0])
        : totals.length + ' moedas';
});

function review(rows: DocumentRow[]) {
    clearReceipt();
    const order = Array.from(new Set(rows.map((row) => row.supplier)));
    toReview.value = [...rows].sort(
        (a, b) => order.indexOf(a.supplier) - order.indexOf(b.supplier),
    );
}
function importedExpenses(result: ReviewedExpense[]) {
    receiptIds.value = [...new Set(result.map(({ id }) => id))];
    const created = result.filter((item) => item.created).length;
    const savedByNif = new Map<string, ReviewedExpense['supplier']>();
    const registered = new Map<string, string>();
    toReview.value.forEach((row, index) => {
        const { id, supplier, linesSaved } = result[index];
        savedByNif.set(row.supplier, supplier);

        if (supplier?.created) {
            registered.set(supplier.id, supplier.name || 'NIF ' + row.supplier);
        }

        row.expense = {
            state: 'imported',
            id,
            linesSaved,
            supplierLabel: supplier?.name ?? row.expense?.supplierLabel,
        };

        if (linesSaved) {
            delete row.itemSuggestions;
        }

        for (const candidate of lists.value.RECEBIDAS?.rows ?? []) {
            if (rowMatches(candidate, row)) {
                candidate.expense = row.expense;

                if (linesSaved) {
                    delete candidate.itemSuggestions;
                }
            }
        }
    });
    newSuppliers.value = Array.from(registered, ([id, label]) => ({
        id,
        label,
    }));

    for (const row of lists.value.RECEBIDAS?.rows ?? []) {
        if (row.expense?.state === 'ready' && savedByNif.has(row.supplier)) {
            const saved = savedByNif.get(row.supplier);
            row.expense.newSupplier = false;

            if (saved) {
                row.expense.recentCategory = saved.recentCategory;
                row.expense.supplierLabel = saved.name;
            }
        }
    }

    outcome.value =
        created === 0
            ? result.length === 1
                ? 'A despesa já estava registada.'
                : 'Estas despesas já estavam registadas.'
            : created === 1
              ? 'Uma despesa importada.'
              : created + ' despesas importadas.';

    if (created > 0 && created < result.length) {
        outcome.value += ' As restantes já estavam registadas.';
    }

    toReview.value = [];
    selected.value = selectedRows.value.map(({ key }) => key);
}
function toggleAll() {
    if (!capacity.value) {
        return;
    }

    if (allSelected.value) {
        selected.value = hiddenRows.value.map(({ key }) => key);

        return;
    }

    const chosen = new Set(selectedRows.value.map(({ key }) => key));

    for (const { key } of selectable.value) {
        if (chosen.size === 10) {
            break;
        }

        chosen.add(key);
    }

    selected.value = [...chosen];
}
function clearResults() {
    mode.value = 'period';
    lookup.value?.clear();
    changingQuery.value = false;
    comparingPurchases.value = false;
    mobileFilters.value = false;
    toReview.value = [];
    selected.value = [];
    clearReceipt();
    lists.value = {};
    local.value = null;
    pasted.value = '';
    imported.value = null;
    warning.value = '';
    search.value = '';
    filter.value = 'all';
}
function receive(result: InboxResult) {
    if (result.start !== start.value || result.end !== end.value) {
        return;
    }

    if (result.page === 0) {
        toReview.value = [];
        selected.value = [];
        clearReceipt();
        lists.value = {};
        local.value = null;
        changingQuery.value = false;
        const issuedPage = result.lists.EMITIDAS;
        const receipts = result.lists.RECEBIDAS;
        const onlyReceipts =
            issuedPage &&
            'total' in issuedPage &&
            issuedPage.total === 0 &&
            receipts &&
            'total' in receipts &&
            receipts.total > 0;
        active.value =
            direction.value === 'RECEBIDAS' || onlyReceipts
                ? 'RECEBIDAS'
                : 'EMITIDAS';
        search.value = '';
        filter.value = 'all';
    }

    for (const key of directions) {
        const part = result.lists[key];

        if (part) {
            lists.value[key] = mergeListing(
                lists.value[key],
                part,
                result.page,
            );

            if (key === 'EMITIDAS' && 'rows' in part) {
                local.value = result.local ?? null;
            }
        }
    }
}
function comparePurchases() {
    try {
        imported.value = purchases(pasted.value, start.value, end.value);
        warning.value = '';
        filter.value = 'all';
        pasted.value = '';
        comparingPurchases.value = false;
    } catch (error) {
        warning.value = (error as Error).message;
    }
}
watch(
    [start, end, direction, () => props.company, () => props.nif],
    clearResults,
);
watch(active, () => {
    selected.value = [];
    clearReceipt();
    comparingPurchases.value = false;
    filter.value = 'all';
    search.value = '';
});
onMounted(() => window.addEventListener('pagehide', clearResults));
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', clearResults);
    clearResults();
});
</script>
<template>
    <AppLayout :selecting="mode === 'period' && checked.length > 0">
        <Head title="Caixa AGT" />
        <TitleBar register section="Compras" title="Caixa AGT">
            <template #actions>
                <AppButton :href="expenses.url()"
                    ><ReceiptText class="size-4" aria-hidden="true" />Ver
                    despesas</AppButton
                >
                <AppButton
                    class="max-md:hidden"
                    variant="quiet"
                    :href="monitor.url()"
                    >Monitor AGT<ArrowUpRight class="size-4" aria-hidden="true"
                /></AppButton>
            </template>
        </TitleBar>
        <div class="px-4 sm:px-6 lg:px-8">
            <FilterTabs
                label="Vistas da Caixa AGT"
                :model-value="mode"
                :options="views"
                @update:model-value="changeMode"
                class="border-b border-[var(--ui-hairline)]"
            />
        </div>
        <div class="space-y-3.5 px-4 pb-14 sm:space-y-5 sm:px-6 lg:px-8">
            <InboxLookup
                v-if="mode === 'detail' && connected"
                ref="lookup"
                class="mt-5"
                :company="company"
                :company-name="companyName"
                :nif="nif"
                :outcome="outcome"
                @reset="clearReceipt"
                @review="review([$event])"
                @received="refreshDetail"
                @period="changeMode('period')"
                @saved="saved"
            />
            <InboxHistory
                v-else-if="mode === 'history'"
                class="mt-5"
                :company="company"
                :today="today"
                :connected="connected"
                @lookup="inspect"
            />
            <template v-else>
                <section
                    v-if="listing && !changingQuery"
                    class="flex flex-wrap items-center gap-2 border-b border-[var(--ui-hairline)] py-3.5 sm:gap-4 sm:py-4"
                >
                    <div class="flex min-w-0 flex-1 items-center gap-3">
                        <span
                            class="hidden shrink-0 text-[var(--ui-ink-3)] sm:block"
                        >
                            <CalendarDays class="size-5" aria-hidden="true" />
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-sm font-semibold">
                                {{ displayDate(start)
                                }}<template v-if="end !== start">
                                    – {{ displayDate(end) }}</template
                                >
                            </h2>
                            <p
                                class="mt-1 truncate text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                <span class="max-md:hidden"
                                    >{{ companyName }} · </span
                                >NIF {{ nif }} · Produção
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <AppButton
                            size="sm"
                            class="max-sm:size-10 max-sm:px-0 pointer-coarse:size-11 sm:pointer-coarse:w-auto sm:pointer-coarse:px-3"
                            aria-label="Alterar consulta"
                            title="Alterar consulta"
                            @click="changingQuery = true"
                        >
                            <SlidersHorizontal
                                class="size-4"
                                aria-hidden="true"
                            /><span class="max-sm:sr-only"
                                >Alterar consulta</span
                            >
                        </AppButton>
                        <AppButton
                            size="sm"
                            class="max-sm:size-10 max-sm:px-0 pointer-coarse:size-11 sm:pointer-coarse:w-auto sm:pointer-coarse:px-3"
                            variant="quiet"
                            aria-label="Limpar dados"
                            title="Limpar dados"
                            @click="clearResults"
                        >
                            <X
                                class="size-4 sm:hidden"
                                aria-hidden="true"
                            /><span class="max-sm:sr-only">Limpar dados</span>
                        </AppButton>
                    </div>
                </section>
                <section
                    v-show="!listing || changingQuery"
                    class="space-y-5 border-b border-[var(--ui-hairline)] py-5 sm:py-6"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <div>
                            <h2
                                ref="queryHeading"
                                tabindex="-1"
                                class="font-semibold"
                            >
                                {{ companyName }}
                            </h2>
                            <p class="text-sm text-[var(--ui-ink-2)]">
                                NIF {{ nif }} · Produção
                            </p>
                        </div>
                        <span
                            class="inline-flex items-center gap-1.5 text-[0.8125rem] font-medium text-[var(--ui-positive)]"
                            ><ShieldCheck class="size-4" aria-hidden="true" />Só
                            leitura</span
                        >
                    </div>
                    <template v-if="connected">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <PeriodShortcuts
                                :today="today"
                                :start="start"
                                :end="end"
                                @select="setPeriod"
                            />
                            <AppButton
                                v-if="listing"
                                variant="quiet"
                                size="sm"
                                class="sm:ms-auto"
                                @click="changingQuery = false"
                                >Voltar aos resultados</AppButton
                            >
                        </div>
                        <div
                            class="grid items-end gap-4 sm:grid-cols-2 min-[83rem]:grid-cols-[1.4fr_1fr_1fr_auto]"
                        >
                            <FormField label="Facturas" for="list-scope">
                                <SelectInput
                                    id="list-scope"
                                    v-model="direction"
                                    :options="directionOptions"
                                />
                            </FormField>
                            <FormField for="start" label="De">
                                <DateInput
                                    id="start"
                                    :model-value="start"
                                    :clearable="false"
                                    min-date="2000-01-01"
                                    :max-date="today"
                                    @update:model-value="start = $event ?? ''"
                                />
                            </FormField>
                            <FormField for="end" label="Até">
                                <DateInput
                                    id="end"
                                    :model-value="end"
                                    :clearable="false"
                                    :min-date="start || '2000-01-01'"
                                    :max-date="today"
                                    @update:model-value="end = $event ?? ''"
                                />
                            </FormField>
                            <DeviceApproval
                                v-if="periodOk"
                                :key="company + start + end + direction"
                                purpose="inbox"
                                :expected-nif="nif"
                                :context="{
                                    company,
                                    direction,
                                    start,
                                    end,
                                    page: 0,
                                }"
                                @inbox="receive"
                            />
                        </div>
                        <p
                            v-if="!periodOk"
                            role="alert"
                            class="text-sm text-red-700 dark:text-red-300"
                        >
                            Seleccione até 31 dias consecutivos, sem ultrapassar
                            a data de hoje.
                        </p>
                        <p
                            v-else
                            class="text-[0.8125rem] leading-5 text-[var(--ui-ink-3)]"
                        >
                            Até 31 dias por consulta. Aprove cada página no
                            dispositivo. Só ficam guardados os resumos e as
                            despesas que escolher.
                        </p>
                    </template>
                    <template v-else
                        ><p>
                            Verifique a ligação de produção e a chave do
                            representante antes de consultar as facturas.
                        </p>
                        <AppButton :href="connection.url()"
                            >Ligação AGT</AppButton
                        ></template
                    >
                </section>
                <div
                    v-if="!listing && connected"
                    class="mx-auto max-w-md py-5 text-center sm:py-12"
                >
                    <InboxIllustration class="mx-auto mb-4 w-40" />
                    <h2 class="text-lg font-semibold">
                        Confira as facturas da empresa
                    </h2>
                    <p class="mt-2 text-sm/6 text-[var(--ui-ink-2)]">
                        Compare as vendas com os seus registos ou importe
                        facturas recebidas como despesas. A consulta não altera
                        documentos nem confirma compras na AGT.
                    </p>
                    <InboxDecision :company="company" />
                </div>
                <template v-if="listing">
                    <div
                        class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                        :class="{
                            'border-b border-[var(--ui-hairline)]':
                                tabs.length > 1,
                        }"
                    >
                        <h2
                            v-if="tabs.length === 1"
                            class="text-[0.9375rem] font-semibold tracking-[-0.02em]"
                        >
                            {{
                                issued
                                    ? 'Facturas emitidas'
                                    : 'Facturas recebidas'
                            }}
                        </h2>
                        <FilterTabs
                            v-else
                            v-model="active"
                            label="Facturas consultadas"
                            :options="tabs"
                        />
                        <AppButton
                            v-if="
                                !issued &&
                                (!listing.error || listing.rows.length)
                            "
                            variant="quiet"
                            size="sm"
                            class="max-sm:-me-2"
                            :aria-expanded="comparingPurchases"
                            aria-controls="compare-purchases"
                            @click="comparingPurchases = !comparingPurchases"
                        >
                            <FileSpreadsheet
                                class="size-4"
                                aria-hidden="true"
                            />
                            {{
                                imported
                                    ? 'Compras comparadas · ' + imported.length
                                    : 'Comparar com Excel'
                            }}
                        </AppButton>
                    </div>
                    <p
                        v-if="listing.error"
                        role="alert"
                        class="rounded-lg bg-[var(--ui-well)] p-4 text-sm"
                    >
                        {{ listing.error }} A comparação não está concluída.
                    </p>
                    <template v-if="!listing.error || listing.rows.length">
                        <div
                            aria-live="polite"
                            role="group"
                            aria-label="Resumo da consulta"
                            class="inbox-totals"
                        >
                            <button
                                v-for="stat in stats"
                                :key="stat.label"
                                type="button"
                                :disabled="!stat.filter"
                                :aria-pressed="
                                    stat.filter
                                        ? filter === stat.filter
                                        : undefined
                                "
                                class="focus-ring"
                                @click="
                                    stat.filter &&
                                    (filter =
                                        stat.filter === filter
                                            ? 'all'
                                            : stat.filter)
                                "
                            >
                                <span>{{ stat.label }}</span>
                                <strong>{{ stat.count }}</strong>
                            </button>
                        </div>
                        <p
                            v-if="listing.more"
                            class="text-sm text-[var(--ui-ink-2)]"
                        >
                            {{ listing.rows.length }} de
                            {{ listing.total }} documentos consultados. Os
                            indicadores mostram os resultados disponíveis.
                        </p>
                        <p
                            v-if="listing.rows.some((row) => row.summary)"
                            role="status"
                            class="text-sm"
                        >
                            A AGT devolveu dados parciais. O traço indica um
                            campo em falta. Confira estes documentos no
                            <a
                                class="font-semibold underline"
                                href="https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consulta"
                                target="_blank"
                                rel="noopener noreferrer"
                                >Portal do Contribuinte</a
                            >. Sem o NIF do fornecedor, a lista não permite
                            identificar compras em falta.
                        </p>
                        <p v-if="issued && !book" role="alert">
                            Há mais de 5 000 documentos locais. Reduza o período
                            para comparar.
                        </p>
                        <section
                            v-if="!issued && comparingPurchases"
                            id="compare-purchases"
                            class="rounded-xl bg-[var(--ui-head)] p-5"
                        >
                            <h3 class="text-sm font-semibold">
                                Comparar com uma lista do Excel
                            </h3>
                            <div class="mt-3 space-y-3 text-sm/6">
                                <p>
                                    Copie do Excel até 5 000 linhas do mesmo
                                    período, sem cabeçalho. Separe as colunas
                                    por tabulações ou ponto e vírgula. Use o NIF
                                    do fornecedor, número completo, data, total
                                    sem separador de milhares e moeda (por
                                    defeito AOA). Estes dados ficam no
                                    navegador.
                                </p>
                                <label class="block font-medium"
                                    >Registo de compras<textarea
                                        v-model="pasted"
                                        autocomplete="off"
                                        spellcheck="false"
                                        :placeholder="
                                            '5000000000;FT EXEMPLO/1;' +
                                            start +
                                            ';11400,00;AOA'
                                        "
                                        class="mt-2 block form-input w-full"
                                        rows="3"
                                        maxlength="700000"
                                    />
                                </label>
                                <p v-if="warning" role="alert">{{ warning }}</p>
                                <div class="flex flex-wrap gap-2">
                                    <AppButton
                                        variant="ink"
                                        @click="comparePurchases"
                                        >Comparar compras</AppButton
                                    ><AppButton
                                        @click="
                                            imported = null;
                                            pasted = '';
                                            warning = '';
                                            filter = 'all';
                                        "
                                        >Limpar compras</AppButton
                                    >
                                </div>
                            </div>
                        </section>
                        <div
                            v-if="listing.more"
                            class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[var(--ui-well)] p-4 text-sm"
                        >
                            <p>
                                Comparação parcial. Consulte as restantes
                                páginas antes de identificar ausências na AGT.
                            </p>
                            <DeviceApproval
                                :key="active + listing.next"
                                purpose="inbox"
                                :expected-nif="nif"
                                :context="{
                                    company,
                                    direction: active,
                                    start,
                                    end,
                                    page: listing.next,
                                }"
                                @inbox="receive"
                            />
                        </div>
                        <div
                            v-if="outcome"
                            ref="receiptNotice"
                            tabindex="-1"
                            role="status"
                            class="flex scroll-mt-6 items-center gap-2.5 rounded-xl bg-[var(--ui-positive-wash)] px-4 py-2.5 text-sm font-medium text-[var(--ui-positive)] focus-ring max-sm:flex-wrap"
                        >
                            <div
                                class="flex min-w-0 flex-1 items-start gap-2 max-sm:basis-full"
                            >
                                <CircleCheck
                                    class="mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <div class="min-w-0">
                                    <p>{{ outcome }}</p>
                                    <p
                                        v-if="newSuppliers.length"
                                        class="mt-1 text-[0.8125rem] font-normal text-[var(--ui-ink-2)]"
                                    >
                                        <template
                                            v-if="newSuppliers.length === 1"
                                        >
                                            Novo fornecedor ·
                                            <Link
                                                class="rounded font-semibold wrap-anywhere text-[var(--ui-ink)] underline underline-offset-2 focus-ring"
                                                :href="
                                                    expenses.url({
                                                        query: {
                                                            supplier:
                                                                newSuppliers[0]
                                                                    .id,
                                                        },
                                                    })
                                                "
                                                >{{
                                                    newSuppliers[0].label
                                                }}</Link
                                            >
                                        </template>
                                        <Link
                                            v-else
                                            class="rounded font-semibold text-[var(--ui-ink)] underline underline-offset-2 focus-ring"
                                            :href="suppliers.url()"
                                            >{{ newSuppliers.length }} novos
                                            fornecedores</Link
                                        >
                                    </p>
                                </div>
                            </div>
                            <AppButton
                                v-if="receiptIds.length === 1"
                                size="sm"
                                class="ms-auto"
                                :href="expenseItems.url(receiptIds[0])"
                            >
                                Rever artigos
                            </AppButton>
                            <AppButton
                                variant="quiet"
                                size="sm"
                                :class="{ 'ms-auto': receiptIds.length !== 1 }"
                                :href="receiptUrl"
                                >{{
                                    receiptIds.length === 1
                                        ? 'Ver despesa'
                                        : 'Ver ' +
                                          receiptIds.length +
                                          ' despesas'
                                }}
                                <ArrowUpRight class="size-4" aria-hidden="true"
                            /></AppButton>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <SearchField
                                v-model="search"
                                :placeholder="
                                    issued
                                        ? 'Documento ou NIF'
                                        : 'Nome, NIF ou n.º'
                                "
                                :label="'Pesquisar por ' + searchLabel"
                                class="max-md:flex-1 max-md:basis-40"
                            />
                            <AppButton
                                class="relative size-10 px-0 sm:hidden pointer-coarse:size-11"
                                aria-label="Filtros"
                                :aria-expanded="mobileFilters"
                                aria-controls="results-filter"
                                @click="mobileFilters = !mobileFilters"
                            >
                                <ListFilter class="size-4" aria-hidden="true" />
                                <span
                                    v-if="filter !== 'all'"
                                    class="absolute end-1 top-1 size-2 rounded-full bg-accent-400"
                                    aria-hidden="true"
                                />
                            </AppButton>
                            <SelectInput
                                id="results-filter"
                                size="sm"
                                :class="{ 'max-sm:hidden': !mobileFilters }"
                                v-model="filter"
                                :options="filterOptions"
                                class="w-full min-w-0 sm:w-56"
                                aria-label="Filtrar resultados"
                            />
                            <div
                                class="flex flex-wrap items-center gap-2 empty:hidden md:ms-auto"
                            >
                                <AppButton
                                    v-if="
                                        selectable.length > 1 ||
                                        (selectable.length && checked.length)
                                    "
                                    :disabled="!capacity"
                                    size="sm"
                                    variant="quiet"
                                    class="max-sm:size-10 max-sm:px-0 max-sm:shadow-[var(--ui-control-shadow)] max-sm:pointer-coarse:size-11"
                                    :title="selectionLabel"
                                    :aria-label="selectionLabel"
                                    :aria-pressed="allSelected"
                                    @click="toggleAll"
                                >
                                    <ListChecks
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    <span class="max-sm:hidden">{{
                                        selectionLabel
                                    }}</span>
                                </AppButton>
                            </div>
                        </div>
                        <div
                            class="@container divide-y divide-[var(--ui-hairline)] border-b border-[var(--ui-hairline)] max-sm:border-t"
                        >
                            <div
                                v-if="visible.length"
                                class="hidden grid-cols-[minmax(0,1.35fr)_minmax(0,0.82fr)_minmax(7rem,0.76fr)_8.75rem_2rem] items-center gap-4 px-2 py-2.5 text-[0.78125rem] font-medium text-[var(--ui-ink-3)] @3xl:grid"
                            >
                                <span
                                    :class="{
                                        'ps-[1.875rem]': selectable.length,
                                    }"
                                    >{{
                                        issued ? 'Documento' : 'Fornecedor'
                                    }}</span
                                >
                                <span>{{
                                    issued ? 'Confirmação' : 'Documento'
                                }}</span>
                                <span class="text-end">Total</span>
                                <span class="text-end">{{
                                    issued ? 'Comparação' : 'Despesa'
                                }}</span>
                            </div>
                            <p
                                v-if="!visible.length"
                                class="py-9 text-center text-sm text-[var(--ui-ink-2)]"
                            >
                                {{
                                    matches.length
                                        ? 'Nenhum resultado para este filtro.'
                                        : 'Sem documentos no período consultado.'
                                }}
                            </p>
                            <InboxDocument
                                v-for="item in visible"
                                :key="active + '|' + item.key"
                                v-model:selected="selected"
                                :item="item"
                                :company="company"
                                @lookup="inspect"
                                @saved="saved"
                                :issued="issued"
                                :comparing="!!book"
                                :can-select="!!selectable.length"
                                :limit-reached="checked.length >= 10"
                                :failed="!!listing.error"
                                :outcome="outcome"
                                @reset="clearReceipt"
                                @review="review([$event])"
                            />
                        </div>
                        <p class="text-xs/5 text-[var(--ui-ink-2)]">
                            A comparação verifica os dados disponíveis no
                            período seleccionado. O estado do comprador é
                            independente da validação fiscal. Para acompanhar
                            uma submissão, use o Monitor AGT.
                        </p>
                        <SelectionTray
                            v-if="checked.length"
                            label="Despesas seleccionadas"
                            clear-label="Limpar selecção"
                            @clear="selected = []"
                        >
                            <template #summary>
                                <button
                                    v-if="hiddenRows.length"
                                    type="button"
                                    class="block rounded text-start text-xs font-medium text-[var(--ui-gold-ink)] underline underline-offset-2 focus-ring"
                                    title="Mostrar todas as facturas"
                                    @click="showAllReceipts"
                                >
                                    {{ hiddenRows.length }} fora do filtro<span
                                        class="sr-only"
                                        >. Mostrar todas as facturas</span
                                    >
                                </button>
                                <span
                                    v-else-if="checked.length === 10"
                                    class="block text-xs font-medium text-[var(--ui-ink-2)]"
                                    >Limite de 10</span
                                >
                                <span
                                    v-else
                                    class="block text-left text-xs text-[var(--ui-ink-3)]"
                                    >{{ checked.length }}
                                    {{
                                        checked.length === 1
                                            ? 'factura'
                                            : 'facturas'
                                    }}<span class="max-sm:sr-only">{{
                                        checked.length === 1
                                            ? ' seleccionada'
                                            : ' seleccionadas'
                                    }}</span></span
                                >
                                <span
                                    class="block text-sm font-semibold tracking-[-0.015em] wrap-anywhere tabular-nums"
                                    >{{ selectedAmount }}</span
                                >
                            </template>
                            <AppButton
                                variant="ink"
                                class="shrink-0 max-sm:px-3!"
                                :aria-label="
                                    'Rever selecção · ' + checked.length
                                "
                                @click="review(checked)"
                            >
                                <ArrowDownToLine
                                    class="size-4 max-[399px]:hidden"
                                    aria-hidden="true"
                                />
                                <span
                                    >Rever<span class="max-sm:sr-only">
                                        selecção</span
                                    >
                                    · {{ checked.length }}</span
                                >
                            </AppButton>
                        </SelectionTray>
                    </template>
                </template>
            </template>
        </div>
        <ExpenseReview
            :rows="toReview"
            :hidden-count="hiddenInReview"
            @exclude="excludeFromReview"
            :categories="categories ?? []"
            @close="toReview = []"
            @imported="importedExpenses"
            @refresh="reopenQuery"
            @after-leave="revealImport"
        />
    </AppLayout>
</template>

<style scoped>
.inbox-totals {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    column-gap: clamp(1rem, 3vw, 2.5rem);
    border-block-end: 1px solid var(--ui-hairline);
}
.inbox-totals button {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 0.25rem 0.5rem;
    min-inline-size: 0;
    min-block-size: 2.75rem;
    padding-block: 0.5rem 0.75rem;
    font-size: 0.84375rem;
    text-align: start;
    color: var(--ui-ink-2);
    font-weight: 500;
    border-block-end: 2px solid transparent;
    margin-block-end: -1px;
}
.inbox-totals button:disabled {
    cursor: default;
}
.inbox-totals button[aria-pressed='true'] {
    color: var(--ui-ink);
    border-block-end-color: currentColor;
}
.inbox-totals strong {
    color: var(--ui-ink);
    font-size: 1.375rem;
    font-weight: 600;
    letter-spacing: -0.035em;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}
@media (hover: hover) {
    .inbox-totals button[aria-pressed='false']:hover {
        color: var(--ui-ink);
        border-block-end-color: var(--ui-line-strong);
    }
}
@media (width < 40rem) {
    .inbox-totals {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        margin-block-start: -0.25rem;
    }
    .inbox-totals button {
        padding-block: 0.5rem;
        font-size: 0.8125rem;
    }
    .inbox-totals strong {
        font-size: 1.125rem;
    }
}
</style>
