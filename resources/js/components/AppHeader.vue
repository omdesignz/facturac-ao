<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronRight, CircleHelp } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed } from 'vue';
import AccountMenu from '@/components/AccountMenu.vue';
import AgtStateChip from '@/components/AgtStateChip.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import GlobalSearch from '@/components/GlobalSearch.vue';
import NotificationsMenu from '@/components/NotificationsMenu.vue';
import SidebarToggle from '@/components/SidebarToggle.vue';
import WorkSessionTimer from '@/components/WorkSessionTimer.vue';
import WorkspaceSwitcher from '@/components/WorkspaceSwitcher.vue';
import { useNavigation } from '@/lib/navigation';
import { chapterForScreen } from '@/lib/user-guide';
import { dashboard } from '@/routes';
import { index as guide } from '@/routes/help/guide';

/**
 * Desktop breadcrumbs share the bar with one global search and notifications.
 * The phone keeps company and account controls in the same reachable place.
 */
const props = defineProps<{ locationLabel?: string }>();
const isDesktop = useMediaQuery('(min-width: 64rem)');
const page = usePage();
const { activeItem, staffSections } = useNavigation();
const company = computed(() => page.props.currentWorkspace?.legal_entity);
const companyName = computed(() =>
    staffSections.value
        ? 'Equipa Facturac'
        : (company.value?.trade_name ??
          company.value?.legal_name ??
          page.props.currentWorkspace?.name ??
          'Empresa'),
);
const titles: Record<string, string> = {
    Dashboard: 'Hoje',
    'Agt/TaxpayerKeys': 'Chaves do contribuinte',
    'Customers/ManagePortal': 'Portal do Cliente',
    'Notifications/Index': 'Notificações',
    'Settings/Integrations': 'Integrações e API',
    'Settings/Agents': 'Agentes de IA',
    'Settings/AgentTask': 'Rever proposta',
    'Pos/Registers/Index': 'Caixas',
    'Pos/Sessions/Index': 'Turnos',
    'Pos/Sessions/Show': 'Detalhes do turno',
    'Quotes/Form': 'Orçamento',
    'TransportDocuments/Form': 'Guia de transporte',
};

const pageName = computed(
    () =>
        props.locationLabel ??
        titles[page.component] ??
        activeItem.value?.name ??
        'Aplicação',
);
const guideUrl = computed(() => {
    const chapter = chapterForScreen(page.component);

    return chapter ? guide.url({ query: { chapter } }) : guide.url();
});
</script>

<template>
    <header
        class="sticky inset-bs-[var(--impersonation-bar,0px)] z-40 flex h-[var(--app-bar-height)] shrink-0 items-center gap-2 border-b border-[var(--ui-hairline)] bg-[var(--surface-page)] px-3 min-[400px]:gap-3 min-[400px]:px-4 sm:gap-3 sm:px-6 lg:px-8"
    >
        <Link
            v-if="!isDesktop"
            :href="dashboard.url()"
            class="flex min-h-11 min-w-0 items-center rounded-lg focus-ring"
        >
            <BrandWordmark
                class="h-auto w-[8.125rem] max-w-full text-[var(--ui-ink)]"
                aria-hidden="true"
            />
            <span class="sr-only">facturac.ao, ir para Hoje</span>
        </Link>

        <SidebarToggle v-if="isDesktop" />
        <span
            v-if="isDesktop"
            class="h-4 w-px bg-[var(--ui-hairline)]"
            aria-hidden="true"
        />

        <nav
            v-if="isDesktop"
            aria-label="Localização"
            class="flex min-w-0 flex-1 items-center gap-2 text-[0.8125rem] text-[var(--ui-ink-3)]"
        >
            <span class="max-w-52 truncate" :title="companyName">{{
                companyName
            }}</span>
            <ChevronRight
                class="size-3 shrink-0 text-[var(--ui-ink-3)]"
                aria-hidden="true"
            />
            <span
                aria-current="location"
                :title="pageName"
                class="truncate font-medium text-[var(--ui-ink)]"
                >{{ pageName }}</span
            >
        </nav>

        <GlobalSearch v-if="!staffSections" class="lg:max-w-72" />

        <div class="ms-auto flex shrink-0 items-center gap-0.5 sm:gap-2">
            <template v-if="!isDesktop && !staffSections">
                <AgtStateChip />
                <WorkspaceSwitcher />
            </template>
            <WorkSessionTimer v-if="!staffSections" />
            <Link
                v-if="isDesktop"
                :href="guideUrl"
                aria-label="Guia de utilização"
                title="Guia de utilização"
                class="grid size-9 place-items-center rounded-lg text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
            >
                <CircleHelp
                    class="size-[1.125rem]"
                    :stroke-width="1.75"
                    aria-hidden="true"
                />
            </Link>
            <NotificationsMenu />
            <AccountMenu v-if="!isDesktop" />
        </div>
    </header>
</template>
