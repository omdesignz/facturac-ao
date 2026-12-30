<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import {
    Wallet,
    ArrowLeft,
    ArrowDownToLine,
    FileText,
    Paperclip,
    Plus,
    Package,
    Undo2,
    X,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FileInput from '@/components/FileInput.vue';
import FormField from '@/components/FormField.vue';
import SelectInput from '@/components/SelectInput.vue';
import SupplierNif from '@/components/SupplierNif.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { displayDate } from '@/lib/dates';
import { minorToInputString, parseMoneyToMinor } from '@/lib/pos';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import type { Supplier } from '@/lib/purchases';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { index } from '@/routes/expenses';
import {
    attach,
    download,
    pay,
    reverse,
    schedule,
    statement,
} from '@/routes/payables';
import { items as purchaseItems } from '@/routes/supply';

interface Payment {
    id: string;
    date: string;
    amount: number;
    reference: string | null;
    voided: string | null;
    reason: string | null;
}
const props = defineProps<{
    company: string;
    today: string;
    expense: {
        id: string;
        number: string;
        type: string;
        currency: string;
        date: string;
        category: string;
        supplier: Supplier;
        paid: number;
        gross: number;
        open: number | null;
        due: string | null;
        reminder: number | null;
        revision: number;
    };
    payments: Payment[];
    attachments: {
        id: string;
        bytes: number;
        extension: string;
        payment: string | null;
        date: string;
    }[];
}>();
const available = computed(() => props.expense.gross - props.expense.paid);
const money = (minor: number) => displayMoney(minor, props.expense.currency);
const charge = ref('');
const order = useForm({
    company: props.company,
    revision: props.expense.revision,
    due_on: props.expense.due,
    reminder_days: String(props.expense.reminder ?? ''),
});
const payment = useForm({
    company: props.company,
    revision: props.expense.revision,
    request_id: '',
    paid_on: props.today as string | null,
    amount_minor: 0,
    reference: '',
    confirmed: false,
});
const cancel = useForm({
    company: props.company,
    revision: props.expense.revision,
    reason: '',
    confirmed: false,
});
const proof = useForm({
    company: props.company,
    payment: '',
    file: null as File | null,
});
const paymentOpen = ref(false);
const undoing = ref('');
const fileKey = ref(0);
const evidence = ref<HTMLFormElement>();
const amount = computed(() => parseMoneyToMinor(charge.value));
const saving = computed(
    () =>
        order.processing ||
        payment.processing ||
        cancel.processing ||
        proof.processing,
);
const alerts = [
    { value: '', label: 'Sem aviso' },
    { value: '7', label: '7 dias antes' },
    { value: '3', label: '3 dias antes' },
    { value: '1', label: 'Na véspera' },
    { value: '0', label: 'No próprio dia' },
];
const paymentOptions = computed(() => [
    { value: '', label: 'Documento de compra' },
    ...props.payments
        .filter((entry) => !entry.voided)
        .map((entry, i) => ({
            value: entry.id,
            label: paymentLabel(entry, i),
        })),
]);
function paymentLabel(p: Payment, i: number) {
    return (
        displayDate(p.date) +
        ' · ' +
        money(p.amount) +
        (p.reference
            ? ' · ' + p.reference
            : ' · ' + (props.payments.length - i))
    );
}
function proofLabel(id: string | null) {
    const p = props.payments.find((entry) => entry.id === id);

    return p
        ? (p.voided ? 'Estornado · ' : 'Pagamento · ') +
              paymentLabel(p, props.payments.indexOf(p))
        : 'Documento de compra';
}
const warning = computed(
    () =>
        order.errors.revision ||
        payment.errors.revision ||
        cancel.errors.revision ||
        payment.errors.request_id,
);
const modified = computed(
    () =>
        order.due_on !== props.expense.due ||
        order.reminder_days !== String(props.expense.reminder ?? ''),
);
useUnsavedChanges(
    () =>
        modified.value ||
        !!proof.file ||
        !!cancel.reason ||
        !!payment.reference ||
        !!charge.value,
    () => saving.value,
);
watch(
    () => order.due_on,
    (value) => {
        if (!value || value <= props.today) {
            order.reminder_days = '';
        }
    },
);
function saveDue() {
    if (saving.value || !modified.value) {
        return;
    }

    order.revision = props.expense.revision;
    order.put(schedule.url(props.expense.id), { preserveScroll: true });
}
function finishPayment() {
    payment.reset();
    payment.clearErrors();
    charge.value = '';
    paymentOpen.value = false;
}
async function record() {
    const minor = amount.value;

    if (!minor || minor > available.value || !payment.paid_on || saving.value) {
        return;
    }

    const revision = props.expense.revision;

    if (
        !(await confirmAction({
            title: 'Registar ' + money(minor) + '?',
            message:
                'Confirme que o pagamento a ' +
                (props.expense.supplier.name || props.expense.supplier.nif) +
                ' já foi efectuado. Este registo interno não transfere dinheiro nem emite recibos.',
            confirmLabel: 'Registar pagamento',
            tone: 'neutral',
        }))
    ) {
        return;
    }

    payment.request_id ||= crypto.randomUUID();
    payment.revision = revision;
    payment.amount_minor = minor;
    payment.confirmed = true;
    payment.post(pay.url(props.expense.id), {
        preserveScroll: true,
        onSuccess: finishPayment,
    });
}
async function undo(entry: Payment) {
    if (saving.value || cancel.reason.trim().length < 3) {
        return;
    }

    const revision = props.expense.revision;

    if (
        !(await confirmAction({
            title: 'Estornar o registo de ' + money(entry.amount) + '?',
            message:
                'O saldo em aberto será recalculado. O movimento e o motivo ficam no histórico. Nenhuma operação será enviada ao banco.',
            confirmLabel: 'Estornar registo',
            tone: 'danger',
        }))
    ) {
        return;
    }

    cancel.revision = revision;
    cancel.confirmed = true;
    cancel.post(reverse.url([props.expense.id, entry.id]), {
        preserveScroll: true,
        onSuccess: () => {
            cancel.reset();
            undoing.value = '';

            if (proof.payment === entry.id) {
                proof.payment = '';
            }
        },
    });
}
function selectFile(event: Event) {
    proof.clearErrors();
    proof.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}
function upload() {
    if (!proof.file || saving.value) {
        return;
    }

    proof.post(attach.url(props.expense.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            proof.reset();
            fileKey.value++;
        },
    });
}
</script>

<template>
    <AppLayout>
        <Head :title="purchaseReference(expense) + ' · Pagamentos'" />
        <div class="page-shell pb-16">
            <TitleBar section="Compras" title="Conta do fornecedor">
                <template #actions>
                    <AppButton
                        :href="
                            index.url({
                                query: { supplier: expense.supplier.id },
                            })
                        "
                        ><ArrowLeft
                            class="size-4"
                            aria-hidden="true"
                        />Compras</AppButton
                    >
                    <AppButton :href="purchaseItems.url(expense.id)"
                        ><Package
                            class="size-4"
                            aria-hidden="true"
                        />Artigos</AppButton
                    >
                    <AppButton
                        external
                        :href="statement.url(expense.supplier.id)"
                        ><ArrowDownToLine
                            class="size-4"
                            aria-hidden="true"
                        />Extracto Excel</AppButton
                    >
                </template>
            </TitleBar>
            <div class="space-y-7 px-4 sm:px-6 lg:px-8">
                <div
                    class="flex flex-wrap items-center gap-3 border-b border-[var(--ui-line)] pb-6"
                >
                    <EntityAvatar size="lg" :name="expense.supplier.name" />
                    <div class="min-w-0 flex-1">
                        <h2
                            class="text-lg font-semibold tracking-tight wrap-anywhere"
                        >
                            {{ expense.supplier.name || 'Fornecedor' }}
                        </h2>
                        <SupplierNif :nif="expense.supplier.nif" />
                    </div>
                    <div
                        class="text-sm wrap-anywhere max-sm:basis-full sm:text-end"
                    >
                        <p class="font-semibold">
                            {{ purchaseReference(expense) }}
                        </p>
                        <p class="mt-1 text-[var(--ui-ink-2)]">
                            {{ displayDate(expense.date) }} ·
                            {{ expense.category }}
                        </p>
                    </div>
                </div>

                <div
                    v-if="warning"
                    role="alert"
                    class="flex flex-wrap items-center gap-3 text-sm text-[var(--ui-critical)]"
                >
                    {{ warning }}
                    <AppButton
                        external
                        :href="index.url({ query: { expense: expense.id } })"
                        >Rever despesa</AppButton
                    >
                </div>
                <div
                    class="grid min-w-0 gap-8 xl:grid-cols-[minmax(0,1.55fr)_minmax(21rem,1fr)] xl:gap-12"
                >
                    <section class="min-w-0 space-y-6" aria-label="Pagamentos">
                        <div class="grid grid-cols-2 gap-4">
                            <div class="col-span-2">
                                <p class="text-sm text-[var(--ui-ink-2)]">
                                    {{
                                        expense.open === null
                                            ? 'Estado do pagamento'
                                            : available
                                              ? 'Em aberto'
                                              : 'Pagamento concluído'
                                    }}
                                </p>
                                <p
                                    class="mt-1 text-[clamp(1.55rem,4vw,2.1rem)] leading-tight font-[650] tracking-[-0.035em] wrap-anywhere tabular-nums"
                                >
                                    {{
                                        expense.open === null
                                            ? 'Por conferir'
                                            : available
                                              ? money(available)
                                              : 'Liquidada'
                                    }}
                                </p>
                                <p
                                    v-if="expense.open === null"
                                    class="mt-2 max-w-md text-sm/6 text-[var(--ui-ink-2)]"
                                >
                                    Defina o vencimento para incluir a compra
                                    nas contas a pagar. Se já pagou, registe o
                                    valor abaixo.
                                </p>
                            </div>
                            <div
                                v-for="[label, value] in [
                                    ['Total da compra', money(expense.gross)],
                                    ['Pago', money(expense.paid)],
                                ]"
                                :key="label"
                            >
                                <p
                                    class="text-[0.8125rem] text-[var(--ui-ink-2)]"
                                >
                                    {{ label }}
                                </p>
                                <p
                                    class="mt-1 text-lg font-semibold wrap-anywhere tabular-nums"
                                >
                                    {{ value }}
                                </p>
                            </div>
                        </div>
                        <AppButton
                            v-if="available > 0 && !paymentOpen"
                            variant="ink"
                            @click="paymentOpen = true"
                            ><Plus class="size-4" aria-hidden="true" />Registar
                            pagamento</AppButton
                        >
                        <form
                            v-if="paymentOpen && available > 0"
                            class="space-y-4 rounded-xl border border-[var(--ui-line)] p-4 sm:p-5"
                            @submit.prevent="record"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <h3 class="font-semibold">Novo pagamento</h3>
                                <AppButton
                                    size="sm"
                                    variant="quiet"
                                    aria-label="Cancelar pagamento"
                                    :disabled="saving"
                                    @click="finishPayment"
                                    ><X class="size-4"
                                /></AppButton>
                            </div>
                            <div class="grid gap-4 md:grid-cols-2">
                                <FormField
                                    for="supplier-paid"
                                    :label="'Valor em ' + expense.currency"
                                    :error="payment.errors.amount_minor"
                                >
                                    <input
                                        id="supplier-paid"
                                        v-model="charge"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        placeholder="0,00"
                                        class="form-input tabular-nums"
                                        required
                                    />
                                </FormField>
                                <FormField
                                    for="supplier-paid-on"
                                    label="Data de pagamento"
                                    :error="payment.errors.paid_on"
                                    ><DateInput
                                        id="supplier-paid-on"
                                        v-model="payment.paid_on"
                                        :min-date="expense.date"
                                        :max-date="today"
                                        required
                                /></FormField>
                            </div>
                            <button
                                type="button"
                                class="text-sm font-medium underline decoration-[var(--ui-line)] underline-offset-4 focus-ring"
                                @click="charge = minorToInputString(available)"
                            >
                                Usar saldo de {{ money(available) }}
                            </button>
                            <FormField
                                for="supplier-payment-ref"
                                label="Referência"
                                optional
                                :error="payment.errors.reference"
                            >
                                <input
                                    id="supplier-payment-ref"
                                    v-model="payment.reference"
                                    maxlength="180"
                                    class="form-input"
                                    placeholder="Ex. Transferência bancária"
                                />
                            </FormField>
                            <p
                                v-if="charge && (!amount || amount > available)"
                                role="alert"
                                class="text-sm text-[var(--ui-critical)]"
                            >
                                O valor deve ser positivo e não pode ultrapassar
                                o saldo.
                            </p>
                            <p
                                v-else-if="amount"
                                aria-live="polite"
                                class="text-sm text-[var(--ui-ink-2)]"
                            >
                                Após o pagamento ·
                                {{ money(available - amount) }} em aberto
                            </p>
                            <AppButton
                                type="submit"
                                variant="ink"
                                :disabled="
                                    saving ||
                                    !amount ||
                                    amount > available ||
                                    !payment.paid_on
                                "
                                >Conferir pagamento</AppButton
                            >
                        </form>
                        <div class="border-t border-[var(--ui-line)] pt-5">
                            <h3 class="font-semibold">
                                Histórico de pagamentos
                            </h3>
                            <EmptyState
                                v-if="!payments.length"
                                size="inline"
                                :icon="Wallet"
                                title="Ainda não há pagamentos registados."
                            />
                            <article
                                v-for="entry in payments"
                                :key="entry.id"
                                class="space-y-2 border-b border-[var(--ui-hairline)] py-4 text-sm"
                            >
                                <div
                                    class="flex flex-wrap justify-between gap-2"
                                >
                                    <span class="font-medium">{{
                                        displayDate(entry.date)
                                    }}</span
                                    ><span
                                        class="font-semibold tabular-nums"
                                        :class="{
                                            'line-through': entry.voided,
                                        }"
                                        >{{ money(entry.amount) }}</span
                                    >
                                </div>
                                <p
                                    v-if="entry.reference"
                                    class="wrap-anywhere text-[var(--ui-ink-2)]"
                                >
                                    {{ entry.reference }}
                                </p>
                                <p
                                    v-if="entry.voided"
                                    class="wrap-anywhere text-[var(--ui-ink-2)]"
                                >
                                    Estornado em
                                    {{ displayDate(entry.voided) }} ·
                                    {{ entry.reason }}
                                </p>
                                <form
                                    v-else-if="undoing === entry.id"
                                    class="space-y-3"
                                    @submit.prevent="undo(entry)"
                                >
                                    <FormField
                                        for="void-reason"
                                        label="Motivo do estorno"
                                        :error="cancel.errors.reason"
                                        ><input
                                            id="void-reason"
                                            v-model="cancel.reason"
                                            required
                                            minlength="3"
                                            maxlength="300"
                                            class="form-input"
                                    /></FormField>
                                    <div class="flex flex-wrap gap-2">
                                        <AppButton
                                            :disabled="saving"
                                            @click="
                                                undoing = '';
                                                cancel.reset();
                                            "
                                            >Cancelar</AppButton
                                        ><AppButton
                                            variant="ink"
                                            type="submit"
                                            :disabled="saving"
                                            >Rever estorno</AppButton
                                        >
                                    </div>
                                </form>
                                <div v-else class="flex flex-wrap gap-1">
                                    <AppButton
                                        variant="quiet"
                                        size="sm"
                                        @click="
                                            proof.payment = entry.id;
                                            evidence?.scrollIntoView({
                                                block: 'center',
                                            });
                                        "
                                        ><Paperclip
                                            class="size-3.5"
                                        />Anexar</AppButton
                                    >
                                    <AppButton
                                        variant="quiet"
                                        size="sm"
                                        :disabled="!!undoing"
                                        @click="undoing = entry.id"
                                        ><Undo2
                                            class="size-3.5"
                                        />Estornar</AppButton
                                    >
                                </div>
                            </article>
                        </div>
                    </section>
                    <div
                        class="min-w-0 space-y-7 xl:border-s xl:border-[var(--ui-line)] xl:ps-9"
                    >
                        <form
                            v-if="available > 0"
                            class="space-y-4"
                            @submit.prevent="saveDue"
                        >
                            <h3 class="font-semibold">Vencimento</h3>
                            <FormField
                                for="payable-due"
                                label="Pagar até"
                                :error="order.errors.due_on"
                                ><DateInput
                                    id="payable-due"
                                    v-model="order.due_on"
                                    :min-date="expense.date"
                            /></FormField>
                            <FormField
                                for="payable-notice"
                                label="Avisar a equipa"
                                :error="order.errors.reminder_days"
                                ><SelectInput
                                    id="payable-notice"
                                    v-model="order.reminder_days"
                                    :options="alerts"
                                    :disabled="
                                        !order.due_on || order.due_on <= today
                                    "
                            /></FormField>
                            <p
                                v-if="order.reminder_days"
                                class="text-xs/5 text-[var(--ui-ink-2)]"
                            >
                                A equipa de gestão e contabilidade recebe o
                                aviso pelos canais activos nas preferências, às
                                7h de Luanda.
                            </p>
                            <AppButton
                                type="submit"
                                :disabled="saving || !modified"
                                >Guardar vencimento</AppButton
                            >
                        </form>
                        <form
                            ref="evidence"
                            id="pay-evidence"
                            class="space-y-4 border-t border-[var(--ui-line)] pt-5 first:border-0 first:pt-0"
                            @submit.prevent="upload"
                        >
                            <h3 class="font-semibold">Comprovativos</h3>
                            <FormField
                                v-if="payments.length"
                                for="pay-upload-for"
                                label="Associar a"
                                :error="proof.errors.payment"
                                ><SelectInput
                                    id="pay-upload-for"
                                    v-model="proof.payment"
                                    :options="paymentOptions"
                            /></FormField>
                            <FormField
                                for="payable-file"
                                label="PDF ou imagem até 5 MB"
                                :error="proof.errors.file"
                            >
                                <FileInput
                                    id="payable-file"
                                    :key="fileKey"
                                    dropzone
                                    accept=".pdf,.png,.jpg,.jpeg"
                                    label="Escolher ficheiro"
                                    @change="selectFile"
                                />
                            </FormField>
                            <AppButton
                                v-if="proof.file"
                                :disabled="saving"
                                type="submit"
                                >{{
                                    proof.processing
                                        ? 'A guardar…'
                                        : 'Guardar comprovativo'
                                }}</AppButton
                            >
                            <a
                                v-for="doc in attachments"
                                :key="doc.id"
                                :href="download.url([expense.id, doc.id])"
                                class="flex items-center gap-3 border-t border-[var(--ui-hairline)] pt-3 text-sm focus-ring"
                            >
                                <FileText
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                /><span class="min-w-0 flex-1 wrap-anywhere"
                                    >{{ proofLabel(doc.payment)
                                    }}<span
                                        class="mt-1 block text-xs text-[var(--ui-ink-2)]"
                                        >{{ displayDate(doc.date) }} ·
                                        {{ doc.extension.toUpperCase() }} ·
                                        {{ Math.ceil(doc.bytes / 1024) }}
                                        KB</span
                                    ></span
                                ><ArrowDownToLine
                                    class="size-4 shrink-0"
                                    aria-label="Descarregar"
                                />
                            </a>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
