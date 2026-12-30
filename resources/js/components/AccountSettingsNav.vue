<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Cable, CreditCard, Plug, ShieldCheck, UserCog } from '@lucide/vue';
import { computed } from 'vue';
import { index as agents } from '@/routes/agents';
import { show as billing } from '@/routes/billing';
import { index as integrations } from '@/routes/integrations/settings';
import { account, security } from '@/routes/settings';
import type { CurrentWorkspace } from '@/types';

const page = usePage();
const selected = computed(() =>
    page.component === 'Settings/AgentTask'
        ? 'Settings/Agents'
        : page.component,
);
const links = computed(() =>
    [
        {
            label: 'A sua conta',
            compact: 'Conta',
            href: account.url(),
            component: 'Settings/Account',
            icon: UserCog,
        },
        {
            label: 'Segurança',
            compact: 'Segurança',
            href: security.url(),
            component: 'Settings/Security',
            icon: ShieldCheck,
        },
        {
            label: 'Integrações e API',
            compact: 'API',
            href: integrations.url(),
            component: 'Settings/Integrations',
            icon: Plug,
        },
        {
            label: 'Agentes de IA',
            compact: 'Agentes',
            href: agents.url(),
            component: 'Settings/Agents',
            icon: Cable,
        },
        {
            label: 'Plano e cobrança',
            compact: 'Plano',
            href: billing.url(),
            component: 'Billing/Show',
            icon: CreditCard,
        },
    ].filter(
        (link) =>
            !['Settings/Integrations', 'Settings/Agents'].includes(
                link.component,
            ) ||
            (!page.props.impersonation &&
                ['owner', 'administrator'].includes(
                    (page.props.currentWorkspace as CurrentWorkspace | null)
                        ?.role ?? '',
                )),
    ),
);
</script>

<template>
    <nav
        aria-label="Definições da conta"
        class="flex flex-wrap justify-between gap-0.5 border-b border-[var(--ui-line)] pb-3 sm:justify-start sm:gap-1 sm:pb-4"
    >
        <Link
            v-for="link in links"
            :key="link.href"
            :href="link.href"
            :aria-current="selected === link.component ? 'page' : undefined"
            :class="[
                'inline-flex min-h-9 items-center gap-2 rounded-lg px-1 text-[0.75rem] font-medium focus-ring min-[365px]:px-1.5 min-[365px]:text-[0.8125rem] sm:px-2 sm:text-sm xl:px-3 pointer-coarse:min-h-11',
                selected === link.component
                    ? 'bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-control-shadow)]'
                    : 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)]',
            ]"
        >
            <component
                :is="link.icon"
                class="hidden size-4 sm:block"
                aria-hidden="true"
            />
            <span class="max-xl:hidden">{{ link.label }}</span
            ><span class="xl:hidden">{{ link.compact }}</span>
        </Link>
    </nav>
</template>
