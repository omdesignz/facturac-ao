<script setup lang="ts">
import { Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    BadgeCheck,
    ChevronRight,
    CircleAlert,
    Clock3,
    Fingerprint,
    Inbox,
    LoaderCircle,
    RefreshCw,
    Send,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SearchField from '@/components/SearchField.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useRegisterSearch } from '@/lib/use-register-search';
import { inbox } from '@/routes/agt';
import { index, refresh } from '@/routes/agt/submissions';
import type { Register } from '@/types/register';

type SubmissionStatus =
    | 'pending'
    | 'sending'
    | 'retrying'
    | 'received'
    | 'processing'
    | 'valid'
    | 'invalid'
    | 'rejected'
    | 'cancelled'
    | 'failed'
    | 'unknown';

interface Submission {
    public_id: string;
    status: SubmissionStatus;
    status_label: string;
    document_no: string;
    document_type: string;
    customer_name: string;
    gross_total: string;
    currency_code: string;
    request_id: string | null;
    attempt_count: number;
    safe_message: string;
    agt_operational: { observed_at: string | null };
    created_at: string;
    updated_at: string;
}

interface SubmissionAttempt {
    id: number;
    operation: string;
    operation_label: string;
    attempt_number: number;
    http_status: number | null;
    result_code: string | null;
    error_codes: string[];
    safe_message: string;
    request_body_sha256: string;
    response_body_sha256: string | null;
    started_at: string;
}

interface FiscalEvent {
    id: number;
    type: string;
    label: string;
    agt_document_status: string | null;
    safe_context: Record<string, unknown>;
    occurred_at: string;
}

interface SelectedSubmission extends Submission {
    submission_uuid: string;
    schema_version: string;
    request_body_sha256: string;
    last_response_body_sha256: string | null;
    last_http_status: number | null;
    last_result_code: string | null;
    last_error_codes: string[];
    series_code: string | null;
    issue_sequence: number | null;
    issued_at: string | null;
    received_at: string | null;
    completed_at: string | null;
    attempts: SubmissionAttempt[];
    events: FiscalEvent[];
}

const props = defineProps<{
    deviceStatus: { company: string; submission: string } | null;
    summary: {
        total: number;
        active: number;
        attention: number;
        valid: number;
    };
    submissions: Register<Submission>;
    filters: { status: Filter; search: string };
    selected: SelectedSubmission | null;
    permissions: { refresh: boolean };
    guardrails: {
        raw_payloads_exposed: boolean;
        maximum_visible_records: number;
    };
}>();

type Filter = 'all' | 'active' | 'valid' | 'attention';

const page = usePage();
const inspectorBeside = useMediaQuery('(min-width: 80rem)');
const inspecting = ref(false);
const term = ref(props.filters.search);
const filters = computed<
    { value: Filter; label: string; count: number; attention?: boolean }[]
>(() => [
    { value: 'all', label: 'Todas', count: props.summary.total },
    {
        value: 'attention',
        label: 'Atenção',
        count: props.summary.attention,
        attention: props.summary.attention > 0,
    },
    { value: 'active', label: 'Em curso', count: props.summary.active },
    { value: 'valid', label: 'Validadas', count: props.summary.valid },
]);
onMounted(() => {
    inspecting.value =
        !!props.selected &&
        new URLSearchParams(location.search).get('submission') ===
            props.selected.public_id;
});

function filterBy(status: Filter) {
    inspecting.value = false;
    router.get(
        index.url(),
        { status, search: term.value.trim().slice(0, 120) },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
useRegisterSearch(term, () => filterBy(props.filters.status));
function closeInspector() {
    inspecting.value = false;
}
function showSubmission(submission: Submission) {
    return index({
        query: {
            ...props.filters,
            page: props.submissions.current_page,
            submission: submission.public_id,
        },
    });
}

const attentionClear = computed(
    () =>
        props.filters.status === 'attention' &&
        !props.filters.search &&
        props.summary.total > 0 &&
        !props.summary.attention,
);
const flashSuccess = computed(() => page.props.flash.success);
const flashError = computed(() => page.props.flash.error);
const activeStatuses: SubmissionStatus[] = [
    'pending',
    'sending',
    'retrying',
    'received',
    'processing',
];
const attentionStatuses: SubmissionStatus[] = [
    'invalid',
    'rejected',
    'cancelled',
    'failed',
    'unknown',
];

function statusTone(
    status: SubmissionStatus,
): 'success' | 'warning' | 'danger' | 'info' | 'neutral' {
    if (status === 'valid') {
        return 'success';
    }

    if (attentionStatuses.includes(status)) {
        return 'danger';
    }

    if (status === 'retrying') {
        return 'warning';
    }

    return activeStatuses.includes(status) ? 'info' : 'neutral';
}

function formatDate(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('pt-AO', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Africa/Luanda',
    }).format(new Date(value));
}

function formatMoney(value: string, currencyCode: string): string {
    const [whole = '0', decimal = '00'] = value.split('.');
    const amount = new Intl.NumberFormat('pt-AO', {
        maximumFractionDigits: 0,
    }).format(BigInt(whole));
    const symbol = currencyCode === 'AOA' ? 'Kz' : currencyCode;

    return amount + ',' + decimal.padEnd(2, '0').slice(0, 2) + ' ' + symbol;
}

function abbreviate(value: string | null): string {
    if (value === null || value.length <= 24) {
        return value ?? '—';
    }

    return value.slice(0, 12) + '…' + value.slice(-8);
}
</script>

<template>
    <AppLayout>
        <Head title="Monitor AGT" />

        <div class="flex min-h-[calc(100dvh-var(--app-bar-height))] flex-col">
            <TitleBar section="Fiscal" title="Monitor AGT" register>
                <template #actions>
                    <SearchField
                        v-model="term"
                        label="Procurar nas entregas"
                        placeholder="Número, cliente ou NIF"
                        class="register-search"
                    />
                    <AppButton
                        v-if="
                            page.props.auth.workspaces.some(
                                (w) =>
                                    w.current &&
                                    (w.role === 'owner' ||
                                        w.role === 'administrator'),
                            )
                        "
                        :href="inbox.url()"
                        class="max-sm:px-2.5! max-sm:text-[0.78125rem]!"
                        ><Inbox class="size-4" aria-hidden="true" />Caixa
                        AGT</AppButton
                    >
                    <Form
                        v-if="permissions.refresh && summary.active > 0"
                        v-bind="refresh.form()"
                        :options="{ preserveScroll: true }"
                        #default="{ processing }"
                    >
                        <AppButton
                            variant="outline"
                            type="submit"
                            :disabled="processing"
                        >
                            <LoaderCircle
                                v-if="processing"
                                class="size-3.5 animate-spin"
                                aria-hidden="true"
                            />
                            <RefreshCw
                                v-else
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            Actualizar estados
                        </AppButton>
                    </Form>
                </template>
            </TitleBar>

            <div class="mx-4 border-b border-[var(--ui-line)] sm:mx-6 lg:mx-8">
                <FilterTabs
                    label="Filtrar entregas por estado"
                    :options="filters"
                    :model-value="props.filters.status"
                    @update:model-value="filterBy"
                />
            </div>
            <div
                v-if="flashSuccess"
                class="mx-4 mt-4 flex items-center gap-2.5 rounded-lg bg-[var(--ui-positive-wash)] px-3.5 py-3 text-[0.8125rem] font-medium text-[var(--ui-positive)] sm:mx-6"
                role="status"
            >
                <BadgeCheck class="size-5 shrink-0" aria-hidden="true" />
                {{ flashSuccess }}
            </div>
            <div
                v-if="flashError"
                class="mx-4 mt-4 flex items-center gap-2.5 rounded-lg bg-[var(--ui-critical-wash)] px-3.5 py-3 text-[0.8125rem] font-medium text-[var(--ui-critical)] sm:mx-6"
                role="alert"
            >
                <CircleAlert class="size-5 shrink-0" aria-hidden="true" />
                {{ flashError }}
            </div>

            <div
                class="flex min-w-0 flex-1 flex-col items-start gap-5 px-4 pt-5 pb-12 sm:px-6 lg:px-8 xl:flex-row xl:gap-6"
            >
                <section
                    class="@container/monitor w-full min-w-0 flex-1"
                    aria-label="Entregas à AGT"
                >
                    <p role="status" class="sr-only">
                        {{ submissions.total }} entregas
                    </p>
                    <div
                        v-if="submissions.data.length"
                        class="overflow-hidden rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                    >
                        <div
                            aria-hidden="true"
                            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 border-b border-[var(--ui-line)] bg-[var(--ui-head)] px-4 py-3.5 text-[0.78125rem] font-[550] text-[var(--ui-ink-2)] @min-[33rem]/monitor:grid-cols-[minmax(0,1fr)_9rem_8.25rem_1rem] @min-[33rem]/monitor:px-5 @min-[46rem]/monitor:grid-cols-[1.3fr_1fr_9rem_8.25rem_1rem]"
                        >
                            <span>Documento</span
                            ><span class="hidden @min-[46rem]/monitor:block"
                                >Entrega</span
                            ><span class="hidden @min-[33rem]/monitor:block"
                                >Estado</span
                            ><span class="text-right">Total</span>
                        </div>
                        <ul class="divide-y divide-[var(--ui-line)]">
                            <li
                                v-for="submission in submissions.data"
                                :key="submission.public_id"
                            >
                                <Link
                                    data-nav-row
                                    :href="showSubmission(submission)"
                                    preserve-scroll
                                    preserve-state
                                    @success="inspecting = true"
                                    :aria-current="
                                        inspectorBeside &&
                                        selected?.public_id ===
                                            submission.public_id
                                            ? 'true'
                                            : undefined
                                    "
                                    class="group grid grid-cols-[minmax(0,1fr)_fit-content(48%)] items-center gap-x-3 gap-y-1.5 px-4 py-3.5 text-[0.84375rem] text-[var(--ui-ink)] transition-colors hover:bg-[var(--ui-wash)] focus-visible:outline-2 focus-visible:outline-offset-[-3px] focus-visible:outline-accent-500 aria-current:bg-[var(--ui-select)] aria-current:shadow-[inset_3px_0_var(--color-accent-400)] @min-[33rem]/monitor:grid-cols-[minmax(0,1fr)_9rem_8.25rem_1rem] @min-[33rem]/monitor:px-5 @min-[46rem]/monitor:grid-cols-[1.3fr_1fr_9rem_8.25rem_1rem]"
                                >
                                    <div
                                        class="flex min-w-0 items-center gap-3"
                                    >
                                        <span
                                            class="hidden @min-[38rem]/monitor:flex"
                                            ><EntityAvatar
                                                size="sm"
                                                :name="
                                                    submission.customer_name
                                                "
                                        /></span>
                                        <div class="min-w-0">
                                            <p
                                                class="font-semibold [overflow-wrap:anywhere]"
                                            >
                                                {{ submission.document_no }}
                                            </p>
                                            <p
                                                class="mt-0.5 truncate text-xs text-[var(--ui-ink-2)]"
                                            >
                                                {{ submission.customer_name }}
                                            </p>
                                        </div>
                                    </div>
                                    <time
                                        :datetime="submission.created_at"
                                        class="col-start-1 row-start-2 text-xs text-[var(--ui-ink-3)] tabular-nums @min-[33rem]/monitor:hidden @min-[46rem]/monitor:col-auto @min-[46rem]/monitor:row-auto @min-[46rem]/monitor:block"
                                        >{{
                                            formatDate(submission.created_at)
                                        }}</time
                                    >
                                    <div
                                        class="flex min-w-0 justify-end @max-[33rem]/monitor:col-start-2 @max-[33rem]/monitor:row-start-2 @min-[33rem]/monitor:justify-start"
                                    >
                                        <StatusBadge
                                            :label="submission.status_label"
                                            :tone="
                                                statusTone(submission.status)
                                            "
                                        />
                                    </div>
                                    <div
                                        class="text-right font-semibold [overflow-wrap:anywhere] tabular-nums @max-[33rem]/monitor:col-start-2 @max-[33rem]/monitor:row-start-1"
                                    >
                                        {{
                                            formatMoney(
                                                submission.gross_total,
                                                submission.currency_code,
                                            )
                                        }}
                                    </div>
                                    <ChevronRight
                                        class="hidden size-4 text-[var(--ui-ink-3)] transition-transform motion-safe:group-hover:translate-x-0.5 @min-[33rem]/monitor:block"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </li>
                        </ul>
                    </div>
                    <EmptyState
                        v-else
                        :icon="Inbox"
                        :title="
                            attentionClear
                                ? 'Nenhuma entrega por rever'
                                : summary.total
                                  ? 'Nenhuma entrega encontrada'
                                  : 'Ainda não há entregas'
                        "
                        :description="
                            attentionClear
                                ? 'Pode consultar as entregas em curso ou já validadas.'
                                : summary.total
                                  ? 'Experimente outro número, nome ou estado.'
                                  : 'As entregas aparecem aqui assim que enviar um documento à AGT.'
                        "
                    >
                        <AppButton
                            v-if="summary.total"
                            :href="index.url()"
                            size="sm"
                            >Ver todas as entregas</AppButton
                        >
                    </EmptyState>
                    <RegisterFooter :page="submissions" />
                </section>
                <component
                    :is="inspectorBeside ? 'aside' : RecordDialog"
                    v-if="selected"
                    :key="selected.public_id"
                    v-bind="
                        inspectorBeside
                            ? {
                                  tabindex: 0,
                                  class: 'sticky top-20 rounded-2xl focus-ring w-[21.5rem] shrink-0 max-h-[calc(100dvh-6rem)] overflow-y-auto overscroll-contain p-px 2xl:w-96 [scrollbar-width:thin]',
                                  'aria-label': 'Entrega seleccionada',
                              }
                            : {
                                  open: inspecting,
                                  title: selected.document_no,
                                  eyebrow: 'Detalhes da entrega',
                                  onClose: closeInspector,
                              }
                    "
                >
                    <div class="space-y-4">
                        <section
                            class="overflow-hidden rounded-xl bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)]"
                        >
                            <div class="border-b border-[var(--ui-line)] p-5">
                                <div
                                    class="flex flex-wrap items-center justify-between gap-2"
                                >
                                    <div v-if="inspectorBeside" class="min-w-0">
                                        <p
                                            class="text-xs text-[var(--ui-ink-3)]"
                                        >
                                            Entrega seleccionada
                                        </p>
                                        <h2
                                            class="mt-1 numeric text-xl font-semibold tracking-tight [overflow-wrap:anywhere]"
                                        >
                                            {{ selected.document_no }}
                                        </h2>
                                    </div>
                                    <StatusBadge
                                        :label="selected.status_label"
                                        :tone="statusTone(selected.status)"
                                        :pulse="
                                            activeStatuses.includes(
                                                selected.status,
                                            )
                                        "
                                    />
                                </div>
                                <div
                                    class="mt-4 flex flex-wrap items-center justify-between gap-3 text-[0.8125rem] text-[var(--ui-ink)]"
                                >
                                    <span
                                        class="min-w-0 [overflow-wrap:anywhere]"
                                        >{{ selected.customer_name }}</span
                                    ><span
                                        class="shrink-0 font-semibold tabular-nums"
                                        >{{
                                            formatMoney(
                                                selected.gross_total,
                                                selected.currency_code,
                                            )
                                        }}</span
                                    >
                                </div>
                                <p
                                    class="mt-2 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                >
                                    {{ selected.safe_message }}
                                    <span
                                        v-if="
                                            selected.agt_operational.observed_at
                                        "
                                    >
                                        Observado em
                                        {{
                                            formatDate(
                                                selected.agt_operational
                                                    .observed_at,
                                            )
                                        }}.
                                    </span>
                                </p>
                            </div>
                            <DeviceApproval
                                v-if="deviceStatus"
                                class="p-4"
                                :key="deviceStatus.submission"
                                purpose="status"
                                :context="deviceStatus"
                            />
                            <dl
                                class="grid grid-cols-2 gap-px bg-[var(--ui-line)] text-sm"
                            >
                                <div class="bg-[var(--surface-raised)] p-4">
                                    <dt class="text-xs text-[var(--ui-ink-3)]">
                                        Pedido AGT
                                    </dt>
                                    <dd
                                        class="mt-1 font-mono text-xs font-semibold [overflow-wrap:anywhere]"
                                    >
                                        {{
                                            selected.request_id ?? 'A aguardar'
                                        }}
                                    </dd>
                                </div>
                                <div class="bg-[var(--surface-raised)] p-4">
                                    <dt class="text-xs text-[var(--ui-ink-3)]">
                                        Tentativas
                                    </dt>
                                    <dd
                                        class="mt-1 font-semibold [overflow-wrap:anywhere]"
                                    >
                                        {{ selected.attempt_count }}
                                    </dd>
                                </div>
                                <div class="bg-[var(--surface-raised)] p-4">
                                    <dt class="text-xs text-[var(--ui-ink-3)]">
                                        Série
                                    </dt>
                                    <dd
                                        class="mt-1 font-semibold [overflow-wrap:anywhere]"
                                    >
                                        {{ selected.series_code ?? '—' }}
                                    </dd>
                                </div>
                                <div class="bg-[var(--surface-raised)] p-4">
                                    <dt class="text-xs text-[var(--ui-ink-3)]">
                                        Contrato
                                    </dt>
                                    <dd
                                        class="mt-1 font-semibold [overflow-wrap:anywhere]"
                                    >
                                        AGT {{ selected.schema_version }}
                                    </dd>
                                </div>
                            </dl>
                        </section>

                        <section class="rounded-2xl surface p-5">
                            <div class="flex items-center gap-2">
                                <Clock3
                                    class="size-4 text-brand-700 dark:text-brand-300"
                                    aria-hidden="true"
                                />
                                <h2
                                    class="text-sm font-semibold text-zinc-950 dark:text-white"
                                >
                                    Linha temporal fiscal
                                </h2>
                            </div>
                            <ol
                                v-if="selected.events.length > 0"
                                class="mt-5 space-y-0"
                            >
                                <li
                                    v-for="(
                                        event, eventIndex
                                    ) in selected.events"
                                    :key="event.id"
                                    class="relative flex gap-3 pb-5 last:pb-0"
                                >
                                    <span
                                        v-if="
                                            eventIndex <
                                            selected.events.length - 1
                                        "
                                        class="absolute top-6 left-2.5 h-full w-px bg-zinc-200 dark:bg-white/10"
                                        aria-hidden="true"
                                    />
                                    <span
                                        class="relative mt-0.5 grid size-5 shrink-0 place-items-center rounded-full bg-brand-100 text-brand-700 ring-4 ring-white dark:bg-brand-400/15 dark:text-brand-300 dark:ring-zinc-900"
                                    >
                                        <span
                                            class="size-1.5 rounded-full bg-current"
                                        />
                                    </span>
                                    <div class="min-w-0">
                                        <p
                                            class="text-sm font-semibold text-zinc-900 dark:text-white"
                                        >
                                            {{ event.label }}
                                        </p>
                                        <p
                                            class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400"
                                        >
                                            {{ formatDate(event.occurred_at) }}
                                        </p>
                                    </div>
                                </li>
                            </ol>
                            <p
                                v-else
                                class="mt-4 text-sm text-zinc-500 dark:text-zinc-400"
                            >
                                A primeira evidência será apresentada após a
                                emissão.
                            </p>
                        </section>

                        <section class="rounded-2xl surface p-5">
                            <div class="flex items-center gap-2">
                                <Send
                                    class="size-4 text-brand-700 dark:text-brand-300"
                                    aria-hidden="true"
                                />
                                <h2
                                    class="text-sm font-semibold text-zinc-950 dark:text-white"
                                >
                                    Últimas comunicações
                                </h2>
                            </div>
                            <ul
                                v-if="selected.attempts.length > 0"
                                class="mt-4 divide-y divide-zinc-100 dark:divide-white/10"
                            >
                                <li
                                    v-for="attempt in selected.attempts"
                                    :key="attempt.id"
                                    class="py-4 first:pt-0 last:pb-0"
                                >
                                    <div
                                        class="flex items-start justify-between gap-3"
                                    >
                                        <div>
                                            <p
                                                class="text-xs font-semibold text-zinc-900 dark:text-white"
                                            >
                                                {{ attempt.operation_label }} ·
                                                #{{ attempt.attempt_number }}
                                            </p>
                                            <p
                                                class="mt-1 text-xs/5 text-zinc-500 dark:text-zinc-400"
                                            >
                                                {{ attempt.safe_message }}
                                            </p>
                                        </div>
                                        <span
                                            class="font-mono text-xs text-zinc-500 dark:text-zinc-400"
                                        >
                                            HTTP
                                            {{ attempt.http_status ?? '—' }}
                                        </span>
                                    </div>
                                    <p
                                        v-if="attempt.error_codes.length > 0"
                                        class="mt-2 font-mono text-[0.65rem] text-rose-600 dark:text-rose-400"
                                    >
                                        {{ attempt.error_codes.join(', ') }}
                                    </p>
                                </li>
                            </ul>
                            <p
                                v-else
                                class="mt-4 text-sm text-zinc-500 dark:text-zinc-400"
                            >
                                A entrega ainda não iniciou uma comunicação.
                            </p>
                        </section>

                        <section
                            class="rounded-2xl bg-zinc-50 p-5 ring-1 ring-zinc-200 dark:bg-white/[0.03] dark:ring-white/10"
                        >
                            <div class="flex items-center gap-2">
                                <Fingerprint
                                    class="size-4 text-zinc-500"
                                    aria-hidden="true"
                                />
                                <h2
                                    class="eyebrow text-zinc-600 dark:text-zinc-300"
                                >
                                    Prova de integridade
                                </h2>
                            </div>
                            <dl
                                class="mt-4 space-y-3 font-mono text-[0.65rem] text-zinc-500 dark:text-zinc-400"
                            >
                                <div>
                                    <dt>SUBMISSÃO</dt>
                                    <dd
                                        class="mt-0.5 break-all text-zinc-800 dark:text-zinc-200"
                                    >
                                        {{ selected.submission_uuid }}
                                    </dd>
                                </div>
                                <div>
                                    <dt>SHA-256 PEDIDO</dt>
                                    <dd
                                        class="mt-0.5 text-zinc-800 dark:text-zinc-200"
                                    >
                                        {{
                                            abbreviate(
                                                selected.request_body_sha256,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div v-if="selected.last_response_body_sha256">
                                    <dt>SHA-256 RESPOSTA</dt>
                                    <dd
                                        class="mt-0.5 text-zinc-800 dark:text-zinc-200"
                                    >
                                        {{
                                            abbreviate(
                                                selected.last_response_body_sha256,
                                            )
                                        }}
                                    </dd>
                                </div>
                            </dl>
                            <p
                                class="mt-4 text-xs/5 text-zinc-500 dark:text-zinc-400"
                            >
                                Os bytes assinados permanecem cifrados e não são
                                enviados ao navegador.
                            </p>
                        </section>
                    </div></component
                >
            </div>
        </div>
    </AppLayout>
</template>
