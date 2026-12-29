<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    LayoutGrid,
    List,
    Package,
    PackageX,
    Plus,
    Search,
    X,
} from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import FilterTabs from '@/components/FilterTabs.vue';
import {
    foldSearch,
    formatMinor,
    formatQuantity,
    grossUnitPriceMinor,
} from '@/lib/pos';
import {
    buttonOutline,
    currencyLabel,
    keyCap,
    wellSection,
} from '@/lib/pos-ui';
import { index as catalogueIndex } from '@/routes/catalogue';
import type { PosCatalogueItem } from '@/types/pos';

const props = defineProps<{
    items: PosCatalogueItem[];
    /** Stock on hand by article, as it stands after the sales of this shift. */
    stock: Record<string, string | null>;
    /** What is on the sale now, by article, for the count on each tile. */
    quantities: Record<string, string>;
    currencyCode: string;
}>();

const emit = defineEmits<{ add: [item: PosCatalogueItem] }>();

/** Enough to fill any screen; beyond this the answer is to search. */
const MAX_TILES = 120;

type Kind = 'all' | 'product' | 'service';

const viewPreference = 'facturac.pos.layout';
const listView = ref(false);

function toggleView(): void {
    listView.value = !listView.value;

    try {
        localStorage.setItem(viewPreference, listView.value ? 'list' : 'grid');
    } catch {
        // The layout can still change while browser storage is disabled.
    }
}

const query = ref('');
const kind = ref<Kind>('all');
const highlight = ref(0);
const navigated = ref(false);
const notFound = ref('');
const announcement = ref('');
const searchField = ref<HTMLInputElement | null>(null);
const grid = ref<HTMLElement | null>(null);

/** Folded once per article; the catalogue itself never changes during a shift. */
const index = computed(() =>
    props.items.map((item) => ({
        item,
        name: foldSearch(item.name),
        code: foldSearch(item.code),
        barcode: item.barcode === null ? '' : foldSearch(item.barcode),
    })),
);

const hasBothKinds = computed(
    () =>
        props.items.some((item) => item.type === 'product') &&
        props.items.some((item) => item.type === 'service'),
);

const folded = computed(() => foldSearch(query.value.trim()));
const tokens = computed(() => folded.value.split(/\s+/).filter(Boolean));

/**
 * What the query finds: every word has to appear in the name, the code or the
 * barcode. An exact code or barcode comes first, then names that start with
 * the query, then the rest in the catalogue's own order.
 */
const matches = computed<PosCatalogueItem[]>(() => {
    const wanted = tokens.value;
    const activeKind = hasBothKinds.value ? kind.value : 'all';
    const pool = index.value.filter(
        (entry) => activeKind === 'all' || entry.item.type === activeKind,
    );

    if (wanted.length === 0) {
        return pool.map((entry) => entry.item);
    }

    const ranked: { item: PosCatalogueItem; rank: number; order: number }[] =
        [];

    pool.forEach((entry, order) => {
        const haystack = `${entry.name} ${entry.code} ${entry.barcode}`;

        if (!wanted.every((token) => haystack.includes(token))) {
            return;
        }

        const rank =
            entry.barcode === folded.value || entry.code === folded.value
                ? 0
                : entry.name.startsWith(folded.value)
                  ? 1
                  : 2;

        ranked.push({ item: entry.item, rank, order });
    });

    return ranked
        .sort(
            (left, right) => left.rank - right.rank || left.order - right.order,
        )
        .map((row) => row.item);
});

const shown = computed(() => matches.value.slice(0, MAX_TILES));

const highlightedId = computed(() =>
    (query.value.trim() !== '' || navigated.value) && shown.value.length > 0
        ? (shown.value[Math.min(highlight.value, shown.value.length - 1)]
              ?.public_id ?? null)
        : null,
);

watch([query, kind], () => {
    highlight.value = 0;
    navigated.value = false;
    notFound.value = '';
});

const kinds: { value: Kind; label: string }[] = [
    { value: 'all', label: 'Todos' },
    { value: 'product', label: 'Produtos' },
    { value: 'service', label: 'Serviços' },
];

function priceOf(item: PosCatalogueItem): string {
    return formatMinor(
        grossUnitPriceMinor({
            unitPriceMinor: item.unit_price_minor,
            taxPercentage: item.tax_percentage,
        }),
    );
}

function stockOf(item: PosCatalogueItem): string | null {
    return item.tracks_stock
        ? (props.stock[item.public_id] ?? item.quantity_on_hand)
        : null;
}

function isOutOfStock(item: PosCatalogueItem): boolean {
    const stock = stockOf(item);

    return stock !== null && Number(stock) <= 0;
}

function stockLabel(item: PosCatalogueItem): string {
    const unit = item.unit_of_measure.toLowerCase();

    return `${formatQuantity(stockOf(item) ?? '0')} ${unit === 'un' ? 'un.' : unit}`;
}

function tileId(item: PosCatalogueItem): string {
    return `pos-tile-${item.public_id}`;
}

function describe(item: PosCatalogueItem): string {
    const stock = stockOf(item);
    const parts = [
        item.name,
        `${priceOf(item)} ${currencyLabel(props.currencyCode)}`,
    ];

    if (stock !== null) {
        parts.push(isOutOfStock(item) ? 'sem stock' : stockLabel(item));
    }

    const quantity = props.quantities[item.public_id];

    if (quantity !== undefined) {
        parts.push(formatQuantity(quantity) + ' na venda');
    }

    return parts.join(', ');
}

function finePointer(): boolean {
    return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
}

function focusSearch(select = false): void {
    searchField.value?.focus({ preventScroll: true });

    if (select) {
        searchField.value?.select();
    }
}

function announce(message: string): void {
    // The same sentence twice in a row would not be read again.
    announcement.value =
        announcement.value === message ? `${message} ` : message;
}

function addItem(item: PosCatalogueItem): void {
    emit('add', item);
}

function clearQuery(): void {
    query.value = '';
    notFound.value = '';
}

/**
 * Enter. A scanner types the code and presses Enter, so this is the till's
 * hottest path: an exact barcode or code adds that article and leaves the
 * field empty and focused for the next scan.
 */
function commit(typed: string): void {
    const text = typed.trim();

    if (text === '') {
        // After the arrow keys, Enter takes the tile that is lit.
        const lit = navigated.value ? shown.value[highlight.value] : undefined;

        if (lit !== undefined) {
            addItem(lit);
        }

        return;
    }

    const wanted = foldSearch(text);
    const exact = index.value.find(
        (entry) => entry.barcode === wanted || entry.code === wanted,
    );

    if (exact !== undefined) {
        addItem(exact.item);
        clearQuery();

        return;
    }

    if (matches.value.length === 1 && matches.value[0] !== undefined) {
        addItem(matches.value[0]);
        clearQuery();

        return;
    }

    const target = shown.value[highlight.value] ?? shown.value[0];

    if (target !== undefined) {
        addItem(target);
        clearQuery();

        return;
    }

    // Selected, so the next scan overwrites the one that found nothing.
    notFound.value = text;
    announce(`Nenhum artigo com «${text}».`);
    searchField.value?.select();
}

function columnCount(): number {
    if (grid.value === null) {
        return 1;
    }

    return Math.max(
        1,
        getComputedStyle(grid.value).gridTemplateColumns.split(' ').length,
    );
}

function moveHighlight(step: number): void {
    if (shown.value.length === 0) {
        return;
    }

    navigated.value = true;
    highlight.value = Math.min(
        shown.value.length - 1,
        Math.max(0, highlight.value + step),
    );

    const item = shown.value[highlight.value];

    void nextTick(() => {
        if (item === undefined) {
            return;
        }

        document
            .getElementById(tileId(item))
            ?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        announce(describe(item));
    });
}

function onSearchKeydown(event: KeyboardEvent): void {
    const field = event.target as HTMLInputElement;

    if (event.isComposing) {
        return;
    }

    switch (event.key) {
        case 'Enter':
            event.preventDefault();
            commit(field.value);
            break;
        case 'ArrowDown':
            event.preventDefault();
            moveHighlight(columnCount());
            break;
        case 'ArrowUp':
            event.preventDefault();
            moveHighlight(-columnCount());
            break;
        case 'ArrowRight':
            if (field.selectionStart === field.value.length) {
                event.preventDefault();
                moveHighlight(1);
            }

            break;
        case 'ArrowLeft':
            if (field.selectionEnd === 0) {
                event.preventDefault();
                moveHighlight(-1);
            }

            break;
        case 'Escape':
            if (query.value !== '') {
                event.preventDefault();
                clearQuery();
            }

            break;
        default:
            break;
    }
}

function onTileClick(item: PosCatalogueItem, event: MouseEvent): void {
    addItem(item);

    // A mouse click leaves focus on the tile, and a scanner would then type
    // into it. A keyboard press (detail 0) keeps its place; a finger must not
    // raise the on-screen keyboard.
    if (event.detail > 0 && finePointer()) {
        focusSearch();
    }
}

onMounted(() => {
    try {
        listView.value = localStorage.getItem(viewPreference) === 'list';
    } catch {
        listView.value = false;
    }

    if (finePointer()) {
        focusSearch();
    }
});

defineExpose({ focusSearch, announce });
</script>

<template>
    <section aria-labelledby="pos-catalogue-heading" class="min-w-0">
        <h2 id="pos-catalogue-heading" class="sr-only">Artigos</h2>

        <div
            class="sticky inset-bs-[calc(var(--app-bar-height)+var(--impersonation-bar,0px))] z-10 -mt-2 bg-[var(--surface-page)] pt-2 pb-3"
        >
            <div class="flex items-center gap-2.5">
                <div class="relative min-w-0 flex-1">
                    <label for="pos-search" class="sr-only">
                        Procurar artigo por nome, código ou código de barras
                    </label>
                    <Search
                        class="pointer-events-none absolute inset-s-4 top-1/2 size-4 -translate-y-1/2 text-zinc-500 dark:text-zinc-400"
                        aria-hidden="true"
                    />
                    <input
                        id="pos-search"
                        ref="searchField"
                        v-model="query"
                        type="search"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        enterkeyhint="search"
                        placeholder="Nome ou código…"
                        aria-keyshortcuts="/ F2"
                        class="form-input min-h-11 w-full appearance-none ps-11 pe-12 [&::-webkit-search-cancel-button]:hidden"
                        @keydown="onSearchKeydown"
                    />
                    <div
                        class="absolute inset-e-1.5 top-1/2 flex -translate-y-1/2 items-center gap-1"
                    >
                        <kbd
                            v-if="query === ''"
                            :class="[keyCap, 'me-2.5 hidden lg:grid']"
                            aria-hidden="true"
                            >/</kbd
                        >
                        <button
                            v-if="query !== ''"
                            type="button"
                            class="icon-button rounded-lg text-zinc-500 focus-ring hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white"
                            @click="
                                clearQuery();
                                focusSearch();
                            "
                        >
                            <span class="sr-only">Limpar procura</span>
                            <X class="size-4" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <button
                    type="button"
                    class="grid size-11 shrink-0 place-items-center rounded-[10px] bg-[var(--ui-pop)] text-[var(--ui-ink-2)] shadow-[var(--ui-control-shadow)] focus-ring hover:bg-[var(--ui-wash)]"
                    :aria-label="
                        listView
                            ? 'Mostrar artigos em grelha'
                            : 'Mostrar artigos em lista'
                    "
                    :title="
                        listView
                            ? 'Mostrar artigos em grelha'
                            : 'Mostrar artigos em lista'
                    "
                    @click="toggleView"
                >
                    <component
                        :is="listView ? LayoutGrid : List"
                        class="size-[1.125rem]"
                        aria-hidden="true"
                    />
                </button>
            </div>

            <p
                v-if="notFound !== ''"
                class="mt-2 ps-4 text-sm font-medium text-rose-700 dark:text-rose-400"
                role="status"
            >
                Nenhum artigo com «{{ notFound }}».
            </p>

            <div
                v-if="hasBothKinds"
                class="mt-1.5 flex items-center justify-between gap-2 border-b border-[var(--ui-line)]"
            >
                <FilterTabs
                    v-model="kind"
                    label="Tipo de artigo"
                    :options="kinds"
                />
                <span
                    class="hidden text-xs font-medium whitespace-nowrap text-[var(--ui-ink-2)] tabular-nums min-[24rem]:inline"
                >
                    {{ matches.length }}
                    {{ matches.length === 1 ? 'artigo' : 'artigos' }}
                </span>
            </div>
        </div>

        <p class="sr-only" role="status" aria-live="polite">
            {{ announcement }}
        </p>

        <div
            v-if="items.length === 0"
            :class="[wellSection, 'px-6 py-14 text-center']"
        >
            <Package
                class="mx-auto size-8 text-zinc-400 dark:text-zinc-500"
                aria-hidden="true"
            />
            <p class="mt-4 font-semibold text-zinc-900 dark:text-white">
                Ainda não há artigos activos.
            </p>
            <Link :href="catalogueIndex.url()" :class="[buttonOutline, 'mt-6']">
                Abrir os artigos
            </Link>
        </div>

        <p
            v-else-if="shown.length === 0"
            class="px-1 py-10 text-center text-sm text-zinc-600 dark:text-zinc-400"
        >
            Nenhum artigo corresponde à procura.
        </p>

        <ul
            v-else
            ref="grid"
            class="grid pt-1.5"
            :class="
                listView
                    ? 'grid-cols-1 divide-y divide-[var(--ui-line)] rounded-xl'
                    : 'grid-cols-[repeat(auto-fill,minmax(min(100%,8.6rem),1fr))] gap-3 sm:grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))]'
            "
            aria-label="Artigos"
        >
            <li
                v-for="item in shown"
                :key="item.public_id"
                class="flex min-w-0"
            >
                <button
                    :id="tileId(item)"
                    type="button"
                    :aria-label="describe(item)"
                    :title="item.name"
                    :data-highlighted="
                        highlightedId === item.public_id ? 'true' : undefined
                    "
                    :data-picked="
                        quantities[item.public_id] !== undefined || undefined
                    "
                    class="group relative flex min-w-0 flex-1 scroll-mt-48 scroll-mb-28 gap-2.5 text-start text-[var(--ui-ink)] focus-ring transition-[background-color,box-shadow,scale] duration-100 hover:bg-[var(--ui-wash)] data-[highlighted=true]:ring-2 data-[highlighted=true]:ring-[var(--ui-gold-ink)] data-[picked=true]:bg-[var(--ui-select)] motion-safe:active:scale-[0.99] lg:scroll-mb-4"
                    :class="
                        listView
                            ? 'items-center rounded-lg px-2 py-3'
                            : 'min-h-28 flex-col justify-between rounded-xl bg-[var(--ui-pop)] p-3 shadow-[var(--ui-card-shadow)] hover:shadow-[var(--ui-control-shadow)] data-[picked=true]:outline data-[picked=true]:outline-accent-400 sm:p-3.5'
                    "
                    @click="onTileClick(item, $event)"
                >
                    <span
                        class="flex min-w-0 flex-col gap-1"
                        :class="listView ? 'flex-1' : 'w-full'"
                    >
                        <span
                            class="text-sm/5 font-semibold [overflow-wrap:anywhere]"
                            :class="{ 'line-clamp-2': !listView }"
                            >{{ item.name }}</span
                        >
                        <span
                            class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[0.75rem]/4 text-[var(--ui-ink-2)]"
                        >
                            <span class="truncate font-mono">{{
                                item.code
                            }}</span>
                            <span
                                v-if="stockOf(item) !== null"
                                class="inline-flex items-center gap-1 tabular-nums"
                                :class="{
                                    'font-medium text-[var(--ui-critical)]':
                                        isOutOfStock(item),
                                }"
                            >
                                <component
                                    :is="
                                        isOutOfStock(item) ? PackageX : Package
                                    "
                                    class="size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                {{
                                    isOutOfStock(item)
                                        ? 'Sem stock'
                                        : stockLabel(item)
                                }}
                            </span>
                        </span>
                    </span>
                    <span
                        class="flex items-center justify-between gap-1.5"
                        :class="listView ? 'max-w-[52%]' : 'w-full'"
                    >
                        <span
                            class="numeric font-semibold tracking-[-0.015em] [overflow-wrap:anywhere]"
                            :class="
                                listView
                                    ? 'text-end text-sm'
                                    : 'text-[0.9375rem]'
                            "
                        >
                            {{ priceOf(item) }}
                            <span
                                class="text-xs font-medium text-[var(--ui-ink-2)]"
                                >{{ currencyLabel(currencyCode) }}</span
                            >
                        </span>
                        <span
                            v-if="quantities[item.public_id] !== undefined"
                            class="grid min-h-6 min-w-6 place-items-center rounded-md bg-accent-400 px-1 text-center text-xs font-semibold [overflow-wrap:anywhere] text-brand-950 tabular-nums"
                            aria-hidden="true"
                        >
                            {{
                                formatQuantity(quantities[item.public_id] ?? '')
                            }}
                        </span>
                        <span
                            v-else
                            class="grid size-6 shrink-0 place-items-center rounded-md bg-[var(--ui-well)] text-[var(--ui-ink-2)] group-hover:bg-[var(--ui-ink)] group-hover:text-[var(--ui-pop)]"
                            aria-hidden="true"
                        >
                            <Plus class="size-3.5" />
                        </span>
                    </span>
                </button>
            </li>
        </ul>

        <p
            v-if="matches.length > MAX_TILES"
            class="mt-4 text-center text-sm text-zinc-600 dark:text-zinc-400"
        >
            A mostrar {{ MAX_TILES }} de {{ matches.length }}. Refine a procura.
        </p>
    </section>
</template>
