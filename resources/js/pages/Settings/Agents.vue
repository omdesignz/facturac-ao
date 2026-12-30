<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Unplug,
    ArrowRight,
    ArrowUpRight,
    Check,
    ChevronDown,
    Copy,
    Plus,
    RefreshCw,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AccountSettingsNav from '@/components/AccountSettingsNav.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { agentDate } from '@/lib/agents';
import type { AgentCompany, AgentPermission } from '@/lib/agents';
import { confirmAction } from '@/lib/confirm';
import { destroy, removePermission } from '@/routes/agents';
import { show } from '@/routes/agents/tasks';
import { show as billing } from '@/routes/billing';

interface Granted {
    value: string;
    label: string;
    removes: string[];
}

interface Connection {
    id: string;
    application: string;
    mine: boolean;
    active: boolean;
    abilities: Granted[];
    expires: string;
    used: string | null;
}

const props = defineProps<{
    company: AgentCompany;
    server: string;
    enabled: boolean;
    options: AgentPermission[];
    connections: Connection[];
    pending: {
        id: string;
        application: string;
        title: string;
        expires: string;
    }[];
    activity: { application: string; tool: string; at: string }[];
}>();

const providers = [
    {
        name: 'ChatGPT',
        href: 'https://chatgpt.com/plugins',
        action: 'Abrir Plugins',
        steps: [
            'Em Plugins, escolha + e depois “Add custom MCP server”. Dê-lhe o nome Facturac e uma breve descrição.',
            'Em Connection, cole o endereço acima e escolha OAuth. Se lhe pedirem o método de registo, escolha CIMD ou DCR. Leia o aviso e crie o plugin.',
            'Ao ligar, confirme a empresa e escolha as permissões na Facturac. Instale o plugin e mencione @Facturac na conversa.',
        ],
    },
    {
        name: 'Claude',
        href: 'https://claude.ai/customize/connectors',
        action: 'Abrir conectores',
        steps: [
            'Em Connectors, escolha “+ Add” e depois “Add custom connector”. Cole o endereço acima.',
            'Confirme o nome Facturac. Escolha OAuth e o cliente do Claude (CIMD) ou “Automatic registration (DCR)”.',
            'Clique em “Connect”, confirme a empresa e escolha as permissões na Facturac. Active o conector na conversa.',
        ],
    },
    {
        name: 'Outro agente',
        href: '',
        action: '',
        steps: [
            'Adicione um servidor MCP remoto com o nome Facturac e cole o endereço acima.',
            'Seleccione Streamable HTTP, OAuth com registo dinâmico (DCR) e PKCE S256. O agente deve abrir a Facturac no navegador.',
            'Confira o domínio de retorno e a empresa. Escolha só as permissões necessárias e autorize a ligação.',
        ],
    },
];
const examples = [
    { key: 'sales_summary', text: 'Quanto facturámos este mês?' },
    { key: 'outstanding_invoices', text: 'Quais são as facturas em atraso?' },
    { key: 'low_stock', text: 'Que artigos precisam de reposição?' },
    {
        key: 'compare_purchase_prices',
        text: 'A quem comprámos papel A4 e a que preço?',
    },
    { key: 'prepare_quote', text: 'Prepara um orçamento para eu rever.' },
];
const prompts = computed(() =>
    examples
        .flatMap((example) => {
            const permission = props.options.find(
                (item) => item.value === example.key,
            );

            return permission ? [{ ...example, label: permission.label }] : [];
        })
        .slice(0, 4),
);
const provider = ref(providers[0]);
const setup = ref(false);
const copied = ref(false);
const manual = ref(false);
const refreshing = ref(false);
const removing = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;
onMounted(() => document.addEventListener('visibilitychange', refreshOnReturn));
onBeforeUnmount(() => {
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', refreshOnReturn);
});

function refreshOnReturn(): void {
    if (
        document.visibilityState === 'visible' &&
        !removing.value &&
        !refreshing.value
    ) {
        refresh();
    }
}

async function copyServer(): Promise<void> {
    manual.value = false;

    try {
        await navigator.clipboard.writeText(props.server);
        copied.value = true;
        clearTimeout(timer);
        timer = setTimeout(() => (copied.value = false), 2200);
    } catch {
        manual.value = true;
    }
}

function refresh(): void {
    refreshing.value = true;
    router.reload({ onFinish: () => (refreshing.value = false) });
}

async function remove(
    connection: Connection,
    permission: Granted,
): Promise<void> {
    const removed = connection.abilities
        .filter((item) => permission.removes.includes(item.value))
        .map((item) => item.label);

    if (
        removing.value ||
        !(await confirmAction({
            title: 'Retirar acesso a ' + permission.label + '?',
            message:
                'A aplicação ' +
                connection.application +
                ' perde o acesso a ' +
                removed.join(', ') +
                '. As propostas associadas serão canceladas. Para recuperar este acesso terá de autorizar uma nova ligação.',
            confirmLabel: 'Retirar acesso',
            tone: 'danger',
        }))
    ) {
        return;
    }

    removing.value = connection.id;
    router.delete(
        removePermission.url({
            connection: connection.id,
            ability: permission.value,
        }),
        {
            preserveScroll: true,
            onFinish: () => (removing.value = ''),
        },
    );
}

async function disconnect(connection: Connection): Promise<void> {
    if (
        removing.value ||
        !(await confirmAction({
            title: 'Revogar o acesso de ' + connection.application + '?',
            message:
                'A ligação a ' +
                props.company.name +
                ' termina de imediato. As propostas pendentes desta ligação serão canceladas. Os registos já guardados mantêm-se.',
            confirmLabel: 'Revogar acesso',
            tone: 'danger',
        }))
    ) {
        return;
    }

    removing.value = connection.id;
    router.delete(destroy.url(connection.id), {
        preserveScroll: true,
        onFinish: () => (removing.value = ''),
    });
}
</script>

<template>
    <AppLayout>
        <Head title="Agentes de IA" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div
                class="page-shell space-y-7 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
            >
                <AccountSettingsNav />
                <FlashBanner />
                <header
                    class="flex flex-wrap items-start justify-between gap-4"
                >
                    <div class="min-w-0">
                        <p
                            class="text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-3)]"
                        >
                            {{ company.name }} · NIF {{ company.nif }}
                        </p>
                        <h1
                            class="mt-1 text-[1.375rem]/7 font-[650] tracking-[-0.025em] text-[var(--ui-ink)]"
                        >
                            Agentes de IA
                        </h1>
                        <p class="mt-1.5 max-w-lg text-pretty">
                            Escolha o que cada agente pode consultar ou preparar
                            para esta empresa.
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <AppButton
                            :disabled="refreshing"
                            variant="quiet"
                            @click="refresh"
                        >
                            <RefreshCw
                                class="size-3.5"
                                :class="{
                                    'motion-safe:animate-spin': refreshing,
                                }"
                                aria-hidden="true"
                            />Actualizar
                        </AppButton>
                        <AppButton
                            v-if="enabled && connections.length"
                            variant="ink"
                            :aria-expanded="setup"
                            aria-controls="agent-setup"
                            @click="setup = !setup"
                        >
                            <Plus
                                v-if="!setup"
                                class="size-4"
                                aria-hidden="true"
                            />{{ setup ? 'Fechar' : 'Ligar agente' }}
                        </AppButton>
                    </div>
                </header>

                <section
                    v-if="pending.length"
                    aria-labelledby="pending"
                    class="rounded-xl border border-[var(--ui-line)]"
                >
                    <h2
                        id="pending"
                        class="px-4 pt-4 text-[0.9375rem] font-semibold text-[var(--ui-ink)] sm:px-5"
                    >
                        Para rever · {{ pending.length }}
                    </h2>
                    <div class="divide-y divide-[var(--ui-line)]">
                        <Link
                            v-for="task in pending"
                            :key="task.id"
                            :href="show.url(task.id)"
                            class="flex items-center justify-between gap-3 rounded-lg px-4 py-3.5 focus-ring hover:bg-[var(--ui-wash)] sm:px-5"
                        >
                            <span class="min-w-0">
                                <span
                                    class="block font-medium wrap-anywhere text-[var(--ui-ink)]"
                                    >{{ task.title }} ·
                                    {{ task.application }}</span
                                >
                                <span
                                    class="block text-xs/5 text-[var(--ui-ink-3)]"
                                    >Até {{ agentDate(task.expires) }}</span
                                >
                            </span>
                            <span
                                class="inline-flex items-center gap-1.5 font-medium text-blue-700 dark:text-blue-400"
                                >Rever
                                <ArrowRight class="size-3.5" aria-hidden="true"
                            /></span>
                        </Link>
                    </div>
                </section>

                <div
                    v-if="!enabled"
                    class="rounded-xl bg-[var(--ui-wash)] px-4 py-4"
                    role="status"
                >
                    <p class="font-semibold text-[var(--ui-ink)]">
                        Novas ligações indisponíveis
                    </p>
                    <p class="mt-1">
                        Confirme a configuração da empresa e se o plano inclui
                        integrações. Pode revogar os acessos existentes a
                        qualquer momento.
                    </p>
                    <AppButton class="mt-3" :href="billing.url()" size="sm"
                        >Ver plano</AppButton
                    >
                </div>

                <section
                    v-else-if="setup || !connections.length"
                    id="agent-setup"
                    class="grid min-w-0 gap-7 xl:grid-cols-[minmax(0,1.55fr)_minmax(15rem,1fr)] xl:gap-10"
                    aria-label="Ligar um agente"
                >
                    <div class="min-w-0">
                        <div
                            class="mb-5 inline-flex max-w-full gap-0.5 rounded-[9px] bg-[var(--ui-wash)] p-1"
                            role="group"
                            aria-label="Escolher aplicação"
                        >
                            <button
                                v-for="item in providers"
                                :key="item.name"
                                type="button"
                                class="min-h-8 rounded-md px-2.5 text-[0.8125rem] font-medium focus-ring sm:px-3 pointer-coarse:min-h-11"
                                :class="
                                    provider.name === item.name
                                        ? 'bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-control-shadow)]'
                                        : 'hover:text-[var(--ui-ink)]'
                                "
                                :aria-pressed="provider.name === item.name"
                                @click="provider = item"
                            >
                                {{ item.name }}
                            </button>
                        </div>
                        <h2
                            class="mb-2 text-sm font-semibold text-[var(--ui-ink)]"
                        >
                            Endereço do servidor MCP
                        </h2>
                        <div
                            class="flex items-center justify-between gap-2 rounded-lg border border-[var(--ui-line)] py-1.5 pr-1.5 pl-3"
                        >
                            <code
                                class="min-w-0 text-[0.8125rem] wrap-anywhere text-[var(--ui-ink)] select-all"
                                >{{ server }}</code
                            >
                            <AppButton
                                size="sm"
                                variant="quiet"
                                @click="copyServer"
                            >
                                <Check
                                    v-if="copied"
                                    class="size-4 text-[var(--ui-positive)]"
                                    aria-hidden="true"
                                />
                                <Copy
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                <span aria-live="polite">{{
                                    copied ? 'Copiado' : 'Copiar'
                                }}</span>
                            </AppButton>
                        </div>
                        <p v-if="manual" role="status" class="mt-1.5 text-xs">
                            Seleccione o endereço e copie-o manualmente.
                        </p>
                        <ol class="mt-5 space-y-4">
                            <li
                                v-for="(step, i) of provider.steps"
                                :key="step"
                                class="flex gap-3 text-pretty"
                            >
                                <span
                                    aria-hidden="true"
                                    class="flex size-[1.375rem] shrink-0 items-center justify-center rounded-full bg-[var(--ui-wash)] text-xs font-medium text-[var(--ui-ink)] tabular-nums"
                                    >{{ i + 1 }}</span
                                >
                                <span>{{ step }}</span>
                            </li>
                        </ol>
                        <AppButton
                            v-if="provider.href"
                            class="mt-5"
                            variant="ink"
                            external
                            :href="provider.href"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            {{ provider.action }}
                            <ArrowUpRight class="size-4" aria-hidden="true" />
                        </AppButton>
                        <p class="mt-3 text-xs/5 text-[var(--ui-ink-3)]">
                            A disponibilidade depende da conta e das permissões
                            no agente. Depois de autorizar, volte aqui para
                            rever o acesso.
                        </p>
                    </div>
                    <aside
                        class="min-w-0 border-t border-[var(--ui-line)] pt-6 xl:border-t-0 xl:border-l xl:pt-1 xl:pl-8"
                    >
                        <h2
                            class="text-[0.9375rem] font-semibold tracking-[-0.012em] text-[var(--ui-ink)]"
                        >
                            Experimente na conversa
                        </h2>
                        <p
                            class="mt-1.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                        >
                            Cada exemplo indica o acesso necessário.
                        </p>
                        <ul class="mt-2 divide-y divide-[var(--ui-line)]">
                            <li
                                v-for="example in prompts"
                                :key="example.key"
                                class="py-3"
                            >
                                <p class="text-pretty text-[var(--ui-ink)]">
                                    {{ example.text }}
                                </p>
                                <p class="mt-1 text-xs text-[var(--ui-ink-3)]">
                                    {{ example.label }}
                                </p>
                            </li>
                        </ul>
                        <div
                            class="mt-4 flex gap-2.5 rounded-lg bg-[var(--ui-wash)] p-3.5 text-[0.8125rem]/5"
                        >
                            <ShieldCheck
                                class="mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <p>
                                Nunca partilhe a palavra-passe ou a chave AGT na
                                conversa. O agente recebe apenas os dados que
                                autorizar e não pode emitir documentos, decidir
                                na AGT, pagar, movimentar stock ou convidar
                                pessoas.
                            </p>
                        </div>
                    </aside>
                </section>

                <section
                    aria-labelledby="connections"
                    class="border-t border-[var(--ui-line)] pt-6"
                >
                    <h2
                        id="connections"
                        class="text-[0.9375rem] font-semibold tracking-[-0.012em] text-[var(--ui-ink)]"
                    >
                        Ligações da empresa · {{ connections.length }}
                    </h2>
                    <EmptyState
                        v-if="!connections.length"
                        size="inline"
                        :icon="Unplug"
                        title="Nenhum agente tem acesso a esta empresa."
                    />
                    <div v-else class="mt-1 divide-y divide-[var(--ui-line)]">
                        <article
                            v-for="connection in connections"
                            :key="connection.id"
                            class="flex flex-wrap items-start justify-between gap-3 py-4"
                        >
                            <div class="min-w-0">
                                <h3
                                    class="flex flex-wrap items-center gap-2 font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                >
                                    <span class="min-w-0">{{
                                        connection.application
                                    }}</span>
                                    <span
                                        :class="
                                            connection.active
                                                ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                                                : 'bg-[var(--ui-wash)] text-[var(--ui-ink-2)]'
                                        "
                                        class="rounded-md px-1.5 py-0.5 text-xs font-medium"
                                        >{{
                                            connection.active
                                                ? 'Activa'
                                                : 'Suspensa'
                                        }}</span
                                    >
                                </h3>
                                <p
                                    class="mt-1 text-xs/5 text-[var(--ui-ink-3)]"
                                >
                                    {{
                                        connection.mine
                                            ? 'Autorizada por si'
                                            : 'Autorizada por outro gestor'
                                    }}
                                    · Expira a
                                    {{ agentDate(connection.expires) }}
                                </p>
                                <p class="text-xs/5 text-[var(--ui-ink-3)]">
                                    {{
                                        connection.used
                                            ? 'Último acesso a ' +
                                              agentDate(connection.used)
                                            : 'Ainda sem pedidos'
                                    }}
                                </p>
                                <details class="group mt-2">
                                    <summary
                                        class="inline-flex cursor-pointer list-none items-center gap-1.5 rounded font-medium text-[var(--ui-ink)] focus-ring"
                                    >
                                        {{
                                            connection.abilities.length === 1
                                                ? '1 permissão'
                                                : connection.abilities.length +
                                                  ' permissões'
                                        }}<ChevronDown
                                            class="size-3.5 group-open:rotate-180"
                                            aria-hidden="true"
                                        />
                                    </summary>
                                    <ul class="mt-2 space-y-1">
                                        <li
                                            v-for="ability in connection.abilities"
                                            :key="ability.value"
                                            class="flex items-center justify-between gap-2"
                                        >
                                            <span
                                                class="flex items-center gap-2"
                                            >
                                                <Check
                                                    class="size-3.5 shrink-0"
                                                    aria-hidden="true"
                                                />
                                                {{ ability.label }}
                                            </span>
                                            <AppButton
                                                v-if="
                                                    connection.abilities
                                                        .length > 1
                                                "
                                                variant="quiet"
                                                size="xs"
                                                :aria-label="
                                                    'Retirar acesso a ' +
                                                    ability.label
                                                "
                                                :disabled="Boolean(removing)"
                                                @click="
                                                    remove(connection, ability)
                                                "
                                                >Retirar</AppButton
                                            >
                                        </li>
                                    </ul>
                                </details>
                            </div>
                            <AppButton
                                variant="outline"
                                size="sm"
                                :disabled="Boolean(removing)"
                                :aria-label="
                                    'Revogar acesso de ' +
                                    connection.application
                                "
                                @click="disconnect(connection)"
                                >Revogar acesso</AppButton
                            >
                        </article>
                    </div>
                </section>
                <section
                    v-if="activity.length"
                    aria-labelledby="activity"
                    class="border-t border-[var(--ui-line)] pt-6"
                >
                    <h2
                        id="activity"
                        class="text-[0.9375rem] font-semibold tracking-[-0.012em] text-[var(--ui-ink)]"
                    >
                        Actividade recente
                    </h2>
                    <ul class="mt-2 divide-y divide-[var(--ui-line)]">
                        <li
                            v-for="(event, i) in activity"
                            :key="i"
                            class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3"
                        >
                            <span class="min-w-0 wrap-anywhere"
                                ><strong
                                    class="font-medium text-[var(--ui-ink)]"
                                    >{{ event.tool }}</strong
                                >
                                · {{ event.application }}</span
                            >
                            <time
                                class="text-xs text-[var(--ui-ink-3)] tabular-nums"
                                :datetime="event.at"
                                >{{ agentDate(event.at) }}</time
                            >
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
