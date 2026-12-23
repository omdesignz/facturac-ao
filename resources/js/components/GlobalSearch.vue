<script setup lang="ts">
import {
    Combobox,
    ComboboxInput,
    ComboboxOption,
    ComboboxOptions,
    Dialog,
    DialogPanel,
    TransitionChild,
    TransitionRoot,
} from '@headlessui/vue';
import { router, useHttp } from '@inertiajs/vue3';
import {
    CornerDownLeft,
    FilePlus2,
    FileSignature,
    FileText,
    LoaderCircle,
    Keyboard,
    Search,
    Truck,
    UserRound,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Component } from 'vue';
import { statusTone } from '@/lib/document-status';
import type { StatusTone } from '@/lib/document-status';
import { restoreDialogFocus } from '@/lib/focus';
import {
    detectApplePlatform,
    isDialogOpen,
    isTypingInFormField,
    keyCap,
    shortcutsSheetOpen,
} from '@/lib/keyboard';
import { useCanPrepareDocuments, useNavigation } from '@/lib/navigation';
import { paletteActions } from '@/lib/palette-actions';
import { search } from '@/routes';
import { show as showCustomer } from '@/routes/customers';
import { index as documentsIndex } from '@/routes/documents';
import { create as createInvoice } from '@/routes/invoices';
import { create as createQuote } from '@/routes/quotes';
import { create as createTransportDocument } from '@/routes/transport-documents';

interface DocumentHit {
    public_id: string;
    document_no: string | null;
    document_type_label: string;
    document_date: string;
    customer_name: string | null;
    gross_total_minor: number;
    currency_code: string;
    workflow_status: string;
    workflow_label: string;
}

interface CustomerHit {
    public_id: string;
    name: string;
    tax_identification_number: string | null;
    is_active: boolean;
}

interface SearchResponse {
    documents: DocumentHit[];
    customers: CustomerHit[];
}

/** One row in the palette, whatever it points at. */
interface Result {
    key: string;
    label: string;
    hint: string;
    /** Where choosing it goes; `run` takes its place for an action on the page. */
    href?: string;
    run?: () => void;
    icon: Component;
    /** Documents and customers get two lines; everything else gets one. */
    detail?: boolean;
    /** The app's one primary create action, set apart with a gold mark. */
    primary?: boolean;
    /** Extra words the query may match that are not shown. */
    keywords?: string;
    amount?: { figure: string; currency: string };
    status?: { label: string; tone: StatusTone };
}

interface ResultGroup {
    name: string;
    results: Result[];
}

/**
 * How the way in looks: the field in the phone's top bar, a field across the
 * desktop sidebar, or an icon on its compact rail. The palette is the same.
 */
const props = withDefaults(
    defineProps<{ trigger?: 'bar' | 'sidebar' | 'rail' }>(),
    { trigger: 'bar' },
);

const MIN_QUERY_LENGTH = 2;
const DEBOUNCE_MS = 160;

const { groups: navigationGroups } = useNavigation();

const open = ref(false);
const query = ref('');
const documents = ref<DocumentHit[]>([]);
const customers = ref<CustomerHit[]>([]);
/** The query the current server results answer, so stale hits never show. */
const answeredQuery = ref('');
const isApplePlatform = ref(false);

const http = useHttp<{ q: string }, SearchResponse>({ q: '' });

const trimmedQuery = computed(() => query.value.trim());
const isSearching = computed(
    () =>
        trimmedQuery.value.length >= MIN_QUERY_LENGTH &&
        (http.processing || answeredQuery.value !== trimmedQuery.value),
);

const shortcutKeys = computed(() =>
    isApplePlatform.value ? ['⌘', 'K'] : ['Ctrl', 'K'],
);

/** Viewers can look but not prepare, so they are not offered shortcuts to. */
const canPrepareDocuments = useCanPrepareDocuments();

/** Accent- and case-blind, so "facturacao" finds "Facturação". */
function normalise(value: string): string {
    return value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}

function formatAmount(
    minor: number,
    currencyCode: string,
): { figure: string; currency: string } {
    return {
        figure: new Intl.NumberFormat('pt-AO', {
            maximumFractionDigits: 2,
        }).format(minor / 100),
        currency: currencyCode === 'AOA' ? 'Kz' : currencyCode,
    };
}

/** In a list of hits a status is a word in its colour, never a chip per row. */
const statusInk: Partial<Record<StatusTone, string>> = {
    danger: 'text-[var(--ui-critical)]',
    warning: 'text-[var(--ui-warning)]',
    contingency: 'text-[var(--ui-warning)]',
};

/** Only a document that needs a hand says so; the rest are found by who and how much. */
function statusToShow(document: DocumentHit): Result['status'] {
    const tone = statusTone(document.workflow_status);

    return ['danger', 'warning', 'draft', 'contingency'].includes(tone)
        ? { label: document.workflow_label, tone }
        : undefined;
}

function shortDate(isoDate: string): string {
    return new Intl.DateTimeFormat('pt-AO', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }).format(new Date(`${isoDate}T00:00:00`));
}

const actions = computed<Result[]>(() =>
    canPrepareDocuments.value
        ? [
              {
                  key: 'action:invoice',
                  label: 'Nova factura',
                  hint: 'Preparar um rascunho',
                  href: createInvoice.url(),
                  icon: FilePlus2,
                  primary: true,
              },
              {
                  key: 'action:quote',
                  label: 'Novo orçamento',
                  hint: 'Proposta sem valor fiscal',
                  href: createQuote.url(),
                  icon: FileSignature,
              },
              {
                  key: 'action:transport',
                  label: 'Nova guia de transporte',
                  hint: 'Mercadoria em circulação',
                  href: createTransportDocument.url(),
                  icon: Truck,
              },
          ]
        : [],
);

const pages = computed<Result[]>(() =>
    navigationGroups.value.flatMap((group) =>
        group.items.map((item) => ({
            key: `page:${item.href}`,
            label: item.name,
            hint: '',
            keywords: `Página ${group.name}`,
            href: item.href,
            icon: item.icon,
        })),
    ),
);

/** What the page has open comes first: it is why the palette was opened. */
const pageActions = computed<Result[]>(() =>
    paletteActions.value.map((action) => ({
        key: `here:${action.key}`,
        label: action.label,
        hint: action.hint ?? '',
        icon: action.icon,
        run: action.run,
    })),
);

/** A touch screen has no keys to learn. */
const hasKeyboard = ref(false);

const shortcutsEntry: Result = {
    key: 'help:shortcuts',
    label: 'Atalhos de teclado',
    hint: '?',
    icon: Keyboard,
    run: () => {
        shortcutsSheetOpen.value = true;
    },
};

function matchesQuery(result: Result): boolean {
    const needle = normalise(trimmedQuery.value);

    return (
        normalise(result.label).includes(needle) ||
        normalise(result.hint).includes(needle) ||
        normalise(result.keywords ?? '').includes(needle)
    );
}

const resultGroups = computed<ResultGroup[]>(() => {
    if (trimmedQuery.value === '') {
        return [
            { name: 'Nesta página', results: pageActions.value },
            { name: 'Criar', results: actions.value },
            { name: 'Ir para', results: pages.value.slice(0, 8) },
            {
                name: 'Ajuda',
                results: hasKeyboard.value ? [shortcutsEntry] : [],
            },
        ].filter((group) => group.results.length > 0);
    }

    // Hits from the previous term stay until the newer answer lands (the list
    // is dimmed meanwhile) so the palette does not blank on every keystroke.
    const showServerHits = trimmedQuery.value.length >= MIN_QUERY_LENGTH;

    const documentResults: Result[] = showServerHits
        ? documents.value.map((document) => ({
              key: `document:${document.public_id}`,
              label: document.document_no ?? 'Rascunho sem número',
              hint: [
                  document.customer_name ?? 'Consumidor final',
                  shortDate(document.document_date),
              ].join(' · '),
              href: documentsIndex.url({
                  query: { documento: document.public_id },
              }),
              icon: FileText,
              detail: true,
              amount: formatAmount(
                  document.gross_total_minor,
                  document.currency_code,
              ),
              status: statusToShow(document),
          }))
        : [];

    const customerResults: Result[] = showServerHits
        ? customers.value.map((customer) => ({
              key: `customer:${customer.public_id}`,
              label: customer.name,
              hint: [
                  customer.tax_identification_number
                      ? `NIF ${customer.tax_identification_number}`
                      : 'Sem NIF',
                  customer.is_active ? null : 'inactivo',
              ]
                  .filter(Boolean)
                  .join(' · '),
              href: showCustomer.url(customer.public_id),
              icon: UserRound,
              detail: true,
          }))
        : [];

    const everywhere: Result[] =
        trimmedQuery.value.length >= MIN_QUERY_LENGTH
            ? [
                  {
                      key: 'search:documents',
                      label: `Procurar «${trimmedQuery.value}» em todos os documentos`,
                      hint: 'Abre o registo com este filtro',
                      href: documentsIndex.url({
                          query: { q: trimmedQuery.value },
                      }),
                      icon: Search,
                  },
              ]
            : [];

    return [
        {
            name: 'Nesta página',
            results: pageActions.value.filter(matchesQuery),
        },
        { name: 'Documentos', results: documentResults },
        { name: 'Clientes', results: customerResults },
        {
            name: 'Páginas',
            results: pages.value.filter(matchesQuery).slice(0, 5),
        },
        { name: 'Criar', results: actions.value.filter(matchesQuery) },
        {
            name: 'Ajuda',
            results: hasKeyboard.value
                ? [shortcutsEntry].filter(matchesQuery)
                : [],
        },
        { name: 'Mais', results: everywhere },
    ].filter((group) => group.results.length > 0);
});

/** Results from an earlier term are on screen while a newer one is looked up. */
const isShowingStaleHits = computed(
    () =>
        isSearching.value &&
        documents.value.length + customers.value.length > 0,
);

const resultCount = computed(() =>
    resultGroups.value.reduce(
        (total, group) => total + group.results.length,
        0,
    ),
);

/** Spoken, not shown: what the list is doing, since it changes silently. */
const statusMessage = computed(() => {
    if (trimmedQuery.value.length < MIN_QUERY_LENGTH) {
        return '';
    }

    if (isSearching.value) {
        return 'A procurar…';
    }

    if (resultCount.value === 0) {
        return 'Nenhum resultado';
    }

    return resultCount.value === 1
        ? '1 resultado'
        : `${resultCount.value} resultados`;
});

const hasOnlyFallback = computed(
    () =>
        !isSearching.value &&
        resultGroups.value.length === 1 &&
        resultGroups.value[0]?.name === 'Mais',
);

let debounceTimer: ReturnType<typeof setTimeout> | undefined;
let paletteOrigin: HTMLElement | null = null;
let choiceRequested = false;

/** A command activates on Enter or a result press, never on blur or Tab. */
function requestChoice(): void {
    choiceRequested = true;
    setTimeout(() => {
        choiceRequested = false;
    }, 0);
}

watch(
    open,
    (isOpen) => {
        if (isOpen && typeof document !== 'undefined') {
            paletteOrigin =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
        }
    },
    { flush: 'sync' },
);

async function runSearch(term: string): Promise<void> {
    http.cancel();
    http.q = term;

    try {
        const response = await http.get(search.url());

        if (term !== trimmedQuery.value) {
            return;
        }

        documents.value = response.documents;
        customers.value = response.customers;
        answeredQuery.value = term;
    } catch {
        // A cancelled or failed lookup leaves the local results in place.
        if (term === trimmedQuery.value) {
            documents.value = [];
            customers.value = [];
            answeredQuery.value = term;
        }
    }
}

watch(trimmedQuery, (term) => {
    clearTimeout(debounceTimer);

    if (term.length < MIN_QUERY_LENGTH) {
        http.cancel();
        documents.value = [];
        customers.value = [];
        answeredQuery.value = term;

        return;
    }

    debounceTimer = setTimeout(() => void runSearch(term), DEBOUNCE_MS);
});

function openPalette(): void {
    open.value = true;
}

function closePalette(): void {
    open.value = false;
}

function resetPalette(): void {
    clearTimeout(debounceTimer);
    http.cancel();
    query.value = '';
    documents.value = [];
    customers.value = [];
    answeredQuery.value = '';
    const origin = paletteOrigin;
    paletteOrigin = null;
    void restoreDialogFocus(origin);
}

function choose(result: Result | null): void {
    if (result === null || !open.value || !choiceRequested) {
        return;
    }

    closePalette();

    if (result.run) {
        result.run();
    } else if (result.href) {
        router.visit(result.href);
    }
}

function handleGlobalKeydown(event: KeyboardEvent): void {
    const modifier = isApplePlatform.value ? event.metaKey : event.ctrlKey;

    if ((event.key === 'k' || event.key === 'K') && modifier && !event.altKey) {
        if (!open.value && isDialogOpen()) {
            return;
        }

        event.preventDefault();
        open.value = !open.value;

        return;
    }

    // "/" is the web's other search key, but never while someone is typing.
    if (
        event.key === '/' &&
        !open.value &&
        !isTypingInFormField(event.target) &&
        !isDialogOpen()
    ) {
        event.preventDefault();
        openPalette();
    }
}

onMounted(() => {
    isApplePlatform.value = detectApplePlatform();
    hasKeyboard.value = window.matchMedia('(pointer: fine)').matches;
    window.addEventListener('keydown', handleGlobalKeydown);
});

onBeforeUnmount(() => {
    clearTimeout(debounceTimer);
    window.removeEventListener('keydown', handleGlobalKeydown);
});
</script>

<template>
    <div
        :class="
            props.trigger === 'bar'
                ? 'flex min-w-0 flex-1 items-center max-xl:justify-end'
                : 'flex shrink-0'
        "
    >
        <button
            v-if="props.trigger === 'sidebar'"
            type="button"
            class="flex h-8 w-full items-center gap-2 rounded-lg bg-[var(--surface-raised)] ps-2.5 pe-2 text-start text-[0.8125rem] font-medium text-[var(--ui-ink-3)] shadow-[var(--ui-control-shadow)] focus-ring transition-colors hover:text-[var(--ui-ink)]"
            aria-haspopup="dialog"
            :aria-keyshortcuts="isApplePlatform ? 'Meta+K' : 'Control+K'"
            @click="openPalette"
        >
            <Search
                class="size-[0.9375rem] shrink-0"
                :stroke-width="1.9"
                aria-hidden="true"
            />
            <span class="min-w-0 flex-1 truncate">Procurar</span>
            <kbd
                class="font-sans text-[0.6875rem] font-medium text-[var(--ui-ink-3)]"
                aria-hidden="true"
                >{{ shortcutKeys.join('') }}</kbd
            >
        </button>
        <button
            v-else-if="props.trigger === 'rail'"
            type="button"
            class="group/item relative grid size-9 place-items-center rounded-lg bg-[var(--surface-raised)] text-[var(--ui-ink-3)] shadow-[var(--ui-control-shadow)] focus-ring transition-colors hover:text-[var(--ui-ink)]"
            aria-haspopup="dialog"
            :aria-keyshortcuts="isApplePlatform ? 'Meta+K' : 'Control+K'"
            @click="openPalette"
        >
            <Search
                class="size-[1.0625rem]"
                :stroke-width="1.8"
                aria-hidden="true"
            />
            <span class="sr-only">Procurar</span>
            <span
                class="pointer-events-none absolute start-full top-1/2 z-50 ms-3 flex -translate-y-1/2 items-center gap-2 rounded-md bg-[var(--surface-raised)] px-2.5 py-1.5 text-xs font-medium whitespace-nowrap text-[var(--ui-ink)] opacity-0 shadow-[var(--ui-pop-shadow)] transition-opacity duration-100 group-hover/item:opacity-100 group-hover/item:delay-150 group-focus-visible/item:opacity-100 dark:bg-[#1a1a1e]"
                aria-hidden="true"
                >Procurar<span class="text-[var(--ui-ink-3)]">{{
                    shortcutKeys.join('')
                }}</span></span
            >
        </button>
        <button
            v-else
            type="button"
            class="group flex h-10 w-full max-w-md min-w-0 items-center gap-3 rounded-lg bg-[var(--surface-raised)] ps-3.5 pe-2 text-left text-sm text-[var(--ui-ink-3)] shadow-[var(--ui-control-shadow)] focus-ring transition hover:bg-[var(--ui-well)] hover:text-[var(--ui-ink-2)] max-xl:size-10 max-xl:w-10 max-xl:shrink-0 max-xl:justify-center max-xl:bg-transparent max-xl:px-0 max-xl:shadow-none xl:min-w-44 dark:bg-white/[0.06]"
            aria-haspopup="dialog"
            :aria-keyshortcuts="isApplePlatform ? 'Meta+K' : 'Control+K'"
            @click="openPalette"
        >
            <Search class="size-4 shrink-0" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate max-xl:sr-only">
                Procurar…
            </span>
            <span
                class="hidden shrink-0 items-center gap-1 xl:flex"
                aria-hidden="true"
            >
                <kbd
                    v-for="key in shortcutKeys"
                    :key="key"
                    class="grid h-5 min-w-5 place-items-center rounded-md bg-[var(--surface-raised)] px-1.5 font-sans text-xs leading-none font-medium text-[var(--ui-ink-3)] shadow-[0_0_0_1px_rgb(23_23_22/0.08)] dark:shadow-none"
                    >{{ key }}</kbd
                >
            </span>
        </button>

        <TransitionRoot as="template" :show="open" @after-leave="resetPalette">
            <Dialog
                class="relative z-50"
                aria-label="Pesquisa"
                @close="closePalette"
            >
                <!-- No enter or leave animation: the palette answers a keystroke
                     and should be there before the eye has moved. -->
                <TransitionChild as="template">
                    <div class="fixed inset-0 dialog-scrim" />
                </TransitionChild>

                <div
                    class="fixed inset-0 z-50 overflow-y-auto p-3 pt-[max(0.75rem,env(safe-area-inset-top))] sm:p-6 sm:pt-[12dvh]"
                >
                    <TransitionChild as="template">
                        <DialogPanel
                            class="mx-auto w-full max-w-[40rem] overflow-clip dialog-panel"
                        >
                            <Combobox
                                :model-value="null"
                                nullable
                                @update:model-value="choose"
                            >
                                <div
                                    class="flex items-center gap-2 border-b border-[var(--ui-line)] pe-3"
                                >
                                    <div
                                        class="flex h-13 min-w-0 flex-1 items-center gap-3 ps-5 max-sm:h-14"
                                    >
                                        <Search
                                            class="size-4.5 shrink-0 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <ComboboxInput
                                            :display-value="() => query"
                                            @keydown.enter.capture="
                                                requestChoice
                                            "
                                            class="h-full min-w-0 flex-1 bg-transparent text-[0.9375rem] text-[var(--ui-ink)] outline-hidden placeholder:text-[var(--ui-ink-3)]"
                                            placeholder="Número, cliente, NIF ou página…"
                                            autocomplete="off"
                                            spellcheck="false"
                                            aria-label="Pesquisar"
                                            @keydown.esc.capture.prevent.stop="
                                                closePalette
                                            "
                                            @change="
                                                query = $event.target.value
                                            "
                                        />
                                        <LoaderCircle
                                            v-if="isSearching"
                                            class="size-4 shrink-0 animate-spin-delayed text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <kbd :class="[keyCap, 'hidden sm:grid']"
                                            >esc</kbd
                                        >
                                    </div>
                                    <button
                                        type="button"
                                        class="tap-target shrink-0 rounded-full px-2 py-1 text-sm font-medium text-[var(--ui-ink-3)] focus-ring hover:text-[var(--ui-ink)] sm:hidden"
                                        @click="closePalette"
                                    >
                                        Cancelar
                                    </button>
                                </div>

                                <p class="sr-only" role="status">
                                    {{ statusMessage }}
                                </p>

                                <ComboboxOptions
                                    @mousedown.capture="requestChoice"
                                    static
                                    class="max-h-[min(28rem,45dvh)] scroll-py-2 overflow-y-auto overscroll-contain p-2 sm:max-h-[min(28rem,65dvh)]"
                                    :class="
                                        isShowingStaleHits ? 'opacity-60' : ''
                                    "
                                >
                                    <li
                                        v-if="hasOnlyFallback"
                                        role="presentation"
                                        class="px-3 py-4"
                                    >
                                        <p
                                            class="text-sm font-medium text-[var(--ui-ink)]"
                                        >
                                            Nada com «{{ trimmedQuery }}»
                                        </p>
                                        <p
                                            class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                        >
                                            Procura-se pelo número do documento,
                                            pelo nome ou NIF do cliente e pelos
                                            nomes das páginas.
                                        </p>
                                    </li>
                                    <li
                                        v-for="(group, index) in resultGroups"
                                        :key="group.name"
                                        role="presentation"
                                        :class="index > 0 ? 'mt-3' : ''"
                                    >
                                        <ul
                                            role="group"
                                            :aria-labelledby="
                                                hasOnlyFallback
                                                    ? undefined
                                                    : `palette-group-${index}`
                                            "
                                        >
                                            <li
                                                v-if="!hasOnlyFallback"
                                                :id="`palette-group-${index}`"
                                                role="presentation"
                                                class="ps-3 pe-3 pb-1.5 eyebrow text-[var(--ui-ink-3)]"
                                                :class="
                                                    index === 0 ? 'pt-1.5' : ''
                                                "
                                            >
                                                {{ group.name }}
                                            </li>
                                            <ComboboxOption
                                                v-for="result in group.results"
                                                :key="result.key"
                                                v-slot="{ active }"
                                                :value="result"
                                                as="template"
                                            >
                                                <li
                                                    class="flex cursor-pointer items-center gap-3 px-3 select-none"
                                                    :class="[
                                                        result.detail
                                                            ? 'rounded-lg py-2'
                                                            : 'min-h-9 rounded-lg py-1 pointer-coarse:min-h-11',
                                                        active
                                                            ? 'bg-[var(--ui-wash)] dark:bg-white/[0.07]'
                                                            : '',
                                                    ]"
                                                >
                                                    <span
                                                        class="grid size-7 shrink-0 place-items-center"
                                                        :class="
                                                            result.primary
                                                                ? 'text-[var(--ui-gold-ink)]'
                                                                : active
                                                                  ? 'text-[var(--ui-ink)]'
                                                                  : 'text-[var(--ui-ink-3)]'
                                                        "
                                                    >
                                                        <component
                                                            :is="result.icon"
                                                            class="size-4 shrink-0"
                                                            aria-hidden="true"
                                                        />
                                                    </span>

                                                    <span
                                                        v-if="result.detail"
                                                        class="min-w-0 flex-1"
                                                    >
                                                        <span
                                                            class="block truncate numeric text-sm font-medium text-[var(--ui-ink)]"
                                                            >{{
                                                                result.label
                                                            }}</span
                                                        >
                                                        <span
                                                            class="mt-0.5 block truncate text-xs text-[var(--ui-ink-3)]"
                                                            >{{
                                                                result.hint
                                                            }}</span
                                                        ><span
                                                            v-if="result.status"
                                                            class="mt-0.5 block truncate text-xs sm:hidden"
                                                            :class="
                                                                statusInk[
                                                                    result
                                                                        .status
                                                                        .tone
                                                                ] ??
                                                                'text-[var(--ui-ink-3)]'
                                                            "
                                                            >{{
                                                                result.status
                                                                    .label
                                                            }}</span
                                                        >
                                                    </span>
                                                    <template v-else>
                                                        <span
                                                            class="min-w-0 flex-1 truncate text-sm font-medium text-[var(--ui-ink)]"
                                                            >{{
                                                                result.label
                                                            }}</span
                                                        >
                                                        <span
                                                            v-if="result.hint"
                                                            class="ms-auto hidden shrink-0 ps-3 text-xs text-[var(--ui-ink-3)] sm:block"
                                                            >{{
                                                                result.hint
                                                            }}</span
                                                        >
                                                    </template>

                                                    <span
                                                        v-if="result.amount"
                                                        class="shrink-0 text-end"
                                                        ><span class="block">
                                                            <span
                                                                class="numeric text-sm text-[var(--ui-ink)]"
                                                                >{{
                                                                    result
                                                                        .amount
                                                                        .figure
                                                                }}</span
                                                            ><span
                                                                class="ms-1 text-xs text-[var(--ui-ink-3)]"
                                                                >{{
                                                                    result
                                                                        .amount
                                                                        .currency
                                                                }}</span
                                                            ></span
                                                        >
                                                        <span
                                                            v-if="result.status"
                                                            class="mt-0.5 block text-xs max-sm:hidden"
                                                            :class="
                                                                statusInk[
                                                                    result
                                                                        .status
                                                                        .tone
                                                                ] ??
                                                                'text-[var(--ui-ink-3)]'
                                                            "
                                                            >{{
                                                                result.status
                                                                    .label
                                                            }}</span
                                                        ></span
                                                    >
                                                    <kbd
                                                        v-else
                                                        :class="[
                                                            keyCap,
                                                            'hidden shrink-0 sm:grid',
                                                            active
                                                                ? ''
                                                                : 'invisible',
                                                        ]"
                                                        aria-hidden="true"
                                                        ><CornerDownLeft
                                                            class="size-3"
                                                    /></kbd>
                                                </li>
                                            </ComboboxOption>
                                        </ul>
                                    </li>
                                </ComboboxOptions>

                                <div
                                    class="hidden items-center gap-5 border-t border-[var(--ui-line)] px-4 py-2.5 text-xs text-[var(--ui-ink-3)] sm:flex"
                                >
                                    <span class="flex items-center gap-1.5">
                                        <kbd :class="keyCap">↑</kbd>
                                        <kbd :class="keyCap">↓</kbd>
                                        navegar
                                    </span>
                                    <span class="flex items-center gap-1.5">
                                        <kbd :class="keyCap"
                                            ><CornerDownLeft
                                                class="size-3"
                                                aria-hidden="true"
                                        /></kbd>
                                        abrir
                                    </span>
                                    <span class="ms-auto"
                                        >Só procura na empresa em que está a
                                        trabalhar.</span
                                    >
                                </div>
                            </Combobox>
                        </DialogPanel>
                    </TransitionChild>
                </div>
            </Dialog>
        </TransitionRoot>
    </div>
</template>
