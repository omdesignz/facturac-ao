<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowUp,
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
import { computed, nextTick, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageStat from '@/components/PageStat.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { index, refresh } from '@/routes/agt/submissions';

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
    summary: Record<SubmissionStatus, number>;
    submissions: Submission[];
    selected: SelectedSubmission | null;
    permissions: { refresh: boolean };
    guardrails: {
        raw_payloads_exposed: boolean;
        maximum_visible_records: number;
    };
}>();

type Filter = 'all' | 'active' | 'valid' | 'attention';

const page = usePage();
const statusFilter = ref<Filter>('all');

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

const total = computed(() =>
    Object.values(props.summary).reduce((sum, count) => sum + count, 0),
);
const activeTotal = computed(() =>
    activeStatuses.reduce((sum, status) => sum + props.summary[status], 0),
);
const attentionTotal = computed(() =>
    attentionStatuses.reduce((sum, status) => sum + props.summary[status], 0),
);
const statusFilterOptions = computed(() => [
    { value: 'all' as const, label: 'Todos', count: total.value },
    { value: 'active' as const, label: 'Em curso', count: activeTotal.value },
    {
        value: 'valid' as const,
        label: 'Validados',
        count: props.summary.valid,
    },
    {
        value: 'attention' as const,
        label: 'Requer atenção',
        count: attentionTotal.value,
    },
]);
const inspector = ref<HTMLElement | null>(null);

/** Below the wide layout the details sit under the list, so opening one goes to it. */
watch(
    () => props.selected?.public_id,
    async () => {
        await nextTick();

        if (!window.matchMedia('(min-width: 80rem)').matches) {
            requestAnimationFrame(() =>
                inspector.value?.scrollIntoView({ block: 'start' }),
            );
        }
    },
);

function backToList(): void {
    window.scrollTo({ top: 0 });
}

const filteredSubmissions = computed(() => {
    if (statusFilter.value === 'all') {
        return props.submissions;
    }

    if (statusFilter.value === 'active') {
        return props.submissions.filter((submission) =>
            activeStatuses.includes(submission.status),
        );
    }

    if (statusFilter.value === 'attention') {
        return props.submissions.filter((submission) =>
            attentionStatuses.includes(submission.status),
        );
    }

    return props.submissions.filter(
        (submission) => submission.status === 'valid',
    );
});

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

        <div class="flex min-h-[calc(100dvh-4rem)] flex-col">
            <TitleBar section="Fiscal" title="Monitor AGT">
                <template #actions>
                    <Form
                        v-if="permissions.refresh"
                        v-bind="refresh.form()"
                        :options="{ preserveScroll: true }"
                        #default="{ processing }"
                    >
                        <AppButton
                            variant="outline"
                            size="sm"
                            class="h-[1.875rem]"
                            type="submit"
                            :disabled="processing || activeTotal === 0"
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

            <dl
                v-if="total > 0"
                class="mx-4 mb-4 grid grid-cols-2 gap-y-4 rounded-xl bg-[var(--surface-raised)] px-4 py-4 shadow-[var(--ui-card-shadow)] max-sm:hidden sm:mx-6 sm:flex sm:flex-wrap sm:px-6"
            >
                <PageStat label="Validadas pela AGT" :value="summary.valid" />
                <PageStat
                    label="Na fila ou em validação"
                    :value="activeTotal"
                />
                <PageStat label="Requerem atenção" :value="attentionTotal">
                    <span
                        :class="
                            attentionTotal > 0
                                ? 'text-[var(--ui-critical)]'
                                : ''
                        "
                        >{{ attentionTotal }}</span
                    >
                </PageStat>
            </dl>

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
                class="flex min-w-0 flex-1 flex-col xl:flex-row xl:items-start"
            >
                <section class="min-w-0 flex-1">
                    <h2 class="sr-only">Documentos recentes</h2>
                    <div
                        v-if="total > 0"
                        class="flex min-h-11 [scrollbar-width:none] items-center gap-0.5 overflow-x-auto px-4 pb-1.5 sm:px-6"
                        role="group"
                        aria-label="Filtrar por estado"
                    >
                        <button
                            v-for="option in statusFilterOptions"
                            :key="option.value"
                            type="button"
                            :aria-pressed="statusFilter === option.value"
                            class="inline-flex h-[1.625rem] shrink-0 items-center gap-1.5 rounded-md px-2 text-[0.78125rem] focus-ring transition-colors pointer-coarse:h-9"
                            :class="
                                statusFilter === option.value
                                    ? 'bg-[var(--ui-well)] font-semibold text-[var(--ui-ink)]'
                                    : 'font-medium text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]'
                            "
                            @click="statusFilter = option.value"
                        >
                            {{ option.label }}
                            <span
                                v-if="option.count > 0"
                                class="numeric font-normal"
                                :class="
                                    option.value === 'attention'
                                        ? 'text-[var(--ui-critical)]'
                                        : 'text-[var(--ui-ink-3)]'
                                "
                                >{{ option.count }}</span
                            >
                        </button>
                    </div>

                    <div
                        v-if="filteredSubmissions.length > 0"
                        class="flow-root"
                    >
                        <div class="overflow-x-auto">
                            <div class="inline-block min-w-full align-middle">
                                <DataTable edge
                                    ><template #head>
                                        <th scope="col">Documento</th>
                                        <th
                                            scope="col"
                                            class="hidden md:table-cell xl:max-2xl:hidden"
                                        >
                                            Cliente
                                        </th>
                                        <th scope="col">Estado</th>
                                        <th
                                            scope="col"
                                            class="hidden text-right sm:table-cell"
                                        >
                                            Total
                                        </th>
                                        <th scope="col" class="w-0"></th>
                                    </template>
                                    <tr
                                        v-for="submission in filteredSubmissions"
                                        :key="submission.public_id"
                                        class="relative"
                                        :class="
                                            selected?.public_id ===
                                            submission.public_id
                                                ? 'bg-[var(--ui-select)]'
                                                : 'hover:bg-[var(--ui-wash)]'
                                        "
                                    >
                                        <td>
                                            <!-- The link covers the row, so anywhere on it opens the entry. -->
                                            <Link
                                                data-nav-row
                                                :href="
                                                    index({
                                                        query: {
                                                            submission:
                                                                submission.public_id,
                                                        },
                                                    })
                                                "
                                                preserve-scroll
                                                preserve-state
                                                class="text-[0.8125rem] font-semibold whitespace-nowrap text-[var(--ui-ink)] outline-hidden after:absolute after:inset-0 focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-accent-400"
                                            >
                                                {{ submission.document_no }}
                                            </Link>
                                            <!-- Beside the open inspector the customer moves under the number, so the state and total keep their room. -->
                                            <p
                                                class="mt-0.5 max-w-[11rem] truncate text-xs text-[var(--ui-ink-2)] md:max-xl:hidden 2xl:hidden"
                                            >
                                                {{ submission.customer_name }}
                                            </p>
                                            <p
                                                class="mt-0.5 numeric text-xs whitespace-nowrap text-[var(--ui-ink-3)]"
                                            >
                                                {{
                                                    formatDate(
                                                        submission.created_at,
                                                    )
                                                }}
                                            </p>
                                        </td>
                                        <td
                                            class="hidden max-w-56 text-[0.8125rem] text-[var(--ui-ink-2)] md:table-cell xl:max-2xl:hidden"
                                        >
                                            <span class="block truncate">
                                                {{ submission.customer_name }}
                                            </span>
                                        </td>
                                        <td class="sm:min-w-[16.5rem]">
                                            <StatusBadge
                                                quiet
                                                :label="submission.status_label"
                                                :tone="
                                                    statusTone(
                                                        submission.status,
                                                    )
                                                "
                                                :pulse="
                                                    activeStatuses.includes(
                                                        submission.status,
                                                    )
                                                "
                                            />
                                        </td>
                                        <td
                                            class="hidden text-right numeric text-[0.8125rem] font-semibold whitespace-nowrap text-[var(--ui-ink)] sm:table-cell"
                                        >
                                            {{
                                                formatMoney(
                                                    submission.gross_total,
                                                    submission.currency_code,
                                                )
                                            }}
                                        </td>
                                        <td class="w-0 ps-0 text-right">
                                            <ChevronRight
                                                class="size-4 text-[var(--ui-ink-3)]"
                                                aria-hidden="true"
                                            />
                                        </td>
                                    </tr>
                                </DataTable>
                            </div>
                        </div>
                    </div>
                    <p
                        v-if="filteredSubmissions.length > 0"
                        class="px-4 py-3 text-xs text-[var(--ui-ink-3)] sm:px-6"
                    >
                        As {{ guardrails.maximum_visible_records }} entregas
                        mais recentes. Todas ficam guardadas.
                    </p>
                    <EmptyState
                        v-else
                        bare
                        :icon="Inbox"
                        :title="
                            total === 0
                                ? 'Ainda nada seguiu para a AGT'
                                : 'Nenhuma entrega neste filtro'
                        "
                        description="Os documentos aparecem aqui assim que uma factura é emitida e colocada na fila AGT."
                    />
                </section>

                <aside
                    v-if="selected"
                    ref="inspector"
                    class="scroll-mt-16 space-y-4 border-[var(--ui-line)] p-4 max-xl:border-t sm:p-6 xl:sticky xl:inset-bs-16 xl:max-h-[calc(100dvh-4rem)] xl:w-[25rem] xl:shrink-0 xl:overflow-y-auto xl:ps-0 xl:pe-6 xl:pt-0 xl:pb-6"
                >
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-md text-[0.8125rem] font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] xl:hidden pointer-coarse:min-h-11"
                        @click="backToList"
                    >
                        <ArrowUp class="size-3.5" aria-hidden="true" />
                        Voltar à lista
                    </button>
                    <section
                        class="overflow-hidden rounded-xl bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)]"
                    >
                        <div class="border-b border-[var(--ui-line)] p-5">
                            <div class="flex flex-col items-start gap-2">
                                <div class="min-w-0">
                                    <p class="text-xs text-[var(--ui-ink-3)]">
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
                                        activeStatuses.includes(selected.status)
                                    "
                                />
                            </div>
                            <p class="mt-4 text-sm/6 text-[var(--ui-ink-2)]">
                                {{ selected.safe_message }}
                                <span
                                    v-if="selected.agt_operational.observed_at"
                                >
                                    Observação:
                                    {{
                                        formatDate(
                                            selected.agt_operational
                                                .observed_at,
                                        )
                                    }}.
                                </span>
                            </p>
                        </div>
                        <dl
                            class="grid grid-cols-2 gap-px bg-[var(--ui-line)] text-sm"
                        >
                            <div class="bg-[var(--surface-raised)] p-4">
                                <dt class="text-xs text-[var(--ui-ink-3)]">
                                    Pedido AGT
                                </dt>
                                <dd
                                    class="mt-1 font-mono text-xs font-semibold"
                                >
                                    {{ selected.request_id ?? 'A aguardar' }}
                                </dd>
                            </div>
                            <div class="bg-[var(--surface-raised)] p-4">
                                <dt class="text-xs text-[var(--ui-ink-3)]">
                                    Tentativas
                                </dt>
                                <dd class="mt-1 font-semibold">
                                    {{ selected.attempt_count }}
                                </dd>
                            </div>
                            <div class="bg-[var(--surface-raised)] p-4">
                                <dt class="text-xs text-[var(--ui-ink-3)]">
                                    Série
                                </dt>
                                <dd class="mt-1 font-semibold">
                                    {{ selected.series_code ?? '—' }}
                                </dd>
                            </div>
                            <div class="bg-[var(--surface-raised)] p-4">
                                <dt class="text-xs text-[var(--ui-ink-3)]">
                                    Contrato
                                </dt>
                                <dd class="mt-1 font-semibold">
                                    AGT {{ selected.schema_version }}
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <section class="rounded-xl surface p-5">
                        <div class="flex items-center gap-2">
                            <Clock3
                                class="size-4 text-[var(--ui-ink-2)]"
                                aria-hidden="true"
                            />
                            <h2
                                class="text-sm font-semibold text-[var(--ui-ink)]"
                            >
                                Linha temporal fiscal
                            </h2>
                        </div>
                        <ol
                            v-if="selected.events.length > 0"
                            class="mt-5 space-y-0"
                        >
                            <li
                                v-for="(event, eventIndex) in selected.events"
                                :key="event.id"
                                class="relative flex gap-3 pb-5 last:pb-0"
                            >
                                <span
                                    v-if="
                                        eventIndex < selected.events.length - 1
                                    "
                                    class="absolute top-6 left-2.5 h-full w-px bg-[var(--ui-line-strong)]"
                                    aria-hidden="true"
                                />
                                <span
                                    class="relative mt-0.5 grid size-5 shrink-0 place-items-center rounded-full bg-brand-100 text-[var(--ui-ink-2)] ring-4 ring-white dark:bg-brand-400/15 dark:ring-zinc-900"
                                >
                                    <span
                                        class="size-1.5 rounded-full bg-current"
                                    />
                                </span>
                                <div class="min-w-0">
                                    <p
                                        class="text-sm font-semibold text-[var(--ui-ink)]"
                                    >
                                        {{ event.label }}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs text-[var(--ui-ink-3)]"
                                    >
                                        {{ formatDate(event.occurred_at) }}
                                    </p>
                                </div>
                            </li>
                        </ol>
                        <p v-else class="mt-4 text-sm text-[var(--ui-ink-3)]">
                            A primeira evidência será apresentada após a
                            emissão.
                        </p>
                    </section>

                    <section class="rounded-xl surface p-5">
                        <div class="flex items-center gap-2">
                            <Send
                                class="size-4 text-[var(--ui-ink-2)]"
                                aria-hidden="true"
                            />
                            <h2
                                class="text-sm font-semibold text-[var(--ui-ink)]"
                            >
                                Últimas comunicações
                            </h2>
                        </div>
                        <ul
                            v-if="selected.attempts.length > 0"
                            class="mt-4 divide-y divide-[var(--ui-line)]"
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
                                            class="text-xs font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{ attempt.operation_label }} · #{{
                                                attempt.attempt_number
                                            }}
                                        </p>
                                        <p
                                            class="mt-1 text-xs/5 text-[var(--ui-ink-3)]"
                                        >
                                            {{ attempt.safe_message }}
                                        </p>
                                    </div>
                                    <span
                                        class="font-mono text-xs text-[var(--ui-ink-3)]"
                                    >
                                        HTTP
                                        {{ attempt.http_status ?? '—' }}
                                    </span>
                                </div>
                                <p
                                    v-if="attempt.error_codes.length > 0"
                                    class="mt-2 font-mono text-[0.65rem] text-[var(--ui-critical)]"
                                >
                                    {{ attempt.error_codes.join(', ') }}
                                </p>
                            </li>
                        </ul>
                        <p v-else class="mt-4 text-sm text-[var(--ui-ink-3)]">
                            A entrega ainda não iniciou uma comunicação.
                        </p>
                    </section>

                    <section
                        class="rounded-2xl bg-[var(--ui-head)] p-5 ring-1 ring-[var(--ui-line)]"
                    >
                        <div class="flex items-center gap-2">
                            <Fingerprint
                                class="size-4 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            <h2 class="eyebrow text-[var(--ui-ink-2)]">
                                Prova de integridade
                            </h2>
                        </div>
                        <dl
                            class="mt-4 space-y-3 font-mono text-[0.65rem] text-[var(--ui-ink-3)]"
                        >
                            <div>
                                <dt>SUBMISSÃO</dt>
                                <dd
                                    class="mt-0.5 break-all text-[var(--ui-ink)]"
                                >
                                    {{ selected.submission_uuid }}
                                </dd>
                            </div>
                            <div>
                                <dt>SHA-256 PEDIDO</dt>
                                <dd class="mt-0.5 text-[var(--ui-ink)]">
                                    {{
                                        abbreviate(selected.request_body_sha256)
                                    }}
                                </dd>
                            </div>
                            <div v-if="selected.last_response_body_sha256">
                                <dt>SHA-256 RESPOSTA</dt>
                                <dd class="mt-0.5 text-[var(--ui-ink)]">
                                    {{
                                        abbreviate(
                                            selected.last_response_body_sha256,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>
                        <p class="mt-4 text-xs/5 text-[var(--ui-ink-3)]">
                            Os bytes assinados permanecem cifrados e não são
                            enviados ao navegador.
                        </p>
                    </section>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>
