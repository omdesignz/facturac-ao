<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Ban,
    BellRing,
    BellOff,
    CircleDot,
    LifeBuoy,
    LoaderCircle,
    Pencil,
    Clock3,
    History,
    Mail,
    ShieldCheck,
    ShieldAlert,
    UserRoundSearch,
} from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SearchField from '@/components/SearchField.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { plural } from '@/lib/plural';
import { useRegisterSearch } from '@/lib/use-register-search';
import { index as support } from '@/routes/support';
import { store as startImpersonation } from '@/routes/support/impersonation';

interface SupportUser {
    id: number;
    name: string;
    email: string;
    workspace: string | null;
    email_verified: boolean;
    last_impersonated_at: string | null;
}

interface PastSession {
    public_id: string;
    impersonator: string;
    subject: string;
    subject_email: string;
    reason: string;
    ip_address: string | null;
    started_at: string;
    subject_notified: boolean;
    ended_at: string | null;
    ended_by: string | null;
    duration_seconds: number | null;
    writes: number;
    blocked: number;
    open: boolean;
}

const props = defineProps<{
    filters: { search: string };
    results: SupportUser[];
    sessions: PastSession[];
    maxMinutes: number;
    reasonMinLength: number;
}>();

const search = ref(props.filters.search);
const dialogOpen = ref(false);
const target = ref<SupportUser | null>(null);

useRegisterSearch(search, () => {
    router.get(
        support.url(),
        { search: search.value.trim() || undefined },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['results', 'filters'],
        },
    );
});

const form = useForm({ reason: '' });

function openStart(user: SupportUser): void {
    target.value = user;
    form.reset();
    form.clearErrors();
    dialogOpen.value = true;
}

function submit(): void {
    if (target.value === null) {
        return;
    }

    form.post(startImpersonation.url({ user: target.value.id }), {
        preserveScroll: true,
    });
}

const dateFormatter = new Intl.DateTimeFormat('pt-PT', {
    dateStyle: 'short',
    timeStyle: 'short',
});

function formatMoment(value: string): string {
    return dateFormatter.format(new Date(value));
}

function formatDuration(seconds: number | null): string {
    if (seconds === null) {
        return '—';
    }

    const minutes = Math.floor(seconds / 60);

    return minutes > 0 ? `${minutes} min` : `${seconds} s`;
}

const endedByLabel: Record<string, string> = {
    support: 'Encerrada pelo técnico',
    expired: 'Terminou por tempo',
};
</script>

<template>
    <AppLayout>
        <Head title="Apoio ao cliente" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Atendimento"
                    title="Apoio ao cliente"
                    description="Localize a conta do cliente para investigar o problema que comunicou."
                />
                <div
                    class="grid items-start gap-5 md:grid-cols-[minmax(0,1.7fr)_minmax(17rem,1fr)]"
                >
                    <section
                        class="min-w-0 overflow-hidden rounded-2xl surface"
                        aria-labelledby="support-search-title"
                    >
                        <div class="p-5">
                            <h2
                                id="support-search-title"
                                class="mb-3 text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                            >
                                Procurar cliente
                            </h2>
                            <SearchField
                                v-model="search"
                                label="Procurar cliente"
                                placeholder="Email ou nome do cliente"
                                class="md:w-full!"
                            />
                        </div>
                        <div aria-live="polite">
                            <div
                                v-if="search.trim() !== filters.search"
                                class="flex items-center justify-center gap-2 px-4 py-12 text-sm text-[var(--ui-ink-3)]"
                            >
                                <LoaderCircle
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                A procurar contas…
                            </div>
                            <div
                                v-else-if="!filters.search || !results.length"
                                class="flex flex-col items-center gap-2 px-5 pt-4 pb-9 text-center"
                            >
                                <span
                                    class="grid size-12 place-items-center rounded-2xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]"
                                >
                                    <UserRoundSearch
                                        class="size-6"
                                        :stroke-width="1.7"
                                        aria-hidden="true"
                                    />
                                </span>
                                <h3
                                    class="mt-1 text-[0.875rem] font-semibold tracking-[-0.012em] text-[var(--ui-ink)]"
                                >
                                    {{
                                        filters.search
                                            ? 'Não encontrámos esta conta'
                                            : 'Identifique a conta'
                                    }}
                                </h3>
                                <p
                                    class="max-w-[21rem] text-[0.8125rem]/5 wrap-anywhere text-[var(--ui-ink-3)]"
                                >
                                    {{
                                        filters.search
                                            ? 'Confirme o endereço de email ou experimente parte do nome.'
                                            : 'Use o email do pedido de apoio para distinguir clientes com nomes parecidos.'
                                    }}
                                </p>
                            </div>
                            <ul
                                v-else
                                class="divide-y divide-[var(--ui-line)] border-t border-[var(--ui-line)]"
                            >
                                <li
                                    v-for="user in results"
                                    :key="user.id"
                                    class="flex flex-wrap items-center gap-3 p-4 sm:px-5"
                                >
                                    <EntityAvatar :name="user.name" />
                                    <div
                                        class="min-w-[min(100%,9rem)] flex-1 text-[0.8125rem]/5 wrap-anywhere text-[var(--ui-ink-2)]"
                                    >
                                        <p
                                            class="font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{ user.name }}
                                        </p>
                                        <p>{{ user.email }}</p>
                                        <p
                                            v-if="user.workspace"
                                            class="text-xs text-[var(--ui-ink-3)]"
                                        >
                                            {{ user.workspace }}
                                        </p>
                                        <p
                                            v-if="user.last_impersonated_at"
                                            class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                        >
                                            Último diagnóstico
                                            {{
                                                formatMoment(
                                                    user.last_impersonated_at,
                                                )
                                            }}
                                        </p>
                                    </div>
                                    <AppButton
                                        size="sm"
                                        class="max-sm:w-full"
                                        @click="openStart(user)"
                                    >
                                        <LifeBuoy
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Diagnosticar<span class="sr-only">
                                            {{ user.name }}</span
                                        >
                                    </AppButton>
                                </li>
                            </ul>
                        </div>
                    </section>
                    <aside
                        class="min-w-0 rounded-2xl border border-[var(--ui-line)] p-5 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                    >
                        <h2
                            class="flex items-center gap-2 text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                        >
                            <ShieldCheck
                                class="size-[1.125rem] text-[var(--ui-positive)]"
                                aria-hidden="true"
                            />
                            Antes de entrar
                        </h2>
                        <ul
                            class="mt-4 grid gap-3.5 [&_svg]:mt-0.5 [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-[var(--ui-ink-3)]"
                        >
                            <li class="flex gap-2.5">
                                <Clock3 aria-hidden="true" /><span
                                    >Cada sessão fica registada e dura até
                                    <strong class="font-semibold"
                                        >{{ maxMinutes }} minutos</strong
                                    >.</span
                                >
                            </li>
                            <li class="flex gap-2.5">
                                <Mail aria-hidden="true" /><span
                                    >O cliente recebe um email com o motivo
                                    assim que entrar.</span
                                >
                            </li>
                            <li class="flex gap-2.5">
                                <ShieldAlert aria-hidden="true" /><span
                                    >Vai aceder a dados reais. A emissão de
                                    documentos, os pagamentos e as alterações de
                                    credenciais ficam bloqueados.</span
                                >
                            </li>
                        </ul>
                    </aside>
                </div>
                <section class="overflow-hidden rounded-2xl surface">
                    <header
                        class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--ui-line)] px-5 py-4"
                    >
                        <h2
                            class="flex items-center gap-2.5 text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                        >
                            <History
                                class="size-[1.125rem] text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            Sessões recentes
                        </h2>
                        <p
                            v-if="sessions.length"
                            class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                        >
                            Últimas 25 sessões
                        </p>
                    </header>
                    <div
                        v-if="sessions.length === 0"
                        class="px-5 py-10 text-center text-[0.8125rem] text-[var(--ui-ink-3)]"
                    >
                        Ainda não houve nenhuma sessão de diagnóstico.
                    </div>
                    <div v-else class="overflow-x-auto">
                        <DataTable
                            ><template #head>
                                <th>Cliente</th>
                                <th>Técnico</th>
                                <th>Motivo</th>
                                <th>Início</th>
                                <th>Aviso</th>
                                <th>Duração</th>
                                <th>Alterações</th>
                            </template>
                            <tr
                                v-for="session in sessions"
                                :key="session.public_id"
                            >
                                <td class="align-top">
                                    <p
                                        class="font-medium text-zinc-950 dark:text-white"
                                    >
                                        {{ session.subject }}
                                    </p>
                                    <p
                                        class="text-xs text-zinc-500 dark:text-zinc-400"
                                    >
                                        {{ session.subject_email }}
                                    </p>
                                </td>
                                <td
                                    class="align-top text-zinc-700 dark:text-zinc-300"
                                >
                                    {{ session.impersonator }}
                                    <p
                                        v-if="session.ip_address"
                                        class="text-xs text-zinc-400 dark:text-zinc-500"
                                    >
                                        {{ session.ip_address }}
                                    </p>
                                </td>
                                <td
                                    class="max-w-xs align-top text-zinc-600 dark:text-zinc-400"
                                >
                                    {{ session.reason }}
                                </td>
                                <td
                                    class="align-top whitespace-nowrap text-zinc-600 tabular-nums dark:text-zinc-400"
                                >
                                    {{ formatMoment(session.started_at) }}
                                </td>
                                <td class="align-top">
                                    <span
                                        v-if="session.subject_notified"
                                        class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700 dark:text-emerald-300"
                                        title="O cliente recebeu o email de aviso"
                                    >
                                        <BellRing
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Avisado
                                    </span>
                                    <span
                                        v-else
                                        class="inline-flex items-center gap-1.5 text-xs font-medium text-amber-700 dark:text-amber-300"
                                        title="O email de aviso ainda não saiu"
                                    >
                                        <BellOff
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Por enviar
                                    </span>
                                </td>
                                <td class="align-top">
                                    <span
                                        v-if="session.open"
                                        class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-400/10 dark:text-emerald-300"
                                    >
                                        <CircleDot
                                            class="size-3"
                                            aria-hidden="true"
                                        />
                                        A decorrer
                                    </span>
                                    <template v-else>
                                        <span
                                            class="whitespace-nowrap text-zinc-700 tabular-nums dark:text-zinc-300"
                                        >
                                            {{
                                                formatDuration(
                                                    session.duration_seconds,
                                                )
                                            }}
                                        </span>
                                        <p
                                            v-if="session.ended_by"
                                            class="text-xs text-zinc-400 dark:text-zinc-500"
                                        >
                                            {{
                                                endedByLabel[
                                                    session.ended_by
                                                ] ?? session.ended_by
                                            }}
                                        </p>
                                    </template>
                                </td>
                                <td class="align-top">
                                    <span
                                        class="inline-flex items-center gap-1.5 text-zinc-700 tabular-nums dark:text-zinc-300"
                                    >
                                        <Pencil
                                            class="size-3.5 text-zinc-400"
                                            aria-hidden="true"
                                        />
                                        {{ session.writes }}
                                    </span>
                                    <p
                                        v-if="session.blocked > 0"
                                        class="mt-1 inline-flex items-center gap-1.5 text-xs text-amber-700 dark:text-amber-300"
                                    >
                                        <Ban
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        {{
                                            plural(
                                                session.blocked,
                                                'bloqueada',
                                                'bloqueadas',
                                            )
                                        }}
                                    </p>
                                </td>
                            </tr>
                        </DataTable>
                    </div>
                </section>
            </div>
        </div>

        <RecordDialog
            eyebrow="Apoio ao cliente"
            :open="dialogOpen"
            :title="`Diagnosticar a conta de ${target?.name ?? ''}`"
            description="O motivo fica no registo permanente e é enviado ao cliente por email. Escreva o que precisa de reproduzir."
            @close="dialogOpen = false"
        >
            <form class="space-y-5" @submit.prevent="submit">
                <div
                    v-if="target"
                    class="flex items-center gap-3 rounded-xl bg-[var(--ui-wash)] p-3 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                >
                    <EntityAvatar :name="target.name" />
                    <div class="min-w-0 wrap-anywhere">
                        <p class="font-semibold text-[var(--ui-ink)]">
                            {{ target.email }}
                        </p>
                        <p v-if="target.workspace">{{ target.workspace }}</p>
                    </div>
                </div>
                <FormField
                    class="space-y-2"
                    for="impersonation-reason"
                    label="Motivo"
                    :error="form.errors.reason"
                    #default="{ validation }"
                >
                    <textarea
                        v-bind="validation"
                        id="impersonation-reason"
                        v-model="form.reason"
                        rows="3"
                        :minlength="reasonMinLength"
                        placeholder="Ex.: cliente não consegue guardar o rascunho da factura FT 2026/14."
                        class="block form-input"
                    />
                </FormField>

                <div
                    class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end"
                >
                    <AppButton variant="outline" @click="dialogOpen = false">
                        Cancelar
                    </AppButton>
                    <AppButton
                        variant="ink"
                        type="submit"
                        :disabled="form.processing"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        Começar sessão
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
