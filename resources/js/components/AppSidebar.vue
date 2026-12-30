<script setup lang="ts">
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue';
import { Link, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Check,
    ChevronRight,
    ChevronsUpDown,
    FilePlus2,
    LayoutDashboard,
    PanelsTopLeft,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted } from 'vue';
import type { Component } from 'vue';
import AccountMenu from '@/components/AccountMenu.vue';
import BrandMark from '@/components/BrandMark.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import { useCanPrepareDocuments, useNavigation } from '@/lib/navigation';
import type { NavigationItem } from '@/lib/navigation';
import {
    isSidebarShortcut,
    sidebarCompact,
    toggleSidebar,
} from '@/lib/sidebar';
import { destinationsFor } from '@/lib/top-navigation';
import { dashboard } from '@/routes';
import { show as agtConnection } from '@/routes/agt/connection';
import { create as createInvoice } from '@/routes/invoices';
import { update as switchWorkspace } from '@/routes/workspace/current';

/**
 * The desktop's navigation: the full list, or a 72px rail of icons that keeps
 * every place reachable. ⌘\ or the toggle at the start of the bar above
 * switches between them; the sidebar holds no control for its own width.
 * Daily work is pinned; the full map remains under Mais opções and in the
 * phone's menu.
 */
interface SidebarEntry {
    key: string;
    label: string;
    href: string;
    icon: Component;
    prefetch: boolean;
    active: boolean;
}

const page = usePage();
const { groups, activeItem, staffSections } = useNavigation();
const canPrepareDocuments = useCanPrepareDocuments();

/** The names the desktop uses where the map's own would read as a database. */
const LABELS: Record<string, string> = {
    '/dashboard': 'Hoje',
    '/dividas': 'Quem me deve',
    '/documentos': 'Documentos',
};

const path = computed(() => new URL(page.url, 'http://localhost').pathname);
const isComposing = computed(() =>
    path.value.startsWith('/documents/invoices'),
);

/**
 * The rail keeps the places used every day; the rest wait under Mais, so the
 * rail never runs off the bottom of a laptop screen.
 */
const pinned = [
    { key: 'main', label: '', places: ['/dashboard', '/analises'] },
    {
        key: 'sales',
        label: 'Vendas',
        places: [
            'new-invoice',
            '/documentos',
            '/ponto-de-venda',
            '/customers',
            '/dividas',
            '/catalogue',
        ],
    },
    {
        key: 'purchases',
        label: 'Compras',
        places: [
            '/agt/inbox',
            '/despesas',
            '/fornecedores',
            '/compras/precos',
            '/reconciliacao',
        ],
    },
    {
        key: 'fiscal',
        label: 'Fiscal',
        places: ['/agt/submissions', '/saft', '/fecho-mensal'],
    },
];

function entry(item: NavigationItem): SidebarEntry {
    return {
        key: item.match,
        label: LABELS[item.match] ?? item.name,
        href: item.href,
        icon: item.match === '/dashboard' ? LayoutDashboard : item.icon,
        prefetch: item.prefetch !== false,
        active: !isComposing.value && activeItem.value === item,
    };
}

const sections = computed(() => {
    const destinations = destinationsFor(groups.value);

    return destinations.map((destination) => {
        const entries = destination.items.map(entry);

        if (destination.key === 'sell' && canPrepareDocuments.value) {
            entries.unshift({
                key: 'new-invoice',
                label: 'Nova factura',
                href: createInvoice.url(),
                icon: FilePlus2,
                prefetch: true,
                active: isComposing.value,
            });
        }

        return {
            key: destination.key,
            label: destination.key === 'today' ? '' : destination.name,
            entries,
        };
    });
});

const mainSections = computed(() => {
    if (staffSections.value) {
        return staffSections.value.map(({ key, name, items }) => ({
            key,
            label: name,
            entries: items.map(entry),
        }));
    }

    const all = sections.value.flatMap((section) => section.entries);
    const ordered = (keys: string[]) =>
        keys.flatMap((key) => all.filter((item) => item.key === key));

    return pinned
        .map(({ key, label, places }) => ({
            key,
            label,
            entries: ordered(places),
        }))
        .filter((section) => section.entries.length > 0);
});

const moreColumns = computed(() => {
    if (staffSections.value) {
        return [];
    }

    const fixed = new Set(pinned.flatMap((section) => section.places));
    const remaining = groups.value.flatMap((group) =>
        group.items
            .filter((item) => !fixed.has(item.match))
            .map((item) => ({ ...entry(item), group: group.key })),
    );

    return [
        {
            title: 'Operações',
            items: remaining.filter(
                (item) => !['settings', 'internal'].includes(item.group),
            ),
        },
        {
            title: 'Empresa e conta',
            items: remaining.filter((item) => item.group === 'settings'),
        },
        {
            title: 'Equipa Facturac',
            items: remaining.filter((item) => item.group === 'internal'),
        },
    ].filter((column) => column.items.length > 0);
});

const currentExtra = computed(() =>
    moreColumns.value
        .flatMap((column) => column.items)
        .find((item) => item.active),
);

const currentWorkspace = computed(() => page.props.currentWorkspace);
const legalEntity = computed(() => currentWorkspace.value?.legal_entity);
const agt = computed(() => legalEntity.value?.agt);

const companyName = computed(
    () =>
        legalEntity.value?.trade_name ??
        legalEntity.value?.legal_name ??
        currentWorkspace.value?.name ??
        'Espaço de trabalho',
);

const companyDetail = computed(() => {
    const sites = legalEntity.value?.establishment_count ?? 0;

    if (sites > 1) {
        return sites + ' estabelecimentos';
    }

    return (
        legalEntity.value?.establishment_name ??
        currentWorkspace.value?.role_label ??
        'A preparar'
    );
});

const companyInitials = computed(() =>
    companyName.value
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part.charAt(0))
        .join('')
        .toUpperCase(),
);

function handleKeydown(event: KeyboardEvent): void {
    if (isSidebarShortcut(event)) {
        event.preventDefault();
        toggleSidebar();
    }
}

onMounted(() => window.addEventListener('keydown', handleKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', handleKeydown));

const itemBase =
    'rail-entry group/item relative flex items-center rounded-md text-[0.84375rem] tracking-[-0.012em] focus-ring transition-colors';
const itemActive = 'bg-[var(--ui-nav-current)] font-[550] text-[var(--ui-ink)]';
const itemIdle =
    'font-[450] text-[var(--ui-ink-2)] hover:bg-[var(--ui-well)] hover:text-[var(--ui-ink)]';
const tooltip =
    'pointer-events-none absolute start-full top-1/2 z-50 ms-3 -translate-y-1/2 rounded-md bg-white px-2.5 py-1.5 text-xs font-medium whitespace-nowrap text-zinc-900 opacity-0 shadow-[var(--ui-pop-shadow)] transition-opacity duration-100 group-hover/item:opacity-100 group-hover/item:delay-150 group-focus-visible/item:opacity-100 dark:bg-[#1a1a1e] dark:text-zinc-100';
</script>

<template>
    <aside
        :class="[
            'workspace-rail flex h-full flex-col border-e border-[var(--ui-hairline)] bg-[var(--surface-side)]',
            sidebarCompact
                ? 'w-[4.5rem] items-center pb-3'
                : 'w-[var(--sidebar-width)] px-3 pb-3',
        ]"
        aria-label="Barra lateral"
    >
        <Link
            :href="dashboard.url()"
            class="rail-brand flex h-14 shrink-0 items-center rounded-lg text-[var(--ui-ink)] focus-ring"
            :class="sidebarCompact ? 'justify-center px-2' : 'px-2.5'"
            aria-label="facturac.ao, ir para Hoje"
        >
            <BrandMark
                v-if="sidebarCompact"
                class="h-[1.05rem]"
                aria-hidden="true"
            />
            <BrandWordmark
                v-else
                class="h-[1.125rem] w-auto"
                aria-hidden="true"
            />
        </Link>
        <div
            v-if="staffSections"
            :class="[
                'flex shrink-0 items-center',
                sidebarCompact
                    ? 'size-10 justify-center'
                    : 'rail-company h-12 gap-2.5 rounded-md px-2.5',
            ]"
        >
            <span
                class="grid size-8 shrink-0 place-items-center rounded-md bg-[var(--ui-ink)] text-[var(--surface-raised)]"
            >
                <ShieldCheck class="size-[1.0625rem]" aria-hidden="true" />
            </span>
            <span
                :class="
                    sidebarCompact
                        ? 'sr-only'
                        : 'text-[0.8125rem] font-semibold tracking-[-0.01em] text-[var(--ui-ink)]'
                "
            >
                Equipa Facturac
                <span
                    class="block text-[0.71875rem] font-normal text-[var(--ui-ink-3)]"
                    >Administração</span
                >
            </span>
        </div>
        <div
            v-else
            :class="[
                'flex shrink-0 items-center',
                sidebarCompact ? 'flex-col gap-2' : '',
            ]"
        >
            <Menu
                as="div"
                :class="sidebarCompact ? 'relative' : 'relative min-w-0 flex-1'"
            >
                <MenuButton
                    :class="[
                        'flex items-center rounded-lg text-start focus-ring transition-colors hover:bg-zinc-900/[0.04] dark:hover:bg-white/[0.04]',
                        sidebarCompact
                            ? 'size-10 justify-center'
                            : 'rail-company h-12 w-full gap-2.5 px-2.5',
                    ]"
                    :aria-label="`Mudar de empresa. Actual: ${companyName}`"
                >
                    <span
                        :class="[
                            'grid shrink-0 place-items-center rounded-md bg-[var(--ui-ink)] font-semibold tracking-tight text-[var(--surface-raised)]',
                            sidebarCompact
                                ? 'size-7 text-[0.6875rem]'
                                : 'size-7 text-[0.6875rem]',
                        ]"
                        aria-hidden="true"
                        >{{ companyInitials }}</span
                    >
                    <template v-if="!sidebarCompact">
                        <span class="min-w-0 flex-1">
                            <span
                                class="block truncate text-[0.8125rem] font-semibold tracking-[-0.01em] text-zinc-950 dark:text-white"
                                >{{ companyName }}</span
                            >
                            <span
                                class="block truncate text-xs text-[var(--ui-ink-3)]"
                                >{{ companyDetail }}</span
                            >
                        </span>
                        <ChevronsUpDown
                            class="size-3.5 shrink-0 text-zinc-400"
                            aria-hidden="true"
                        />
                    </template>
                </MenuButton>
                <transition
                    enter-active-class="transition ease-out duration-100"
                    enter-from-class="scale-95 opacity-0"
                    enter-to-class="scale-100 opacity-100"
                    leave-active-class="transition ease-out duration-75"
                    leave-from-class="scale-100 opacity-100"
                    leave-to-class="scale-95 opacity-0"
                >
                    <MenuItems
                        :class="[
                            'absolute z-50 max-h-[min(24rem,calc(100dvh-2rem))] w-64 overflow-y-auto overscroll-contain menu-panel p-1.5',
                            sidebarCompact
                                ? 'start-full top-0 ms-2 origin-top-left'
                                : 'start-0 top-full mt-1.5 origin-top',
                        ]"
                    >
                        <p
                            class="px-2.5 pt-1.5 pb-2 eyebrow text-zinc-500 dark:text-zinc-400"
                        >
                            Empresas
                        </p>
                        <MenuItem
                            v-for="workspace in page.props.auth.workspaces"
                            :key="workspace.public_id"
                            v-slot="{ active }"
                            :disabled="workspace.current"
                        >
                            <Link
                                as="button"
                                method="put"
                                preserve-scroll
                                :href="switchWorkspace.url(workspace.public_id)"
                                :disabled="workspace.current"
                                :class="[
                                    active ? 'bg-zinc-100 dark:bg-white/5' : '',
                                    'flex w-full items-center gap-2 menu-item py-2 text-start text-sm disabled:cursor-default',
                                ]"
                            >
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-semibold"
                                        >{{ workspace.name
                                        }}<span
                                            v-if="workspace.current"
                                            class="sr-only"
                                            >, actual</span
                                        ></span
                                    >
                                    <span
                                        class="block truncate text-xs text-zinc-500 dark:text-zinc-400"
                                        >{{ workspace.role_label }}</span
                                    >
                                </span>
                                <Check
                                    v-if="workspace.current"
                                    class="size-4 text-accent-600 dark:text-accent-400"
                                    aria-hidden="true"
                                />
                            </Link>
                        </MenuItem>
                    </MenuItems>
                </transition>
            </Menu>
        </div>

        <nav
            aria-label="Navegação principal"
            :class="[
                'rail-links mt-4 flex min-h-0 flex-1 flex-col',
                sidebarCompact
                    ? 'items-center'
                    : 'overflow-y-auto overscroll-contain',
            ]"
        >
            <div
                v-for="section in mainSections"
                :key="section.key"
                :class="[
                    'flex flex-col',
                    sidebarCompact
                        ? 'items-center gap-px'
                        : 'rail-section gap-px pt-5 first:pt-0',
                ]"
            >
                <span
                    v-if="sidebarCompact"
                    class="my-1.5 h-px w-5 bg-[var(--ui-line-strong)]"
                    aria-hidden="true"
                />
                <p
                    v-else-if="section.label"
                    class="rail-label mb-1 flex h-[1.375rem] items-center px-2.5 text-xs font-medium text-[var(--ui-ink-3)]"
                >
                    {{ section.label }}
                </p>

                <Link
                    v-for="item in section.entries"
                    :key="item.key"
                    :href="item.href"
                    :prefetch="item.prefetch"
                    :aria-current="item.active ? 'page' : undefined"
                    :aria-label="sidebarCompact ? item.label : undefined"
                    :class="[
                        itemBase,
                        item.active ? itemActive : itemIdle,
                        sidebarCompact
                            ? 'size-9 justify-center'
                            : 'h-[2.125rem] gap-2.5 px-2.5',
                    ]"
                >
                    <component
                        :is="item.icon"
                        :class="[
                            'size-[1.0625rem]',
                            'shrink-0',
                            item.active
                                ? 'text-[var(--ui-ink)]'
                                : 'text-[var(--ui-ink-3)] group-hover/item:text-[var(--ui-ink)]',
                        ]"
                        :stroke-width="1.65"
                        aria-hidden="true"
                    />
                    <span v-if="!sidebarCompact" class="truncate">{{
                        item.label
                    }}</span>
                    <span v-else :class="tooltip" aria-hidden="true">{{
                        item.label
                    }}</span>
                </Link>
            </div>

            <Menu
                v-if="moreColumns.length"
                as="div"
                v-slot="{ open }"
                class="mt-1 flex shrink-0 flex-col"
            >
                <MenuButton
                    :aria-label="
                        currentExtra
                            ? 'Mais opções, ' + currentExtra.label
                            : 'Mais opções'
                    "
                    :class="[
                        itemBase,
                        currentExtra ? itemActive : itemIdle,
                        sidebarCompact
                            ? 'size-9 justify-center'
                            : 'h-[2.125rem] gap-2.5 px-2.5',
                        open && !currentExtra && 'bg-[var(--ui-wash)]',
                    ]"
                >
                    <component
                        :is="currentExtra?.icon ?? PanelsTopLeft"
                        :class="[
                            'size-[1.0625rem] shrink-0',
                            currentExtra
                                ? 'text-[var(--ui-ink)]'
                                : 'text-[var(--ui-ink-3)]',
                        ]"
                        :stroke-width="1.65"
                        aria-hidden="true"
                    />
                    <template v-if="!sidebarCompact"
                        ><span class="truncate">{{
                            currentExtra?.key === '/relatorios/exportar'
                                ? 'Exportar Excel'
                                : (currentExtra?.label ?? 'Mais opções')
                        }}</span>
                        <ChevronRight
                            class="ms-auto size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                    </template>
                    <span v-else-if="!open" :class="tooltip" aria-hidden="true"
                        >Mais opções</span
                    >
                </MenuButton>
                <MenuItems
                    :unmount="false"
                    :data-menu-motion="open"
                    :class="[
                        'fixed bottom-20 z-50 flex max-h-[calc(100dvh-11rem)] max-w-[calc(100vw-17rem)] origin-bottom-left divide-x divide-[var(--ui-line)] overflow-y-auto overscroll-contain menu-panel p-2 text-sm focus:outline-none',
                        sidebarCompact
                            ? 'inset-s-[5rem]'
                            : 'inset-s-[calc(var(--sidebar-width)+0.25rem)]',
                    ]"
                >
                    <div
                        v-for="column in moreColumns"
                        :key="column.title"
                        role="presentation"
                        class="flex w-[14.5rem] min-w-0 flex-col gap-0.5 px-1.5 py-1"
                    >
                        <p
                            role="presentation"
                            class="px-2.5 pt-1.5 pb-2 text-xs font-medium text-[var(--ui-ink-3)]"
                        >
                            {{ column.title }}
                        </p>
                        <MenuItem
                            v-for="item in column.items"
                            :key="item.key"
                            v-slot="{ active }"
                        >
                            <Link
                                :href="item.href"
                                :prefetch="item.prefetch"
                                :aria-current="item.active ? 'page' : undefined"
                                :class="[
                                    'flex min-h-10 shrink-0 items-center gap-2.5 rounded-lg px-2.5 py-2 text-[0.84375rem] tracking-[-0.01em]',
                                    item.active ? itemActive : itemIdle,
                                    active &&
                                        !item.active &&
                                        'bg-[var(--ui-wash)]',
                                ]"
                            >
                                <component
                                    :is="item.icon"
                                    :class="[
                                        'size-[1.0625rem] shrink-0',
                                        item.active
                                            ? 'text-[var(--ui-ink)]'
                                            : 'text-[var(--ui-ink-3)]',
                                    ]"
                                    :stroke-width="1.65"
                                    aria-hidden="true"
                                />
                                {{ item.label }}
                            </Link>
                        </MenuItem>
                    </div>
                </MenuItems>
            </Menu>
        </nav>

        <Link
            v-if="staffSections"
            :href="dashboard.url()"
            :class="[
                itemBase,
                itemIdle,
                'mt-2 shrink-0',
                sidebarCompact
                    ? 'size-9 justify-center'
                    : 'h-10 gap-2.5 px-2.5',
            ]"
            aria-label="Área de cliente"
        >
            <ArrowLeft
                class="size-[1.0625rem]"
                :stroke-width="1.65"
                aria-hidden="true"
            />
            <span :class="sidebarCompact ? tooltip : ''">Área de cliente</span>
        </Link>
        <template v-else-if="agt">
            <Link
                v-if="!sidebarCompact"
                :href="agtConnection.url()"
                class="rail-connection mt-2 flex shrink-0 items-center gap-3 rounded-lg px-4 py-2 text-[0.78125rem] font-medium text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)]"
            >
                <span
                    :class="[
                        'size-2 rounded-full',
                        agt.verified
                            ? 'bg-[var(--ui-positive)]'
                            : 'bg-accent-400',
                    ]"
                    aria-hidden="true"
                />
                {{ agt.verified ? 'AGT ligada' : 'AGT por verificar' }}
            </Link>
            <Link
                v-else
                :href="agtConnection.url()"
                :aria-label="agt.verified ? 'AGT ligada' : 'AGT por verificar'"
                :class="[itemBase, itemIdle, 'mt-2 size-9 justify-center']"
            >
                <ShieldCheck
                    class="size-[1.0625rem] text-zinc-400 dark:text-zinc-500"
                    :stroke-width="1.65"
                    aria-hidden="true"
                />
                <span
                    :class="[
                        'absolute end-1.5 bottom-1.5 size-2 rounded-full shadow-[0_0_0_2px_var(--surface-side)]',
                        agt.verified
                            ? 'bg-emerald-600 dark:bg-emerald-400'
                            : 'bg-accent-400',
                    ]"
                    aria-hidden="true"
                />
                <span :class="tooltip" aria-hidden="true">{{
                    agt.verified ? 'AGT ligada' : 'AGT por verificar'
                }}</span>
            </Link>
        </template>

        <AccountMenu
            :placement="sidebarCompact ? 'rail' : 'sidebar'"
            :class="
                sidebarCompact
                    ? 'mt-1.5'
                    : 'rail-account mt-2 border-t border-[var(--ui-hairline)] pt-2.5'
            "
        />
    </aside>
</template>
