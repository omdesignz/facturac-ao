<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ChevronRight,
    ChevronLeft,
    CircleCheck,
    LoaderCircle,
    Mail,
    MessageCircle,
    Phone,
    Send,
    TriangleAlert,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CollectionFollowUpQueue from '@/components/CollectionFollowUpQueue.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { agingBucketColours, agingShare } from '@/lib/aging';
import { followUpsForToday } from '@/lib/collection-follow-ups';
import type { CollectionFollowUpEntry } from '@/lib/collection-follow-ups';
import { confirmAction } from '@/lib/confirm';
import { concentrationLine, debtShares, shownDebtors } from '@/lib/debt-share';
import { foldSearch } from '@/lib/pos';
import {
    canGoByWhatsApp,
    fetchReminderDraft,
    isSendable,
    whatsAppUrl,
} from '@/lib/reminder-draft';
import type { ReminderDraft } from '@/lib/reminder-draft';
import { show as showCustomer } from '@/routes/customers';
import {
    show as showReminder,
    store as storeReminder,
} from '@/routes/debts/reminder';

interface DebtRow {
    customer_public_id: string | null;
    name: string;
    credit_limit_minor: number | null;
    payment_terms_days: number;
    outstanding_minor: number;
    overdue_minor: number;
    document_count: number;
    oldest_days_past_due: number;
    over_limit: boolean;
    buckets: Record<string, number>;
}

const props = defineProps<{
    followUps: CollectionFollowUpEntry[];
    customers: DebtRow[];
    /** Customers chosen on another page, such as the documents list. */
    preselected: string[];
    preselectedSkipped: number;
    totals: { key: string; label: string; total_minor: number }[];
    buckets: { key: string; label: string }[];
    summary: {
        outstanding_minor: number;
        overdue_minor: number;
        customer_count: number;
        over_limit_count: number;
    };
    currencyCode: string;
}>();

const currencyLabel = computed(() =>
    props.currencyCode === 'AOA' ? 'Kz' : props.currencyCode,
);

function wholeAmount(minor: number): string {
    return new Intl.NumberFormat('pt-AO', {
        maximumFractionDigits: 0,
    }).format(Math.round(minor / 100));
}

function money(minor: number): string {
    return `${new Intl.NumberFormat('pt-AO', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(minor / 100)} ${currencyLabel.value}`;
}

function plural(count: number, one: string, many: string): string {
    return `${count} ${count === 1 ? one : many}`;
}

/** "20 nov", read as a calendar day so no timezone can move it. */
function shortDate(value: string): string {
    const day = new Date(`${value.slice(0, 10)}T00:00:00Z`);

    return `${day.getUTCDate()} ${new Intl.DateTimeFormat('pt-PT', { month: 'short', timeZone: 'UTC' }).format(day).replace('.', '')}`;
}

/** "18,8 M" in the legend, where the full figure would crowd the bar. */
function compactAmount(minor: number): string {
    const value = Math.round(minor / 100);
    const format = (amount: number) =>
        new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1 }).format(
            amount,
        );

    if (value >= 1_000_000) {
        return `${format(value / 1_000_000)} M`;
    }

    if (value >= 1_000) {
        return `${format(value / 1_000)} mil`;
    }

    return format(value);
}

const oldestDays = computed(
    () => props.customers[0]?.oldest_days_past_due ?? 0,
);

/* ----------------------------------------------------------- who owes */

const shares = computed(() =>
    debtShares(props.customers, props.summary.outstanding_minor),
);

/** Late and reachable by name: the ones a reminder can be written for. */
const overdue = computed(() =>
    props.customers.filter(
        (row) => row.customer_public_id !== null && row.overdue_minor > 0,
    ),
);

const notYetDue = computed(() =>
    props.customers.filter(
        (row) => row.customer_public_id === null || row.overdue_minor <= 0,
    ),
);
const search = ref('');
const term = computed(() => foldSearch(search.value.trim()));
function matching(rows: DebtRow[]): DebtRow[] {
    return term.value
        ? rows.filter((row) => foldSearch(row.name).includes(term.value))
        : rows;
}
const filteredOverdue = computed(() => matching(overdue.value));
const filteredInTerm = computed(() => matching(notYetDue.value));
const everyOverdueShown = ref(false);
const everyInTermShown = ref(false);
const shownOverdue = computed(() =>
    shownDebtors(
        filteredOverdue.value,
        everyOverdueShown.value,
        term.value ? [] : props.preselected,
    ),
);
const shownInTerm = computed(() =>
    shownDebtors(filteredInTerm.value, everyInTermShown.value),
);
const listed = computed(() =>
    shownOverdue.value.flatMap((row) =>
        row.customer_public_id ? [row.customer_public_id] : [],
    ),
);

/* ---------------------------------------------------- prepared reminders */

type DraftState = ReminderDraft | 'failed';

const drafts = reactive<Record<string, DraftState>>({});
// A skipped selection from Documents must never silently select a different customer.
const selected = ref<string[]>(
    props.preselected.length || props.preselectedSkipped
        ? [...props.preselected]
        : listed.value.slice(0, 1),
);
const marked = computed(() => new Set(selected.value));
const visibleSelection = computed(() =>
    listed.value.filter((id) => marked.value.has(id)),
);
const allChecked = computed(
    () =>
        listed.value.length > 0 &&
        visibleSelection.value.length === listed.value.length,
);
const edited = reactive<Record<string, { subject: string; body: string }>>({});
const editing = ref<string | null>(null);
const sent = ref<string[]>([]);
const sending = ref(false);

const loading = new Set<string>();
const outstanding = new Set<string>();
let disposed = false;

function writeDraft(id: string): void {
    if (disposed || drafts[id] !== undefined || loading.has(id)) {
        return;
    }

    if (loading.size >= 4) {
        outstanding.add(id);

        return;
    }

    loading.add(id);
    fetchReminderDraft(showReminder.url(id))
        .then((draft) => {
            drafts[id] = draft;
        })
        .catch(() => {
            drafts[id] = 'failed';
        })
        .finally(() => {
            loading.delete(id);

            for (const candidate of outstanding) {
                outstanding.delete(candidate);

                if (marked.value.has(candidate)) {
                    writeDraft(candidate);
                    break;
                }
            }
        });
}

onMounted(() => visibleSelection.value.forEach(writeDraft));
onBeforeUnmount(() => {
    disposed = true;
});

function toggleVisible(): void {
    if (allChecked.value) {
        const remove = new Set(listed.value);
        selected.value = selected.value.filter((id) => !remove.has(id));

        return;
    }

    selected.value = [...new Set([...selected.value, ...listed.value])];
    listed.value.forEach(writeDraft);
}

function draftOf(id: string | null): ReminderDraft | null {
    const draft = id === null ? undefined : drafts[id];

    return draft === undefined || draft === 'failed' ? null : draft;
}

function toggle(id: string): void {
    selected.value = selected.value.includes(id)
        ? selected.value.filter((chosen) => chosen !== id)
        : [...selected.value, id];
}

const prepared = computed(() =>
    shownOverdue.value.flatMap((row) => {
        const id = row.customer_public_id;
        const draft = draftOf(id);

        return id !== null && draft !== null && marked.value.has(id)
            ? [{ id, row, draft }]
            : [];
    }),
);

const toSend = computed(() =>
    prepared.value.filter(
        (entry) => isSendable(entry.draft) && !sent.value.includes(entry.id),
    ),
);

function startEditing(id: string, draft: ReminderDraft): void {
    edited[id] ??= { subject: draft.subject, body: draft.body };
    editing.value = editing.value === id ? null : id;
}

function wordsFor(entry: { id: string; draft: ReminderDraft }): {
    subject: string;
    body: string;
} {
    return (
        edited[entry.id] ?? {
            subject: entry.draft.subject,
            body: entry.draft.body,
        }
    );
}

/** One at a time, so a refusal on one customer does not hide the others. */
async function sendAll(): Promise<void> {
    const queue = [...toSend.value];

    if (queue.length === 0 || sending.value) {
        return;
    }

    const count = queue.length;
    const audience =
        count === 1
            ? (queue[0].draft.to ?? queue[0].row.name)
            : plural(count, 'cliente', 'clientes');
    const confirmed = await confirmAction({
        title:
            count === 1
                ? 'Enviar o lembrete?'
                : 'Enviar ' + count + ' lembretes?',
        message:
            'O email será enviado a ' +
            audience +
            '. Cada cliente recebe apenas a sua mensagem. O envio fica registado e não pode ser anulado.',
        confirmLabel:
            count === 1 ? 'Enviar email' : 'Enviar ' + count + ' emails',
        tone: 'neutral',
    });

    if (!confirmed || disposed) {
        return;
    }

    sending.value = true;

    const next = (): void => {
        if (disposed) {
            return;
        }

        const entry = queue.shift();

        if (entry === undefined) {
            sending.value = false;

            return;
        }

        router.post(storeReminder.url(entry.id), wordsFor(entry), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                sent.value = [...sent.value, entry.id];
            },
            onFinish: next,
        });
    };

    next();
}

/** Read aloud in place of the bar: every bucket that holds money, with its amount. */
function bucketSummary(row: DebtRow): string {
    return props.buckets
        .filter((bucket) => (row.buckets[bucket.key] ?? 0) > 0)
        .map((bucket) => `${bucket.label}: ${money(row.buckets[bucket.key])}`)
        .join('; ');
}

/* -------------------------------------------------------- what comes next */

const followUpFor = computed(
    () =>
        new Map(
            props.followUps.map((entry) => [entry.customer_public_id, entry]),
        ),
);

const dueFollowUps = computed(() => followUpsForToday(props.followUps));

/** The second line under a customer: how late, and what was last agreed. */
function customerNote(row: DebtRow): string {
    const parts: string[] = [];
    const followUp =
        row.customer_public_id === null
            ? undefined
            : followUpFor.value.get(row.customer_public_id)?.follow_up;
    const draft = draftOf(row.customer_public_id);

    parts.push(
        row.overdue_minor > 0
            ? `Vencida há ${plural(row.oldest_days_past_due, 'dia', 'dias')}`
            : `${plural(row.document_count, 'documento', 'documentos')} no prazo`,
    );

    if (followUp?.promised_payment_on && !followUp.completed) {
        parts.push(
            `prometeu pagar a ${shortDate(followUp.promised_payment_on)}`,
        );
    } else if (draft?.last_sent_at) {
        parts.push(`lembrada a ${shortDate(draft.last_sent_at)}`);
    }

    return parts.join(' · ');
}

interface NextStep {
    label: string;
    icon: Component;
    tone: string;
    href?: string;
}

/** One verb per customer: call when a follow-up is due, otherwise the reminder to send. */
function nextStep(row: DebtRow): NextStep | null {
    const id = row.customer_public_id;
    const followUp = id === null ? undefined : followUpFor.value.get(id);

    if (
        id !== null &&
        followUp &&
        !followUp.follow_up.completed &&
        followUp.follow_up.is_due
    ) {
        return {
            label: 'Seguimento hoje',
            icon: Phone,
            tone: 'bg-[var(--ui-critical-wash)] text-[var(--ui-critical)]',
            href: `${showCustomer.url(id)}#follow-up-heading`,
        };
    }

    if (row.overdue_minor <= 0 || id === null) {
        return null;
    }

    const draft = draftOf(id);

    if (draft !== null && draft.to === null) {
        return {
            label: 'Sem email',
            icon: Mail,
            tone: 'bg-[var(--ui-well)] text-[var(--ui-ink-2)]',
            href: showCustomer.url(id),
        };
    }

    return {
        label:
            draft === null
                ? 'Rever lembrete'
                : draft.tone === 'firm'
                  ? 'Lembrete firme'
                  : 'Lembrete cordial',
        icon: Mail,
        tone:
            draft === null
                ? 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)]'
                : 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]',
    };
}

function bucketCell(row: DebtRow, ...keys: string[]): number {
    return keys.reduce((sum, key) => sum + (row.buckets[key] ?? 0), 0);
}

/** Debt over sixty days gets its own column only when someone owes it. */
const hasOldDebt = computed(() =>
    props.totals.some(
        (bucket) =>
            ['d61_90', 'd90_plus'].includes(bucket.key) &&
            bucket.total_minor > 0,
    ),
);

const gridColumns = computed(() =>
    hasOldDebt.value
        ? 'md:grid-cols-[2.75rem_minmax(0,1fr)_6.5rem_9.5rem] @min-[56rem]/debts:grid-cols-[2.75rem_minmax(0,1fr)_5.5rem_5.5rem_5.5rem_5.5rem_6.5rem_9.5rem]'
        : 'md:grid-cols-[2.75rem_minmax(0,1fr)_6.5rem_9.5rem] @min-[56rem]/debts:grid-cols-[2.75rem_minmax(0,1fr)_5.75rem_5.75rem_5.75rem_6.75rem_9.5rem]',
);

/** With nothing due today, the team's follow-ups fold to one line until asked for. */
const followUpsOpen = ref(false);

/* ------------------------------------------------------------- composer */

const activeReminder = ref<string | null>(null);

const activeEntry = computed(
    () =>
        prepared.value.find((entry) => entry.id === activeReminder.value) ??
        prepared.value[0] ??
        null,
);

function choose(id: string): void {
    const adding = !selected.value.includes(id);

    toggle(id);

    if (adding) {
        writeDraft(id);
        activeReminder.value = id;
    }
}

const reminderOptions = computed(() =>
    prepared.value.map((entry) => ({
        value: entry.id,
        label: entry.row.name,
        hint: sent.value.includes(entry.id)
            ? 'Enviado'
            : (entry.draft.to ?? 'Sem email'),
    })),
);
const activeIndex = computed(() =>
    prepared.value.findIndex((entry) => entry.id === activeEntry.value?.id),
);
const loadingDrafts = computed(() =>
    visibleSelection.value.some((id) => drafts[id] === undefined),
);
const failed = computed(() =>
    visibleSelection.value.filter((id) => drafts[id] === 'failed'),
);
function retryFailed(): void {
    for (const id of failed.value) {
        delete drafts[id];
        writeDraft(id);
    }
}
const composer = ref<HTMLElement | null>(null);
function focusComposer(): void {
    composer.value?.focus({ preventScroll: true });
    composer.value?.scrollIntoView({ block: 'start' });
}
function review(id: string | null): void {
    if (!id || sending.value) {
        return;
    }

    if (!marked.value.has(id)) {
        choose(id);
    }

    activeReminder.value = id;

    if (
        typeof window !== 'undefined' &&
        window.matchMedia('(width < 80rem)').matches
    ) {
        focusComposer();
    }
}

function whatsAppLink(entry: {
    id: string;
    draft: ReminderDraft;
}): string | null {
    return canGoByWhatsApp(entry.draft)
        ? whatsAppUrl(entry.draft, wordsFor(entry).body)
        : null;
}
</script>

<template>
    <AppLayout>
        <Head title="Quem me deve" />
        <div class="flex min-h-[calc(100dvh-var(--app-bar-height))] flex-col">
            <div class="px-4 empty:hidden sm:px-6"><FlashBanner /></div>

            <!-- ------------------------------------------------ title bar -->
            <TitleBar section="Vendas" title="Quem me deve" register>
                <template #actions v-if="customers.length">
                    <SearchField
                        v-model="search"
                        class="register-search"
                        label="Procurar cliente"
                        placeholder="Procurar cliente…"
                        :disabled="sending"
                    />
                    <AppButton
                        v-if="visibleSelection.length"
                        class="xl:hidden"
                        @click="focusComposer"
                    >
                        <Mail class="size-4" aria-hidden="true" /> Lembretes ({{
                            visibleSelection.length
                        }})
                    </AppButton>
                </template>
            </TitleBar>

            <!-- --------------------------------------------- the figures -->
            <div
                class="mx-4 mb-1 flex flex-wrap items-stretch overflow-hidden rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)] sm:mx-6 lg:mx-8"
            >
                <div
                    class="flex flex-[1_1_12.5rem] flex-col gap-1.5 border-[var(--ui-line)] px-4 py-[1.125rem] max-sm:border-b sm:border-e sm:px-6"
                >
                    <span class="text-xs text-[var(--ui-ink-3)]"
                        >Por receber</span
                    >
                    <span class="flex items-baseline gap-1">
                        <span
                            class="numeric text-2xl/none font-[650] tracking-[-0.03em] text-[var(--ui-ink)]"
                            >{{ wholeAmount(summary.outstanding_minor) }}</span
                        >
                        <span
                            class="text-xs font-semibold text-[var(--ui-ink-3)]"
                            >{{ currencyLabel }}</span
                        >
                    </span>
                    <span class="text-xs text-[var(--ui-ink-3)]">{{
                        plural(summary.customer_count, 'cliente', 'clientes')
                    }}</span>
                </div>
                <div
                    class="flex flex-[1_1_12.5rem] flex-col gap-1.5 border-[var(--ui-line)] px-4 py-[1.125rem] max-sm:border-b sm:border-e sm:px-6"
                >
                    <span class="text-xs text-[var(--ui-ink-3)]"
                        >Em atraso</span
                    >
                    <span class="flex items-baseline gap-1">
                        <span
                            class="numeric text-2xl/none font-[650] tracking-[-0.03em]"
                            :class="
                                summary.overdue_minor > 0
                                    ? 'text-[var(--ui-critical)]'
                                    : 'text-[var(--ui-ink)]'
                            "
                            >{{ wholeAmount(summary.overdue_minor) }}</span
                        >
                        <span
                            class="text-xs font-semibold text-[var(--ui-ink-3)]"
                            >{{ currencyLabel }}</span
                        >
                    </span>
                    <span class="text-xs text-[var(--ui-ink-3)]">{{
                        oldestDays > 0
                            ? `${plural(overdue.length, 'cliente', 'clientes')} · a mais antiga há ${plural(oldestDays, 'dia', 'dias')}`
                            : 'Nada vencido'
                    }}</span>
                </div>
                <div
                    class="flex flex-[2_1_23.75rem] flex-col justify-center gap-2.5 px-4 py-[1.125rem] sm:px-6"
                >
                    <template v-if="summary.outstanding_minor > 0">
                        <div
                            class="flex h-2 gap-0.5 overflow-clip rounded"
                            aria-hidden="true"
                        >
                            <span
                                v-for="bucket in totals.filter(
                                    (item) => item.total_minor > 0,
                                )"
                                :key="bucket.key"
                                :class="agingBucketColours[bucket.key]"
                                :style="{
                                    width: agingShare(
                                        bucket.total_minor,
                                        summary.outstanding_minor,
                                    ),
                                }"
                            />
                        </div>
                        <dl
                            class="flex flex-wrap gap-x-[1.125rem] gap-y-1 text-xs text-[var(--ui-ink-2)]"
                        >
                            <div
                                v-for="bucket in totals.filter(
                                    (item) => item.total_minor > 0,
                                )"
                                :key="bucket.key"
                                class="flex items-center gap-1.5"
                            >
                                <dt class="flex items-center gap-1.5">
                                    <span
                                        class="size-2 rounded-full"
                                        :class="agingBucketColours[bucket.key]"
                                        aria-hidden="true"
                                    />{{ bucket.label }}
                                </dt>
                                <dd
                                    class="numeric font-semibold text-[var(--ui-ink)]"
                                    :title="money(bucket.total_minor)"
                                >
                                    {{ compactAmount(bucket.total_minor) }}
                                </dd>
                            </div>
                        </dl>
                    </template>
                    <p v-else class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                        Nada por receber. Todas as facturas estão liquidadas.
                    </p>
                </div>
            </div>

            <p
                v-if="summary.over_limit_count > 0"
                class="flex items-center gap-2 border-b border-[var(--ui-line)] bg-[color-mix(in_oklch,var(--ui-warning)_8%,transparent)] px-4 py-2.5 text-[0.8125rem] text-[var(--ui-ink)] sm:px-6"
            >
                <TriangleAlert
                    class="size-3.5 shrink-0 text-[var(--ui-warning)]"
                    aria-hidden="true"
                />
                <span>
                    {{
                        plural(
                            summary.over_limit_count,
                            'cliente deve',
                            'clientes devem',
                        )
                    }}
                    mais do que o limite de crédito acordado. Vale a pena cobrar
                    antes de emitir mais.
                </span>
            </p>

            <div
                v-if="dueFollowUps.length > 0 || followUpsOpen"
                class="border-b border-[var(--ui-line)] px-4 py-4 sm:px-6"
            >
                <CollectionFollowUpQueue :entries="followUps" />
            </div>
            <p
                v-else-if="followUps.length > 0"
                class="flex items-center gap-2 border-b border-[var(--ui-line)] px-4 py-2 text-xs text-[var(--ui-ink-3)] sm:px-6"
            >
                <Phone class="size-3.5" aria-hidden="true" />
                {{
                    plural(
                        followUps.length,
                        'seguimento em aberto',
                        'seguimentos em aberto',
                    )
                }}, nenhum para hoje.
                <AppButton
                    variant="quiet"
                    size="xs"
                    class="px-1.5"
                    @click="followUpsOpen = true"
                    >Ver</AppButton
                >
            </p>

            <!-- ------------------------------------------- table + composer -->
            <div
                v-if="customers.length === 0"
                class="flex flex-1 flex-col items-center justify-center gap-2 py-20 text-center"
            >
                <CircleCheck
                    class="size-5 text-[var(--ui-positive)]"
                    aria-hidden="true"
                />
                <p class="text-sm font-semibold text-[var(--ui-ink)]">
                    Ninguém deve nada de momento
                </p>
                <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                    Quando um prazo passar, o lembrete aparece aqui, já escrito.
                </p>
            </div>

            <div
                v-else
                class="flex flex-1 flex-col items-stretch gap-5 p-4 sm:p-6 lg:px-8 xl:flex-row xl:items-start"
            >
                <section
                    aria-labelledby="debtors-title"
                    class="@container/debts min-w-0 flex-1 overflow-hidden rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                >
                    <h2 id="debtors-title" class="sr-only">
                        Clientes com saldo em aberto
                    </h2>
                    <p
                        v-if="preselectedSkipped > 0"
                        class="border-b border-[var(--ui-line)] px-4 py-2.5 text-[0.8125rem] text-[var(--ui-ink-3)] sm:px-6"
                    >
                        {{
                            plural(
                                preselectedSkipped,
                                'cliente escolhido não tem',
                                'clientes escolhidos não têm',
                            )
                        }}
                        nada vencido, por isso não
                        {{ preselectedSkipped === 1 ? 'aparece' : 'aparecem' }}
                        entre os que pode lembrar.
                    </p>

                    <div
                        :class="[
                            gridColumns,
                            'grid h-11 items-center border-b border-[var(--ui-line)] pe-4 text-end text-xs font-medium text-[var(--ui-ink-3)] max-md:hidden sm:pe-6',
                        ]"
                        aria-hidden="true"
                    >
                        <span />
                        <span class="px-2 text-start">Cliente</span>
                        <span class="px-2 @max-[56rem]/debts:hidden"
                            >A vencer</span
                        >
                        <span class="px-2 @max-[56rem]/debts:hidden">1–30</span>
                        <span class="px-2 @max-[56rem]/debts:hidden"
                            >31–60</span
                        >
                        <span
                            v-if="hasOldDebt"
                            class="px-2 @max-[56rem]/debts:hidden"
                            >Mais de 60</span
                        >
                        <span class="px-2">Total</span>
                        <span class="ps-4 text-start">A seguir</span>
                    </div>

                    <template
                        v-for="group in [
                            {
                                key: 'overdue',
                                label: 'Em atraso',
                                rows: shownOverdue,
                                all: filteredOverdue,
                            },
                            {
                                key: 'term',
                                label: 'Dentro do prazo',
                                rows: shownInTerm,
                                all: filteredInTerm,
                            },
                        ]"
                        :key="group.key"
                    >
                        <template v-if="group.all.length > 0">
                            <div
                                class="flex min-h-10 items-center gap-2 border-b border-[var(--ui-line)] bg-[var(--ui-head)] px-4 text-xs font-semibold text-[var(--ui-ink-2)] sm:px-6"
                            >
                                {{ group.label }}
                                <span
                                    class="numeric font-medium text-[var(--ui-ink-3)]"
                                    >{{ group.all.length }}</span
                                >
                                <button
                                    v-if="group.key === 'overdue'"
                                    type="button"
                                    class="ms-auto flex min-h-8 items-center gap-1.5 rounded-lg px-2 text-xs font-medium text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                                    :disabled="sending"
                                    @click="toggleVisible"
                                >
                                    {{
                                        allChecked
                                            ? 'Desmarcar visíveis'
                                            : 'Marcar visíveis'
                                    }}
                                </button>
                            </div>
                            <ul role="list">
                                <li
                                    v-for="row in group.rows"
                                    :key="row.customer_public_id ?? row.name"
                                    :class="[
                                        gridColumns,
                                        'flex items-center border-b border-[var(--ui-line)] pe-4 text-[0.8125rem] sm:pe-6 md:grid md:min-h-[3.875rem]',
                                        row.customer_public_id &&
                                        marked.has(row.customer_public_id)
                                            ? 'bg-[var(--ui-select)]'
                                            : 'hover:bg-[var(--ui-wash)]',
                                    ]"
                                >
                                    <label
                                        v-if="
                                            group.key === 'overdue' &&
                                            row.customer_public_id
                                        "
                                        class="grid w-11 shrink-0 cursor-pointer place-items-center self-stretch ps-1 md:w-auto md:ps-2.5"
                                    >
                                        <span class="sr-only"
                                            >Lembrar {{ row.name }}</span
                                        >
                                        <input
                                            type="checkbox"
                                            class="form-checkbox"
                                            :checked="
                                                marked.has(
                                                    row.customer_public_id,
                                                )
                                            "
                                            :disabled="
                                                sending ||
                                                sent.includes(
                                                    row.customer_public_id,
                                                )
                                            "
                                            @change="
                                                choose(row.customer_public_id)
                                            "
                                        />
                                    </label>
                                    <span
                                        v-else
                                        class="w-11 shrink-0 md:w-auto"
                                    />

                                    <span
                                        class="flex min-w-0 flex-1 items-center gap-2.5 px-2 py-2.5 md:py-1"
                                    >
                                        <EntityAvatar
                                            :name="row.name"
                                            size="sm"
                                            class="max-[380px]:hidden"
                                        />
                                        <span
                                            class="flex min-w-0 flex-col gap-px"
                                        >
                                            <component
                                                :is="
                                                    row.customer_public_id
                                                        ? Link
                                                        : 'span'
                                                "
                                                :href="
                                                    row.customer_public_id
                                                        ? showCustomer.url(
                                                              row.customer_public_id,
                                                          )
                                                        : undefined
                                                "
                                                class="w-fit max-w-full rounded font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                                :class="
                                                    row.customer_public_id
                                                        ? 'focus-ring hover:underline hover:decoration-[var(--ui-line-strong)] hover:underline-offset-2'
                                                        : ''
                                                "
                                                >{{ row.name }}</component
                                            >
                                            <span
                                                class="truncate text-xs text-[var(--ui-ink-3)]"
                                                >{{ customerNote(row)
                                                }}<span
                                                    v-if="row.over_limit"
                                                    class="text-[var(--ui-warning)]"
                                                >
                                                    · acima do limite</span
                                                ></span
                                            >
                                        </span>
                                    </span>

                                    <span
                                        class="px-2 text-end numeric text-[var(--ui-ink-2)] @max-[56rem]/debts:hidden"
                                        >{{
                                            bucketCell(row, 'current')
                                                ? wholeAmount(
                                                      bucketCell(
                                                          row,
                                                          'current',
                                                      ),
                                                  )
                                                : '—'
                                        }}</span
                                    >
                                    <span
                                        class="px-2 text-end numeric @max-[56rem]/debts:hidden"
                                        :class="
                                            bucketCell(row, 'd1_30')
                                                ? 'font-[550] text-[var(--ui-gold-ink)]'
                                                : 'text-[var(--ui-ink-3)]'
                                        "
                                        >{{
                                            bucketCell(row, 'd1_30')
                                                ? wholeAmount(
                                                      bucketCell(row, 'd1_30'),
                                                  )
                                                : '—'
                                        }}</span
                                    >
                                    <span
                                        class="px-2 text-end numeric @max-[56rem]/debts:hidden"
                                        :class="
                                            bucketCell(row, 'd31_60')
                                                ? 'font-[550] text-[var(--ui-warning)]'
                                                : 'text-[var(--ui-ink-3)]'
                                        "
                                        >{{
                                            bucketCell(row, 'd31_60')
                                                ? wholeAmount(
                                                      bucketCell(row, 'd31_60'),
                                                  )
                                                : '—'
                                        }}</span
                                    >
                                    <span
                                        v-if="hasOldDebt"
                                        class="px-2 text-end numeric @max-[56rem]/debts:hidden"
                                        :class="
                                            bucketCell(
                                                row,
                                                'd61_90',
                                                'd90_plus',
                                            )
                                                ? 'font-[550] text-[var(--ui-critical)]'
                                                : 'text-[var(--ui-ink-3)]'
                                        "
                                        >{{
                                            bucketCell(
                                                row,
                                                'd61_90',
                                                'd90_plus',
                                            )
                                                ? wholeAmount(
                                                      bucketCell(
                                                          row,
                                                          'd61_90',
                                                          'd90_plus',
                                                      ),
                                                  )
                                                : '—'
                                        }}</span
                                    >
                                    <span
                                        class="min-w-0 shrink-0 px-2 text-end numeric font-semibold text-[var(--ui-ink)]"
                                        :title="bucketSummary(row)"
                                        >{{
                                            wholeAmount(row.outstanding_minor)
                                        }}</span
                                    >
                                    <span
                                        class="min-w-0 ps-4 pe-0 max-md:hidden"
                                    >
                                        <component
                                            :is="
                                                nextStep(row)?.href
                                                    ? Link
                                                    : 'button'
                                            "
                                            v-if="nextStep(row)"
                                            :href="nextStep(row)?.href"
                                            :type="
                                                nextStep(row)?.href
                                                    ? undefined
                                                    : 'button'
                                            "
                                            :aria-label="
                                                nextStep(row)?.label +
                                                ' · ' +
                                                row.name
                                            "
                                            @click="
                                                !nextStep(row)?.href &&
                                                review(row.customer_public_id)
                                            "
                                            class="inline-flex min-h-7 max-w-full items-center gap-1.5 rounded-lg ps-[0.4375rem] pe-2 text-xs font-[550] whitespace-nowrap focus-ring transition hover:brightness-95 pointer-coarse:min-h-11"
                                            :class="nextStep(row)!.tone"
                                        >
                                            <component
                                                :is="nextStep(row)!.icon"
                                                class="size-[0.8125rem] shrink-0"
                                                aria-hidden="true"
                                            />
                                            <span class="truncate">{{
                                                nextStep(row)!.label
                                            }}</span>
                                        </component>
                                        <span
                                            v-else
                                            class="text-[var(--ui-ink-3)]"
                                            >—</span
                                        >
                                    </span>
                                </li>
                            </ul>
                            <div
                                v-if="group.rows.length < group.all.length"
                                class="flex items-center gap-3 border-b border-[var(--ui-line)] px-4 py-2 sm:px-6"
                            >
                                <span class="text-xs text-[var(--ui-ink-3)]">{{
                                    group.key === 'overdue' &&
                                    preselected.length > 0
                                        ? 'Os clientes que escolheu.'
                                        : `${group.rows.length} de ${group.all.length}`
                                }}</span>
                                <AppButton
                                    variant="quiet"
                                    size="xs"
                                    @click="
                                        group.key === 'overdue'
                                            ? (everyOverdueShown = true)
                                            : (everyInTermShown = true)
                                    "
                                >
                                    Ver todos
                                </AppButton>
                            </div>
                        </template>
                    </template>

                    <p
                        v-if="!filteredOverdue.length && !filteredInTerm.length"
                        class="px-5 py-10 text-center text-sm text-[var(--ui-ink-2)]"
                        role="status"
                    >
                        Não encontrámos clientes com este nome.
                    </p>
                    <p
                        v-if="!term && shares.length > 1"
                        class="px-4 pt-4 text-xs/5 text-[var(--ui-ink-3)] sm:px-6"
                    >
                        {{ concentrationLine(shares, summary.customer_count) }}
                    </p>
                    <p
                        class="px-4 pt-2 pb-6 text-xs/5 text-[var(--ui-ink-3)] sm:px-6"
                    >
                        Valores na moeda da empresa, saldos actuais, sem
                        conversão cambial. A idade conta a partir do vencimento
                        acordado.
                    </p>
                    <ul class="sr-only">
                        <li v-for="row in matching(customers)" :key="row.name">
                            {{ row.name }}: {{ bucketSummary(row) }}
                        </li>
                    </ul>
                </section>

                <!-- ------------------------------------------ the composer -->
                <aside
                    aria-labelledby="prepared-title"
                    ref="composer"
                    tabindex="-1"
                    class="flex min-w-0 scroll-mt-20 flex-col rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)] outline-none xl:sticky xl:inset-bs-20 xl:max-h-[calc(100dvh-6rem)] xl:w-[22.5rem] xl:shrink-0"
                >
                    <div class="flex flex-col gap-3 px-5 pt-4">
                        <div class="flex items-center gap-2">
                            <h2
                                id="prepared-title"
                                class="flex-1 text-sm font-semibold text-[var(--ui-ink)]"
                            >
                                Lembretes
                            </h2>
                            <span
                                v-if="prepared.length > 0"
                                class="text-xs text-[var(--ui-ink-3)]"
                                >{{
                                    plural(
                                        prepared.length,
                                        'cliente',
                                        'clientes',
                                    )
                                }}</span
                            >
                        </div>
                        <div
                            v-if="activeEntry"
                            class="flex items-center gap-1.5"
                        >
                            <SelectInput
                                class="min-w-0 flex-1"
                                :model-value="activeEntry.id"
                                aria-label="Lembrete a rever"
                                :options="reminderOptions"
                                @update:model-value="
                                    activeReminder = String($event)
                                "
                            />
                            <template v-if="prepared.length > 1">
                                <button
                                    v-for="direction in [-1, 1]"
                                    :key="direction"
                                    type="button"
                                    :aria-label="
                                        direction < 0
                                            ? 'Lembrete anterior'
                                            : 'Lembrete seguinte'
                                    "
                                    :disabled="
                                        !prepared[activeIndex + direction]
                                    "
                                    class="grid size-8 shrink-0 place-items-center rounded-lg text-[var(--ui-ink-2)] focus-ring transition hover:bg-[var(--ui-wash)] disabled:opacity-35 pointer-coarse:size-10"
                                    @click="
                                        activeReminder =
                                            prepared[activeIndex + direction]
                                                ?.id ?? null
                                    "
                                >
                                    <component
                                        :is="
                                            direction < 0
                                                ? ChevronLeft
                                                : ChevronRight
                                        "
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </button>
                            </template>
                        </div>
                        <div
                            v-if="failed.length"
                            class="flex items-center justify-between gap-2 rounded-lg bg-[var(--ui-critical-wash)] p-3 text-xs text-[var(--ui-critical)]"
                            role="alert"
                        >
                            Falhou a preparação de
                            {{
                                plural(failed.length, 'lembrete', 'lembretes')
                            }}.
                            <AppButton size="xs" @click="retryFailed"
                                >Tentar de novo</AppButton
                            >
                        </div>
                        <p
                            v-else-if="loadingDrafts"
                            class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                            role="status"
                        >
                            A preparar lembretes…
                        </p>
                    </div>

                    <div
                        class="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto overscroll-contain px-5 py-3.5"
                    >
                        <div
                            v-if="
                                activeEntry === null &&
                                !loadingDrafts &&
                                !failed.length
                            "
                            class="flex flex-1 flex-col items-center justify-center gap-1.5 py-10 text-center"
                        >
                            <Mail
                                class="size-5 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            <p
                                class="text-[0.8125rem] font-semibold text-[var(--ui-ink)]"
                            >
                                {{
                                    overdue.length === 0
                                        ? 'Nada para lembrar'
                                        : 'Escolha a quem lembrar'
                                }}
                            </p>
                            <p
                                class="max-w-[16rem] text-xs/5 text-[var(--ui-ink-3)]"
                            >
                                {{
                                    overdue.length === 0
                                        ? 'Quando um prazo passar, o lembrete aparece aqui, já escrito.'
                                        : 'Marque um cliente em atraso e o lembrete aparece aqui, já escrito, para rever.'
                                }}
                            </p>
                        </div>

                        <template v-else-if="activeEntry">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="inline-flex h-6 items-center rounded-md bg-[var(--ui-well)] px-2 text-xs font-[550] text-[var(--ui-ink-2)]"
                                    >{{
                                        activeEntry.draft.tone === 'firm'
                                            ? 'Tom firme'
                                            : 'Tom cordial'
                                    }}</span
                                >
                                <span
                                    v-if="sent.includes(activeEntry.id)"
                                    class="inline-flex h-6 items-center gap-1 rounded-md bg-[var(--ui-positive-wash)] px-2 text-xs font-[550] text-[var(--ui-positive)]"
                                    ><CircleCheck
                                        class="size-3"
                                        aria-hidden="true"
                                    />Enviado</span
                                >
                                <span class="flex-1" />
                                <a
                                    v-if="whatsAppLink(activeEntry)"
                                    :href="whatsAppLink(activeEntry)!"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex h-6 items-center gap-1 rounded-md px-1.5 text-xs font-medium text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
                                    ><MessageCircle
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />WhatsApp</a
                                >
                                <button
                                    v-if="
                                        activeEntry.draft.to !== null &&
                                        !sent.includes(activeEntry.id)
                                    "
                                    type="button"
                                    class="inline-flex h-6 items-center rounded-md px-1.5 text-xs font-medium text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
                                    @click="
                                        startEditing(
                                            activeEntry.id,
                                            activeEntry.draft,
                                        )
                                    "
                                >
                                    {{
                                        editing === activeEntry.id
                                            ? 'Concluir'
                                            : 'Editar'
                                    }}
                                </button>
                            </div>

                            <p
                                v-if="activeEntry.draft.to === null"
                                class="rounded-lg bg-[var(--ui-critical-wash)] px-3 py-2.5 text-[0.8125rem]/5 text-[var(--ui-ink)]"
                                role="alert"
                            >
                                {{ activeEntry.row.name }} não tem email
                                registado. Adicione um na ficha do cliente para
                                poder enviar.
                            </p>

                            <div
                                v-else
                                class="flex flex-col rounded-[10px] bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                            >
                                <div
                                    class="flex flex-col gap-1.5 border-b border-[var(--ui-line)] px-3.5 py-2.5 text-[0.78125rem]"
                                >
                                    <span class="flex gap-2"
                                        ><span
                                            class="w-14 shrink-0 text-[var(--ui-ink-3)]"
                                            >Para</span
                                        ><span
                                            class="min-w-0 truncate text-[var(--ui-ink)]"
                                            >{{ activeEntry.draft.to }}</span
                                        ></span
                                    >
                                    <span
                                        v-if="editing !== activeEntry.id"
                                        class="flex gap-2"
                                        ><span
                                            class="w-14 shrink-0 text-[var(--ui-ink-3)]"
                                            >Assunto</span
                                        ><span
                                            class="min-w-0 font-[550] text-[var(--ui-ink)]"
                                            >{{
                                                wordsFor(activeEntry).subject
                                            }}</span
                                        ></span
                                    >
                                </div>

                                <div
                                    v-if="editing === activeEntry.id"
                                    class="flex flex-col gap-2 p-3.5"
                                >
                                    <label
                                        :for="`subject-${activeEntry.id}`"
                                        class="text-xs font-medium text-[var(--ui-ink-2)]"
                                        >Assunto</label
                                    >
                                    <input
                                        :id="`subject-${activeEntry.id}`"
                                        v-model="edited[activeEntry.id].subject"
                                        type="text"
                                        maxlength="150"
                                        class="form-input"
                                    />
                                    <label
                                        :for="`body-${activeEntry.id}`"
                                        class="mt-1 text-xs font-medium text-[var(--ui-ink-2)]"
                                        >Mensagem</label
                                    >
                                    <textarea
                                        :id="`body-${activeEntry.id}`"
                                        v-model="edited[activeEntry.id].body"
                                        rows="10"
                                        maxlength="4000"
                                        class="form-input"
                                    />
                                </div>
                                <div v-else class="flex flex-col gap-2.5 p-3.5">
                                    <p
                                        class="text-[0.8125rem]/[1.55] whitespace-pre-line text-[var(--ui-ink)]"
                                    >
                                        {{ wordsFor(activeEntry).body }}
                                    </p>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div
                        class="flex items-center gap-2 border-t border-[var(--ui-line)] p-5"
                    >
                        <span
                            class="flex-1 text-[0.71875rem]/[1.4] text-[var(--ui-ink-3)]"
                            >Só sai quando enviar. Fica registado em cada
                            cliente.</span
                        >
                        <AppButton
                            variant="gold"
                            size="sm"
                            :disabled="
                                toSend.length === 0 ||
                                sending ||
                                loadingDrafts ||
                                failed.length > 0
                            "
                            @click="sendAll"
                        >
                            <LoaderCircle
                                v-if="sending || loadingDrafts"
                                class="size-3.5 animate-spin"
                                aria-hidden="true"
                            />
                            <Send v-else class="size-3.5" aria-hidden="true" />
                            {{
                                toSend.length === 0
                                    ? 'Enviar'
                                    : `Enviar ${toSend.length}`
                            }}
                        </AppButton>
                    </div>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>
