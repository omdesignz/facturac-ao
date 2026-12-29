<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Ellipsis, Files, HandCoins, House, Plus } from '@lucide/vue';
import { computed } from 'vue';
import { isFocusedPath } from '@/lib/mobile-tab-bar';
import { useCanPrepareDocuments, useNavigation } from '@/lib/navigation';
import { dashboard } from '@/routes';
import { index as debtsIndex } from '@/routes/debts';
import { index as documentsIndex } from '@/routes/documents';
import { create as invoiceCreate } from '@/routes/invoices';

defineEmits<{ more: [] }>();

/**
 * The phone's navigation: four words along the thumb, with the one thing you
 * do most, a new document, in the middle. It steps aside on the focused
 * screens (the till, a document being made) so their own total and action stay
 * where the thumb already is.
 */
const page = usePage();
const canPrepareDocuments = useCanPrepareDocuments();
const path = computed(() => new URL(page.url, 'http://localhost').pathname);

const visible = computed(() => !isFocusedPath(path.value));

const { staffSections, activeItem } = useNavigation();
const staffLabels: Record<string, string> = {
    '/support': 'Apoio',
    '/support/reclamacoes': 'Pedidos',
    '/support/receitas': 'Receita',
};

const staffTabs = computed(() =>
    staffSections.value
        ?.flatMap((section) => section.items)
        .slice(0, 4)
        .map((item) => ({
            label: staffLabels[item.match ?? ''] ?? item.name,
            title: item.name,
            href: item.href,
            icon: item.icon,
        })),
);

const otherStaffPage = computed(() =>
    Boolean(
        staffTabs.value &&
        activeItem.value &&
        !staffTabs.value.some((tab) => tab.href === activeItem.value?.href),
    ),
);

const before = computed(
    () =>
        staffTabs.value?.slice(0, 2) ?? [
            { label: 'Hoje', href: dashboard.url(), icon: House },
            { label: 'Cobrar', href: debtsIndex.url(), icon: HandCoins },
        ],
);

const after = computed(
    () =>
        staffTabs.value?.slice(2) ?? [
            { label: 'Registos', href: documentsIndex.url(), icon: Files },
        ],
);

function isActive(href: string): boolean {
    if (staffSections.value) {
        return activeItem.value?.href === href;
    }

    return path.value === href || path.value.startsWith(`${href}/`);
}

function tabClass(href: string): string {
    return [
        'flex flex-1 flex-col items-center justify-center gap-1 rounded-xl text-[0.6875rem] font-semibold focus-ring',
        isActive(href)
            ? 'text-[var(--ui-ink)] [&>svg]:text-[var(--ui-gold-ink)]'
            : 'text-[var(--ui-ink-3)]',
    ].join(' ');
}
</script>

<template>
    <nav
        v-if="visible"
        data-mobile-navigation
        class="fixed inset-x-0 bottom-0 z-40 border-t border-[var(--ui-hairline)] bg-[var(--surface-page)] pb-[env(safe-area-inset-bottom)] lg:hidden"
        aria-label="Navegação"
    >
        <ul role="list" class="mx-auto flex h-16 max-w-md items-stretch px-2">
            <li v-for="tab in before" :key="tab.href" class="flex flex-1">
                <Link
                    :href="tab.href"
                    :title="'title' in tab ? tab.title : undefined"
                    :aria-current="isActive(tab.href) ? 'page' : undefined"
                    :class="tabClass(tab.href)"
                >
                    <component
                        :is="tab.icon"
                        class="size-[1.375rem]"
                        :stroke-width="isActive(tab.href) ? 2.25 : 1.75"
                        aria-hidden="true"
                    />
                    {{ tab.label }}
                </Link>
            </li>

            <li
                v-if="canPrepareDocuments && !staffSections"
                class="flex flex-1 items-center justify-center"
            >
                <Link
                    :href="invoiceCreate.url()"
                    class="grid size-11 place-items-center rounded-[14px] bg-[var(--ui-ink)] text-[var(--surface-raised)] shadow-[var(--ui-card-shadow)] focus-ring hover:opacity-90 active:scale-95 motion-safe:transition"
                >
                    <Plus
                        class="size-6"
                        :stroke-width="2.25"
                        aria-hidden="true"
                    />
                    <span class="sr-only">Nova factura</span>
                </Link>
            </li>

            <li v-for="tab in after" :key="tab.href" class="flex flex-1">
                <Link
                    :href="tab.href"
                    :title="'title' in tab ? tab.title : undefined"
                    :aria-current="isActive(tab.href) ? 'page' : undefined"
                    :class="tabClass(tab.href)"
                >
                    <component
                        :is="tab.icon"
                        class="size-[1.375rem]"
                        :stroke-width="isActive(tab.href) ? 2.25 : 1.75"
                        aria-hidden="true"
                    />
                    {{ tab.label }}
                </Link>
            </li>

            <li class="flex flex-1">
                <button
                    type="button"
                    aria-haspopup="dialog"
                    :aria-current="otherStaffPage ? 'page' : undefined"
                    :class="{
                        'text-[var(--ui-ink)]! [&>svg]:text-[var(--ui-gold-ink)]':
                            otherStaffPage,
                    }"
                    class="flex flex-1 flex-col items-center justify-center gap-1 rounded-xl text-[0.6875rem] font-semibold text-[var(--ui-ink-3)] focus-ring"
                    @click="$emit('more')"
                >
                    <Ellipsis
                        class="size-6"
                        :stroke-width="1.75"
                        aria-hidden="true"
                    />
                    Mais
                </button>
            </li>
        </ul>
    </nav>
</template>
