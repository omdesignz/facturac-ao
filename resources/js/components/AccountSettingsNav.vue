<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { CreditCard, Plug, ShieldCheck, UserCog } from '@lucide/vue';
import { computed, onMounted, useTemplateRef } from 'vue';
import { show as billing } from '@/routes/billing';
import { index as integrations } from '@/routes/integrations/settings';
import { account, security } from '@/routes/settings';
import type { CurrentWorkspace } from '@/types';

const page = usePage();
const links = computed(() =>
    [
        {
            label: 'A sua conta',
            href: account.url(),
            component: 'Settings/Account',
            icon: UserCog,
        },
        {
            label: 'Segurança',
            href: security.url(),
            component: 'Settings/Security',
            icon: ShieldCheck,
        },
        {
            label: 'Integrações e API',
            href: integrations.url(),
            component: 'Settings/Integrations',
            icon: Plug,
        },
        {
            label: 'Plano e cobrança',
            href: billing.url(),
            component: 'Billing/Show',
            icon: CreditCard,
        },
    ].filter(
        (link) =>
            link.component !== 'Settings/Integrations' ||
            ['owner', 'administrator'].includes(
                (page.props.currentWorkspace as CurrentWorkspace | null)
                    ?.role ?? '',
            ),
    ),
);

/*
 * On a phone the tabs run off the edge: start with the open one in view, moving
 * only the strip and never the page.
 */
const strip = useTemplateRef<HTMLElement>('strip');

onMounted(() => {
    const nav = strip.value;
    const current = nav?.querySelector<HTMLElement>('[aria-current="page"]');

    if (nav && current) {
        nav.scrollLeft =
            current.offsetLeft -
            nav.offsetLeft -
            (nav.clientWidth - current.offsetWidth) / 2;
    }
});
</script>

<template>
    <nav
        ref="strip"
        aria-label="Definições da conta"
        class="-mx-4 flex [scrollbar-width:none] gap-0.5 overflow-x-auto border-b border-[var(--ui-line)] px-4 pb-2 sm:mx-0 sm:px-0"
    >
        <Link
            v-for="link in links"
            :key="link.href"
            :href="link.href"
            :aria-current="
                page.component === link.component ? 'page' : undefined
            "
            :class="[
                'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md px-2.5 text-[0.8125rem] focus-ring transition-colors pointer-coarse:h-10',
                page.component === link.component
                    ? 'bg-[var(--ui-well)] font-semibold text-[var(--ui-ink)]'
                    : 'font-medium text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]',
            ]"
        >
            <component :is="link.icon" class="size-3.5" aria-hidden="true" />
            {{ link.label }}
        </Link>
    </nav>
</template>
