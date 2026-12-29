<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Check,
    CircleCheck,
    FileSpreadsheet,
    FileUp,
    Undo2,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatementImport from '@/components/StatementImport.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { displayDate, financePeriods } from '@/lib/dates';
import { displayMoney } from '@/lib/purchases';
import { decide, index } from '@/routes/bank';
import { index as closeMonth } from '@/routes/month-end';
import type { Register } from '@/types/register';
interface Match {
    classification: string;
    target: string | null;
    label: string;
    date: string | null;
    reason: string;
}
interface Movement {
    id: string;
    date: string;
    account: string;
    description: string;
    reference: string | null;
    amount: number;
    currency: string;
    revision: number;
    category: string | null;
    label: string | null;
    note: string | null;
    reviewedAt: string | null;
    options: Match[];
}
interface Filters {
    status: string;
    month: string | null;
    account: string | null;
    batch: string | null;
}
const props = defineProps<{
    company: string;
    currency: string;
    latest: string;
    filters: Filters;
    pending: number;
    total: number;
    movements: Register<Movement>;
    categories: Record<string, string>;
    accounts: { value: string; label: string; currency: string }[];
}>();
const statements = ref(false);
const focus = ref<Movement | null>(null);
const selection = ref<string>('');
const form = useForm({
    company: props.company,
    revision: 0,
    classification: '',
    target: null as string | null,
    note: '',
    confirmed: false,
});
const statuses = computed(() => [
    { value: 'pending', label: 'Por rever', count: props.pending },
    {
        value: 'reviewed',
        label: 'Conferidos',
        count: props.total - props.pending,
    },
    { value: 'all', label: 'Todos', count: props.total },
]);
const accountOptions = computed(() => [
    { value: '', label: 'Todas as contas' },
    ...props.accounts.map((a) => ({
        value: a.value,
        label: a.label + ' · ' + a.currency,
    })),
]);
const months = computed(() => [
    { value: '', label: 'Todos os meses' },
    ...financePeriods(props.latest),
]);
const money = (row: Movement) =>
    (row.amount > 0 ? '+' : '') + displayMoney(row.amount, row.currency);
const options = computed(() => {
    const row = focus.value;

    if (!row) {
        return [];
    }

    const more = Object.entries(props.categories)
        .filter(
            ([id]) =>
                (id !== 'fee' || row.amount < 0) &&
                !row.options.some((m) => m.classification === id),
        )
        .map(([id, label]): Match => ({
            label,
            classification: id,
            target: null,
            date: null,
            reason: '',
        }));

    return [...row.options, ...more];
});
const chosen = computed(() =>
    options.value.find(
        (option) =>
            (option.target ?? option.classification) === selection.value,
    ),
);
const canSubmit = computed(() =>
    Boolean(
        chosen.value &&
        !form.processing &&
        (chosen.value.classification !== 'other' || form.note.trim()),
    ),
);
const message = computed(() => Object.values(form.errors)[0]);
function filter(values: Partial<Filters>) {
    router.get(
        index.url(),
        { ...props.filters, ...values, company: props.company },
        { preserveScroll: true },
    );
}
function review(row: Movement) {
    if (form.processing || row.category) {
        return;
    }

    form.reset();
    form.clearErrors();
    focus.value = row;
    selection.value =
        row.options.length === 1
            ? (row.options[0].target ?? row.options[0].classification)
            : '';
}
function apply() {
    const row = focus.value;
    const match = chosen.value;

    if (!row || !match || !canSubmit.value) {
        return;
    }

    form.revision = row.revision;
    form.target = match.target;
    form.classification = match.classification;
    form.confirmed = true;
    form.submit(decide(row.id), {
        preserveScroll: true,
        onSuccess: () => {
            focus.value = null;
            form.reset();
        },
    });
}
async function reopen(row: Movement) {
    if (
        form.processing ||
        !row.category ||
        !(await confirmAction({
            title: 'Reabrir movimento?',
            message:
                row.description +
                ' · ' +
                money(row) +
                '. A classificação será removida. A conta e o documento permanecem inalterados.',
            confirmLabel: 'Reabrir movimento',
        }))
    ) {
        return;
    }

    form.reset();
    form.clearErrors();
    form.revision = row.revision;
    form.classification = 'reopen';
    form.confirmed = true;
    form.submit(decide(row.id), { preserveScroll: true });
}
</script>
<template>
    <AppLayout>
        <Head title="Reconciliação bancária" />
        <div class="page-shell pb-16">
            <TitleBar section="Compras" title="Reconciliação bancária">
                <template #actions>
                    <AppButton
                        :href="
                            closeMonth.url({
                                query: {
                                    month: filters.month || latest,
                                    company,
                                },
                            })
                        "
                        >Fecho mensal</AppButton
                    >
                    <AppButton variant="ink" @click="statements = true"
                        ><FileUp aria-hidden="true" class="size-4" />Importar
                        extracto</AppButton
                    >
                </template>
            </TitleBar>
            <div class="px-4 sm:px-6 lg:px-8">
                <div
                    v-if="filters.batch"
                    class="mb-5 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--ui-wash)] px-4 py-2 text-sm"
                >
                    <span class="flex items-center gap-2 font-medium"
                        ><FileSpreadsheet
                            class="size-4"
                            aria-hidden="true"
                        />Extracto importado</span
                    >
                    <AppButton
                        size="sm"
                        variant="quiet"
                        @click="filter({ batch: null })"
                        ><X class="size-4" aria-hidden="true" />Ver todos os
                        extractos</AppButton
                    >
                </div>
                <div
                    class="flex flex-wrap items-end justify-between gap-x-6 gap-y-4 border-b border-[var(--ui-line)]"
                >
                    <nav
                        aria-label="Estado do movimento"
                        class="flex min-w-0 flex-wrap gap-x-4 sm:gap-x-6"
                    >
                        <button
                            v-for="tab in statuses"
                            :key="tab.value"
                            type="button"
                            class="flex items-center gap-1.5 border-b-2 py-3.5 text-[0.8125rem] font-medium focus-ring sm:text-sm"
                            :class="
                                filters.status === tab.value
                                    ? 'border-current text-[var(--ui-ink)]'
                                    : 'border-transparent text-[var(--ui-ink-3)] hover:text-[var(--ui-ink)]'
                            "
                            :aria-current="
                                filters.status === tab.value
                                    ? 'page'
                                    : undefined
                            "
                            @click="filter({ status: tab.value })"
                        >
                            {{ tab.label
                            }}<span
                                class="text-xs text-[var(--ui-ink-3)] tabular-nums"
                                >{{ tab.count }}</span
                            >
                        </button>
                    </nav>
                    <div
                        class="flex min-w-0 flex-wrap gap-2 pb-3 max-lg:order-first max-lg:w-full"
                    >
                        <SelectInput
                            aria-label="Filtrar por conta"
                            :model-value="filters.account ?? ''"
                            :options="accountOptions"
                            class="min-w-0 max-sm:w-full sm:w-52"
                            @update:model-value="
                                (value) => filter({ account: value || null })
                            "
                        />
                        <SelectInput
                            aria-label="Filtrar por mês"
                            :model-value="filters.month ?? ''"
                            :options="months"
                            class="min-w-0 max-sm:w-full sm:w-48"
                            @update:model-value="
                                (value) => filter({ month: value || null })
                            "
                        />
                    </div>
                </div>
                <p
                    v-if="message && !focus"
                    role="alert"
                    class="mt-4 text-sm text-red-700 dark:text-red-300"
                >
                    {{ message }}
                </p>
                <section
                    v-if="movements.data.length"
                    aria-label="Movimentos bancários"
                >
                    <div
                        class="hidden border-b border-[var(--ui-line)] py-3 text-xs font-medium text-[var(--ui-ink-3)] lg:grid lg:grid-cols-[minmax(0,1.15fr)_minmax(8rem,.55fr)_minmax(0,1fr)_6rem] lg:gap-6"
                        aria-hidden="true"
                    >
                        <span>Movimento</span
                        ><span class="text-right">Montante</span
                        ><span>Correspondência</span>
                    </div>
                    <article
                        v-for="row in movements.data"
                        :key="row.id"
                        class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-4 border-b border-[var(--ui-line)] py-4 lg:grid-cols-[minmax(0,1.15fr)_minmax(8rem,.55fr)_minmax(0,1fr)_6rem] lg:gap-6 lg:py-5"
                    >
                        <div
                            class="flex min-w-0 items-center gap-3 max-sm:col-span-2"
                        >
                            <div
                                class="grid size-9 shrink-0 place-items-center rounded-full"
                                :class="
                                    row.amount > 0
                                        ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                                        : 'bg-[var(--ui-wash)] text-[var(--ui-ink-2)]'
                                "
                            >
                                <ArrowDownLeft
                                    v-if="row.amount > 0"
                                    aria-hidden="true"
                                    class="size-[1.125rem]"
                                />
                                <ArrowUpRight
                                    v-else
                                    aria-hidden="true"
                                    class="size-[1.125rem]"
                                />
                            </div>
                            <div class="min-w-0 space-y-1 wrap-anywhere">
                                <h2 class="text-sm font-[550]">
                                    {{ row.description }}
                                </h2>
                                <p class="text-xs/4 text-[var(--ui-ink-3)]">
                                    {{ displayDate(row.date) }} ·
                                    {{ row.account
                                    }}<span
                                        v-if="
                                            row.reference &&
                                            row.reference !== row.description
                                        "
                                    >
                                        · {{ row.reference }}</span
                                    >
                                </p>
                            </div>
                        </div>
                        <div
                            class="text-sm font-[550] wrap-anywhere tabular-nums max-sm:col-span-2 max-sm:pl-12 sm:text-right"
                            :class="
                                row.amount > 0
                                    ? 'text-emerald-700 dark:text-emerald-400'
                                    : ''
                            "
                        >
                            {{ money(row) }}
                        </div>
                        <div
                            class="min-w-0 space-y-1 wrap-anywhere max-sm:pl-0 sm:max-lg:pl-12"
                        >
                            <template v-if="row.category">
                                <p
                                    class="flex items-center gap-1.5 text-sm font-medium"
                                >
                                    <CircleCheck
                                        class="size-4 shrink-0 text-emerald-600"
                                        aria-hidden="true"
                                    />{{ row.label }}
                                </p>
                                <p class="text-xs/4 text-[var(--ui-ink-3)]">
                                    {{
                                        row.note ? row.note + ' · ' : ''
                                    }}Conferido em {{ row.reviewedAt }}
                                </p>
                            </template>
                            <template v-else-if="row.options.length">
                                <p class="text-sm font-medium">
                                    {{ row.options[0].label }}
                                </p>
                                <p class="text-xs/4 text-[var(--ui-ink-3)]">
                                    {{ row.options[0].reason
                                    }}<span v-if="row.options.length > 1">
                                        · {{ row.options.length }} opções</span
                                    >
                                </p>
                            </template>
                            <p v-else class="text-sm text-[var(--ui-ink-3)]">
                                Sem correspondência
                            </p>
                        </div>
                        <div class="justify-self-end">
                            <AppButton
                                v-if="!row.category"
                                size="sm"
                                :disabled="form.processing"
                                :aria-label="'Rever ' + row.description"
                                @click="review(row)"
                                >Rever</AppButton
                            >
                            <AppButton
                                v-else
                                size="sm"
                                variant="quiet"
                                :disabled="form.processing"
                                :aria-label="'Reabrir ' + row.description"
                                @click="reopen(row)"
                                ><Undo2
                                    aria-hidden="true"
                                    class="size-3.5"
                                />Reabrir</AppButton
                            >
                        </div>
                    </article>
                    <RegisterFooter :page="movements" />
                    <p
                        class="mt-5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        As sugestões comparam o valor e a moeda com os
                        documentos e pagamentos da empresa. A conferência não
                        regista pagamentos nem emite recibos.
                    </p>
                </section>
                <div
                    v-else
                    class="mx-auto flex max-w-sm flex-col items-center gap-3 py-16 text-center sm:py-24"
                >
                    <CircleCheck
                        v-if="
                            total &&
                            pending === 0 &&
                            filters.status === 'pending'
                        "
                        class="size-7 text-emerald-600"
                        aria-hidden="true"
                    />
                    <FileSpreadsheet
                        v-else
                        class="size-7 text-[var(--ui-ink-3)]"
                        aria-hidden="true"
                    />
                    <template v-if="!accounts.length">
                        <h2 class="text-lg font-semibold">
                            Comece pelo extracto do banco
                        </h2>
                        <p class="text-sm/6 text-[var(--ui-ink-3)]">
                            Importe um ficheiro CSV ou Excel e compare cada
                            movimento com as facturas, despesas e pagamentos da
                            empresa.
                        </p>
                        <AppButton class="mt-2" @click="statements = true"
                            >Escolher ficheiro</AppButton
                        >
                    </template>
                    <template
                        v-else-if="
                            total && !pending && filters.status === 'pending'
                        "
                    >
                        <h2 class="text-lg font-semibold">
                            Movimentos conferidos
                        </h2>
                        <AppButton @click="filter({ status: 'reviewed' })"
                            >Ver conferidos</AppButton
                        >
                    </template>
                    <template v-else>
                        <h2 class="text-lg font-semibold">
                            Sem movimentos nesta selecção
                        </h2>
                        <AppButton
                            @click="
                                filter({
                                    account: null,
                                    batch: null,
                                    month: null,
                                    status: 'all',
                                })
                            "
                            >Limpar filtros</AppButton
                        >
                    </template>
                </div>
            </div>
            <StatementImport
                :open="statements"
                :company="company"
                :currency="currency"
                :accounts="accounts"
                :account="filters.account"
                @close="statements = false"
            />
            <RecordDialog
                :open="!!focus"
                :eyebrow="focus?.account"
                title="Conferir movimento"
                @close="!form.processing && (focus = null)"
            >
                <form v-if="focus" class="space-y-5" @submit.prevent="apply">
                    <div
                        class="flex flex-wrap justify-between gap-3 border-b border-[var(--ui-line)] pb-4"
                    >
                        <div class="min-w-0 flex-1 basis-44 wrap-anywhere">
                            <p class="text-sm font-semibold">
                                {{ focus.description }}
                            </p>
                            <p
                                class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                {{ displayDate(focus.date)
                                }}<span v-if="focus.reference">
                                    · {{ focus.reference }}</span
                                >
                            </p>
                        </div>
                        <p class="text-base font-semibold tabular-nums">
                            {{ money(focus) }}
                        </p>
                    </div>
                    <fieldset :disabled="form.processing" class="min-w-0">
                        <legend class="mb-2 text-[0.8125rem] font-medium">
                            Escolha a correspondência ou classifique o movimento
                        </legend>
                        <div class="space-y-1">
                            <button
                                v-for="option in options"
                                :key="option.target ?? option.classification"
                                type="button"
                                class="flex w-full items-center gap-3 rounded-lg border px-3 py-2.5 text-left text-sm focus-ring"
                                :class="
                                    selection ===
                                    (option.target ?? option.classification)
                                        ? 'border-[var(--ui-ink)] bg-[var(--ui-wash)]'
                                        : 'border-[var(--ui-line)] hover:bg-[var(--ui-wash)]'
                                "
                                :aria-pressed="
                                    selection ===
                                    (option.target ?? option.classification)
                                "
                                @click="
                                    selection =
                                        option.target ?? option.classification
                                "
                            >
                                <span class="min-w-0 flex-1 wrap-anywhere">
                                    <span class="font-medium">{{
                                        option.label
                                    }}</span>
                                    <span
                                        v-if="option.reason"
                                        class="mt-0.5 block text-xs text-[var(--ui-ink-3)]"
                                        >{{ option.reason
                                        }}<span v-if="option.date">
                                            ·
                                            {{ displayDate(option.date) }}</span
                                        ></span
                                    > </span
                                ><Check
                                    v-if="
                                        selection ===
                                        (option.target ?? option.classification)
                                    "
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                />
                            </button>
                        </div>
                    </fieldset>
                    <FormField
                        for="bank-note"
                        label="Nota interna"
                        :optional="selection !== 'other'"
                    >
                        <input
                            id="bank-note"
                            v-model="form.note"
                            class="form-input"
                            maxlength="240"
                            autocomplete="off"
                            :required="selection === 'other'"
                            :disabled="form.processing"
                        />
                    </FormField>
                    <p class="text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                        Esta conferência não altera o saldo da factura ou da
                        despesa. O registo do pagamento e a emissão de recibos
                        são passos separados.
                    </p>
                    <p
                        v-if="message"
                        role="alert"
                        class="text-sm text-red-700 dark:text-red-300"
                    >
                        {{ message }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <AppButton
                            variant="quiet"
                            :disabled="form.processing"
                            @click="focus = null"
                            >Voltar</AppButton
                        >
                        <AppButton
                            type="submit"
                            variant="ink"
                            :disabled="!canSubmit"
                            >{{
                                form.processing
                                    ? 'A confirmar…'
                                    : 'Confirmar movimento'
                            }}</AppButton
                        >
                    </div>
                </form>
            </RecordDialog>
        </div>
    </AppLayout>
</template>
