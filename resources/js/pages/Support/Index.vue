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
    Search,
    ShieldAlert,
    UserRoundSearch,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { plural } from '@/lib/plural';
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

let searchTimer: ReturnType<typeof setTimeout> | undefined;

watch(search, (value) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        router.get(
            '/support',
            { search: value || undefined },
            {
                preserveState: true,
                replace: true,
                only: ['results', 'filters'],
            },
        );
    }, 300);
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
        <Head title="Apoio" />

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <header>
                    <p class="sr-only">Interno</p>
                    <h1
                        class="text-[1.375rem] leading-[1.2] font-[650] tracking-[-0.025em] text-balance text-[var(--ui-ink)]"
                    >
                        Apoio ao cliente
                    </h1>
                    <p
                        class="mt-1.5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        Entre na conta de um cliente para reproduzir o problema
                        que ele descreveu. Cada sessão dura no máximo
                        {{ maxMinutes }} minutos, fica registada com o motivo
                        que escrever, e as operações irreversíveis continuam
                        bloqueadas. O cliente é avisado por email assim que
                        entrar.
                    </p>
                </header>

                <div class="flex items-start gap-3 notice notice-warning">
                    <ShieldAlert
                        class="mt-0.5 size-5 shrink-0"
                        aria-hidden="true"
                    />
                    <p>
                        Está a ver dados reais de um cliente. Ele recebe um
                        email com o motivo que escrever, por isso escreva-o a
                        pensar em quem o vai ler. Emitir documentos, mexer em
                        pagamentos ou alterar credenciais fica bloqueado — para
                        isso, oriente o cliente.
                    </p>
                </div>

                <div class="overflow-hidden rounded-2xl surface">
                    <div class="border-b border-[var(--ui-line)] p-4">
                        <label class="relative block w-full sm:max-w-md">
                            <span class="sr-only">Procurar cliente</span>
                            <Search
                                class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            <input
                                v-model="search"
                                type="search"
                                placeholder="Email ou nome do cliente"
                                class="w-full rounded-xl border-0 bg-[var(--ui-head)] py-2.5 pr-3 pl-9 text-sm text-[var(--ui-ink)] ring-1 ring-[var(--ui-line)] focus-ring ring-inset placeholder:text-[var(--ui-ink-3)]"
                            />
                        </label>
                    </div>

                    <div
                        v-if="filters.search === ''"
                        class="flex flex-col items-center gap-2 px-4 py-12 text-center"
                    >
                        <UserRoundSearch
                            class="size-8 text-[var(--ui-ink-3)]"
                            aria-hidden="true"
                        />
                        <p class="text-sm/6 text-[var(--ui-ink-3)]">
                            Procure pelo email que o cliente usou para o
                            contactar.
                        </p>
                    </div>

                    <div
                        v-else-if="results.length === 0"
                        class="px-4 py-12 text-center text-sm/6 text-[var(--ui-ink-3)]"
                    >
                        Nenhuma conta corresponde a “{{ filters.search }}”.
                    </div>

                    <ul v-else class="divide-y divide-[var(--ui-line)]">
                        <li
                            v-for="user in results"
                            :key="user.id"
                            class="flex flex-wrap items-center gap-x-4 gap-y-2 p-4"
                        >
                            <div class="min-w-0 flex-1">
                                <p
                                    class="truncate text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    {{ user.name }}
                                </p>
                                <p
                                    class="truncate text-sm text-[var(--ui-ink-3)]"
                                >
                                    {{ user.email }}
                                    <span v-if="user.workspace">
                                        · {{ user.workspace }}</span
                                    >
                                </p>
                            </div>

                            <span
                                v-if="user.last_impersonated_at"
                                class="text-xs text-[var(--ui-ink-3)]"
                            >
                                Último diagnóstico
                                {{ formatMoment(user.last_impersonated_at) }}
                            </span>

                            <AppButton variant="ink" @click="openStart(user)">
                                <LifeBuoy class="size-4" aria-hidden="true" />
                                Diagnosticar
                            </AppButton>
                        </li>
                    </ul>
                </div>

                <section class="overflow-hidden rounded-2xl surface">
                    <header class="border-b border-[var(--ui-line)] p-4">
                        <h2 class="text-sm font-semibold text-[var(--ui-ink)]">
                            Sessões recentes
                        </h2>
                        <p class="mt-1 text-sm/6 text-[var(--ui-ink-3)]">
                            O registo completo fica no histórico de actividade;
                            aqui ficam as últimas 25.
                        </p>
                    </header>

                    <div
                        v-if="sessions.length === 0"
                        class="px-4 py-12 text-center text-sm/6 text-[var(--ui-ink-3)]"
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
                                    <p class="font-medium text-[var(--ui-ink)]">
                                        {{ session.subject }}
                                    </p>
                                    <p class="text-xs text-[var(--ui-ink-3)]">
                                        {{ session.subject_email }}
                                    </p>
                                </td>
                                <td class="align-top text-[var(--ui-ink-2)]">
                                    {{ session.impersonator }}
                                    <p
                                        v-if="session.ip_address"
                                        class="text-xs text-[var(--ui-ink-3)]"
                                    >
                                        {{ session.ip_address }}
                                    </p>
                                </td>
                                <td
                                    class="max-w-xs align-top text-[var(--ui-ink-2)]"
                                >
                                    {{ session.reason }}
                                </td>
                                <td
                                    class="align-top whitespace-nowrap text-[var(--ui-ink-2)] tabular-nums"
                                >
                                    {{ formatMoment(session.started_at) }}
                                </td>
                                <td class="align-top">
                                    <span
                                        v-if="session.subject_notified"
                                        class="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ui-positive)]"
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
                                        class="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ui-warning)]"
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
                                        class="inline-flex items-center gap-1.5 rounded-lg bg-[var(--ui-positive-wash)] px-2 py-1 text-xs font-medium text-[var(--ui-positive)]"
                                    >
                                        <CircleDot
                                            class="size-3"
                                            aria-hidden="true"
                                        />
                                        A decorrer
                                    </span>
                                    <template v-else>
                                        <span
                                            class="whitespace-nowrap text-[var(--ui-ink-2)] tabular-nums"
                                        >
                                            {{
                                                formatDuration(
                                                    session.duration_seconds,
                                                )
                                            }}
                                        </span>
                                        <p
                                            v-if="session.ended_by"
                                            class="text-xs text-[var(--ui-ink-3)]"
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
                                        class="inline-flex items-center gap-1.5 text-[var(--ui-ink-2)] tabular-nums"
                                    >
                                        <Pencil
                                            class="size-3.5 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        {{ session.writes }}
                                    </span>
                                    <p
                                        v-if="session.blocked > 0"
                                        class="mt-1 inline-flex items-center gap-1.5 text-xs text-[var(--ui-warning)]"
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
                <FormField
                    class="space-y-2"
                    for="impersonation-reason"
                    label="Motivo"
                    :error="form.errors.reason"
                >
                    <textarea
                        id="impersonation-reason"
                        v-model="form.reason"
                        rows="3"
                        :minlength="reasonMinLength"
                        placeholder="Ex.: cliente não consegue guardar o rascunho da factura FT 2026/14."
                        class="w-full rounded-xl border-0 bg-[var(--surface-raised)] px-3 py-2.5 text-sm text-[var(--ui-ink)] ring-1 ring-[var(--ui-line)] focus-ring ring-inset placeholder:text-[var(--ui-ink-3)]"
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
