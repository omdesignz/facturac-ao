<script setup lang="ts">
import {
    Dialog,
    DialogPanel,
    DialogTitle,
    TransitionChild,
    TransitionRoot,
} from '@headlessui/vue';
import { useHttp } from '@inertiajs/vue3';
import {
    Banknote,
    CircleAlert,
    CircleCheck,
    CreditCard,
    Ellipsis,
    FileText,
    Landmark,
    LoaderCircle,
    Printer,
    ReceiptText,
    WalletCards,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import FormField from '@/components/FormField.vue';
import SelectInput from '@/components/SelectInput.vue';
import {
    attemptFor,
    describeSaleFailure,
    firstValidationMessage,
    formatMinor,
    formatWholeMinor,
    MAX_CHANGE_MINOR,
    MAX_TOTAL_MINOR,
    minorToInputString,
    parseMoneyToMinor,
    quickTenders,
    saleSignature,
} from '@/lib/pos';
import type { SaleAttempt, SaleFailure, SaleLinePayload } from '@/lib/pos';
import {
    buttonGold,
    buttonInk,
    buttonOutlineSmall,
    currencyLabel,
} from '@/lib/pos-ui';
import {
    approval,
    cancel as closeReview,
    recover,
    store as storeSale,
} from '@/routes/pos/sales';
import type {
    PosCustomerChoice,
    PosPaymentMethod,
    PosSaleResponse,
    PosSessionProps,
} from '@/types/pos';

const props = defineProps<{
    open: boolean;
    companyId?: string;
    siteId?: string;
    approvalSeries?: PosSessionProps['approval_series'];
    invoiceReceiptAvailable?: boolean;
    sessionId: string;
    totalMinor: number;
    unitCount: number;
    customer: PosCustomerChoice;
    customerLabel: string;
    lines: SaleLinePayload[];
    paymentMethods: PosPaymentMethod[];
    currencyCode: string;
    salesTicketSeriesAvailable: boolean;
    salesTicketBases: { value: string; label: string }[];
}>();

const emit = defineEmits<{
    /** The cashier went back without charging. */
    close: [];
    /** The sale was issued: the till updates itself while this dialog stays. */
    completed: [response: PosSaleResponse, keepCart: boolean];
    /** The total changed under the cashier's feet: go back and look at the cart. */
    review: [];
    /** «Nova venda»: the sale is done and the dialog can go. */
    finished: [];
    afterLeave: [];
}>();

type SalePayload = {
    client_key: string;
    document_type: 'FR' | 'TV';
    tv_basis: string | null;
    tv_conditions_confirmed: boolean;
    customer_public_id: string | null;
    customer: { name: string; tax_identification_number: string } | null;
    lines: SaleLinePayload[];
    payment_method: string;
    tendered_minor: number | null;
    expected_total_minor: number;
};

/** Longer than any honest answer; after this the outcome is simply unknown. */
const REQUEST_TIMEOUT_MS = 30_000;
const CASH = 'NU';

interface Ticket {
    company: string;
    series: string;
    checkout: string;
    document_type: string;
    establishment: string;
    expected_total_minor: number;
}
const dialog = ref<InstanceType<typeof DeviceApproval> | null>(null);
const ticket = ref<Ticket | null>(null);
const prepare = useHttp<Record<string, never>, { data: Ticket }>({});
const closing = useHttp<
    Record<string, never>,
    { data: { closed: boolean; checkout: string } }
>({});
const recovery = useHttp<
    Record<string, never>,
    { data: PosSaleResponse | null }
>({});
const http = useHttp<SalePayload, PosSaleResponse>({
    client_key: '',
    document_type: 'FR',
    tv_basis: null,
    tv_conditions_confirmed: false,
    customer_public_id: null,
    customer: null,
    lines: [],
    payment_method: CASH,
    tendered_minor: null,
    expected_total_minor: 0,
});

type Stage = 'form' | 'sending' | 'done';

const stage = ref<Stage>('form');
const method = ref(CASH);
const documentType = ref<'FR' | 'TV'>('FR');
const deviceSeries = computed(() => props.approvalSeries?.[documentType.value]);
const tvBasis = ref<string | null>(null);
const tvConditionsConfirmed = ref(false);
const documentChoiceLocked = ref(false);
const tenderedText = ref('');
const failure = ref<SaleFailure | null>(null);
const mismatch = ref(false);
const doubt = ref(false);
const previousSale = ref(false);
const checkingSale = ref(false);
const result = ref<PosSaleResponse | null>(null);
const announcement = ref('');
const changeAnnouncement = ref('');

const touch = useMediaQuery('(pointer: coarse)');
const paymentIntro = ref<HTMLElement | null>(null);
const tenderField = ref<HTMLInputElement | null>(null);
const failureWell = ref<HTMLElement | null>(null);
const newSaleButton = ref<HTMLButtonElement | null>(null);

/** What was on the table when the dialog opened; the cart may be cleared later. */
const snapshot = ref({ total: 0, units: 0, customerLabel: '' });

const suffix = computed(() => currencyLabel(props.currencyCode));
const isCash = computed(() => method.value === CASH);
const isSending = computed(() => stage.value === 'sending');

const tenderedMinor = computed(() => parseMoneyToMinor(tenderedText.value));
const changeMinor = computed(() =>
    tenderedMinor.value === null
        ? null
        : tenderedMinor.value - snapshot.value.total,
);
const tenders = computed(() => quickTenders(snapshot.value.total));

/** Far more than is owed: almost certainly a barcode read into the field. */
const tenderTooHigh = computed(
    () => changeMinor.value !== null && changeMinor.value > MAX_CHANGE_MINOR,
);

const mustCheckSale = computed(
    () =>
        failure.value?.kind === 'unanswered' &&
        Boolean(attempt?.checkout || deviceSeries.value),
);
const canConfirm = computed(
    () =>
        stage.value === 'form' &&
        (mustCheckSale.value ||
            (((documentType.value === 'FR' &&
                props.invoiceReceiptAvailable !== false) ||
                (documentType.value === 'TV' &&
                    (props.salesTicketSeriesAvailable ||
                        documentChoiceLocked.value) &&
                    tvBasis.value !== null &&
                    tvConditionsConfirmed.value)) &&
                snapshot.value.total > 0 &&
                snapshot.value.total <= MAX_TOTAL_MINOR &&
                failure.value?.kind !== 'expired' &&
                (!isCash.value ||
                    (changeMinor.value !== null &&
                        changeMinor.value >= 0 &&
                        !tenderTooHigh.value)))),
);

const confirmLabel = computed(() =>
    failure.value?.kind === 'unanswered'
        ? mustCheckSale.value
            ? 'Consultar venda'
            : 'Tentar outra vez'
        : deviceSeries.value
          ? 'Rever e aprovar ' + documentType.value
          : documentType.value === 'TV'
            ? 'Emitir talão de venda'
            : 'Emitir factura-recibo',
);

/* ------------------------------------------------------- the saved attempt */

function attemptKey(): string {
    return `pos-sale-attempt:${props.sessionId}`;
}

function readAttempt(): SaleAttempt | null {
    try {
        const raw = window.sessionStorage.getItem(attemptKey());
        const parsed: unknown = raw === null ? null : JSON.parse(raw);

        if (
            typeof parsed === 'object' &&
            parsed !== null &&
            typeof (parsed as SaleAttempt).key === 'string' &&
            typeof (parsed as SaleAttempt).signature === 'string'
        ) {
            return {
                key: (parsed as SaleAttempt).key,
                signature: (parsed as SaleAttempt).signature,
                unanswered: (parsed as SaleAttempt).unanswered === true,
                checkout:
                    typeof (parsed as SaleAttempt).checkout === 'string' &&
                    /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i.test(
                        (parsed as SaleAttempt).checkout!,
                    )
                        ? (parsed as SaleAttempt).checkout
                        : undefined,
                documentChoice: (parsed as SaleAttempt).documentChoice,
            };
        }
    } catch {
        // Unreadable storage is the same as no earlier attempt.
    }

    return null;
}

function writeAttempt(attempt: SaleAttempt | null): void {
    try {
        if (attempt === null) {
            window.sessionStorage.removeItem(attemptKey());
        } else {
            window.sessionStorage.setItem(
                attemptKey(),
                JSON.stringify(attempt),
            );
        }
    } catch {
        // Without storage a reload forgets the key; the dialog still holds it.
    }
}

let attempt: SaleAttempt | null = null;

function currentSignature(): string {
    return saleSignature(
        props.lines,
        {
            kind: props.customer.kind,
            id: props.customer.kind === 'saved' ? props.customer.public_id : '',
            name: props.customer.kind === 'final' ? '' : props.customer.name,
            nif: props.customer.kind === 'final' ? '' : props.customer.nif,
        },
        snapshot.value.total,
        {
            type: documentType.value,
            tvBasis: tvBasis.value,
            confirmed: tvConditionsConfirmed.value,
        },
    );
}

/* ------------------------------------------------------------ opening it */

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        stage.value = 'form';
        failure.value = null;
        previousSale.value = false;
        mismatch.value = false;
        result.value = null;
        announcement.value = '';
        method.value =
            props.paymentMethods.find((entry) => entry.value === CASH)?.value ??
            props.paymentMethods[0]?.value ??
            CASH;
        snapshot.value = {
            total: props.totalMinor,
            units: props.unitCount,
            customerLabel: props.customerLabel,
        };
        // The exact amount, selected: a customer who pays exactly needs only Enter.
        tenderedText.value = minorToInputString(props.totalMinor);

        const previous = readAttempt();
        const choice = previous?.unanswered ? previous.documentChoice : null;
        documentType.value =
            choice?.type ??
            (props.invoiceReceiptAvailable === false ? 'TV' : 'FR');
        tvBasis.value =
            typeof choice?.tvBasis === 'string' ? choice.tvBasis : null;
        tvConditionsConfirmed.value = choice?.confirmed === true;
        documentChoiceLocked.value = previous?.unanswered === true;

        // Restore the document choice too: retrying a TV must not turn it into FR.
        const chosen = attemptFor(previous, currentSignature());

        attempt = chosen.attempt;
        doubt.value = chosen.priorUnanswered && !attempt.checkout;

        if (attempt.unanswered && (attempt.checkout || deviceSeries.value)) {
            failure.value = {
                kind: 'unanswered',
                message: chosen.priorUnanswered
                    ? 'A venda anterior ficou sem resposta. Consulte o resultado antes de cobrar o carrinho actual.'
                    : 'Consulte a venda antes de voltar a aprovar.',
            };
        }

        writeAttempt(attempt);
    },
    { immediate: true },
);

/* ------------------------------------------------------------ the request */

let timeout: ReturnType<typeof setTimeout> | undefined;
let timedOut = false;

function warnBeforeLeaving(event: BeforeUnloadEvent): void {
    event.preventDefault();
}

watch(
    () => isSending.value || attempt?.unanswered === true,
    (guard) => {
        if (guard) {
            window.addEventListener('beforeunload', warnBeforeLeaving);
        } else {
            window.removeEventListener('beforeunload', warnBeforeLeaving);
        }
    },
);

onBeforeUnmount(() => {
    clearTimeout(timeout);
    clearTimeout(changeTimer);
    window.removeEventListener('beforeunload', warnBeforeLeaving);
});

function showFailure(next: SaleFailure): void {
    failure.value = next;

    void nextTick(() => failureWell.value?.focus());
}

async function confirm(): Promise<void> {
    if (!canConfirm.value || attempt === null) {
        return;
    }

    const chosen = attemptFor(attempt, currentSignature());
    const recovering =
        attempt.unanswered && Boolean(attempt.checkout || deviceSeries.value);

    if (chosen.priorUnanswered && !recovering) {
        showFailure({
            kind: 'unanswered',
            message:
                'Confirme primeiro a venda sem resposta antes de alterar o documento.',
        });

        return;
    }

    checkingSale.value = recovering;
    attempt = {
        ...chosen.attempt,
        unanswered: true,
        documentChoice: {
            type: documentType.value,
            tvBasis: tvBasis.value,
            confirmed: tvConditionsConfirmed.value,
        },
    };
    documentChoiceLocked.value = true;
    writeAttempt(attempt);
    stage.value = 'sending';
    failure.value = null;
    mismatch.value = false;
    timedOut = false;

    http.client_key = attempt.key;
    http.document_type = documentType.value;
    http.tv_basis = documentType.value === 'TV' ? tvBasis.value : null;
    http.tv_conditions_confirmed =
        documentType.value === 'TV' && tvConditionsConfirmed.value;
    http.customer_public_id =
        props.customer.kind === 'saved' ? props.customer.public_id : null;
    http.customer =
        props.customer.kind === 'typed'
            ? {
                  name: props.customer.name,
                  tax_identification_number: props.customer.nif,
              }
            : null;
    http.lines = props.lines;
    http.payment_method = method.value;
    http.tendered_minor = isCash.value ? tenderedMinor.value : null;
    http.expected_total_minor = snapshot.value.total;
    http.clearErrors();

    timeout = setTimeout(() => {
        timedOut = true;
        http.cancel();
        prepare.cancel();
        recovery.cancel();
        closing.cancel();
    }, REQUEST_TIMEOUT_MS);

    try {
        const selected = deviceSeries.value;

        if (recovering) {
            if (attempt.checkout) {
                const closed = await closing.delete(
                    closeReview.url([attempt.checkout, attempt.key]),
                );

                if (
                    !closed?.data.closed ||
                    closed.data.checkout !== attempt.checkout
                ) {
                    throw new Error('Pending approval');
                }
            }

            const found = await recovery.get(
                recover.url([props.sessionId, attempt.key]),
            );

            if (!found || found.data === undefined) {
                throw new Error('recovery');
            }

            if (found.data) {
                succeed(found.data, chosen.priorUnanswered);

                return;
            }

            attempt = {
                ...attempt,
                unanswered: false,
                checkout: undefined,
            };
            writeAttempt(attempt);
            documentChoiceLocked.value = false;
            stage.value = 'form';
            showFailure({
                kind: 'rejected',
                message:
                    'Não há uma venda registada para este pedido. Confira os dados antes de voltar a aprovar.',
            });

            return;
        }

        if (selected) {
            const response = await prepare
                .transform(() => ({
                    ...http.data(),
                    series_public_id: selected.id,
                }))
                .post(approval.url(props.sessionId));
            const next = response?.data;

            if (
                !next ||
                next.company !== props.companyId ||
                next.establishment !== props.siteId ||
                next.series !== selected.id ||
                next.document_type !== documentType.value ||
                next.expected_total_minor !== snapshot.value.total
            ) {
                const problem = firstValidationMessage(prepare.errors);
                cancelled(Boolean(problem?.field === 'client_key'));
                showFailure({
                    kind:
                        problem?.field === 'client_key'
                            ? 'unanswered'
                            : 'rejected',
                    message:
                        problem?.message ??
                        'Não foi possível preparar a venda. Actualize as séries e confira o carrinho.',
                });

                return;
            }

            attempt = { ...attempt, checkout: next.checkout };
            writeAttempt(attempt);
            ticket.value = next;
            await nextTick();

            if (!dialog.value) {
                throw new Error('approval');
            }

            clearTimeout(timeout);
            await dialog.value.start();

            return;
        }

        const response = await http.post(storeSale.url(props.sessionId));

        if (!response) {
            // 422: the server looked at the sale and refused it; nothing exists.
            const refusal = firstValidationMessage(http.errors);

            documentChoiceLocked.value = false;
            attempt = { ...attempt, unanswered: false };
            writeAttempt(attempt);
            mismatch.value = refusal?.field === 'expected_total_minor';
            stage.value = 'form';
            showFailure({
                kind: 'rejected',
                message: refusal?.message ?? 'A venda não foi emitida.',
            });

            return;
        }

        succeed(response);
    } catch (error) {
        if (recovering) {
            cancelled(true);

            return;
        }

        const reason = describeSaleFailure(error);

        documentChoiceLocked.value = reason.kind === 'unanswered';
        attempt = { ...attempt, unanswered: reason.kind === 'unanswered' };
        writeAttempt(attempt);
        stage.value = 'form';
        showFailure(
            timedOut ? describeSaleFailure(new Error('timeout')) : reason,
        );
    } finally {
        checkingSale.value = false;
        clearTimeout(timeout);
    }
}

function cancelled(uncertain: boolean) {
    ticket.value = null;
    stage.value = 'form';
    documentChoiceLocked.value = uncertain;

    if (attempt) {
        attempt = {
            ...attempt,
            unanswered: uncertain,
            checkout: uncertain ? attempt.checkout : undefined,
        };
        writeAttempt(attempt);
    }

    if (uncertain) {
        showFailure({
            kind: 'unanswered',
            message: 'Consulte a venda antes de voltar a aprovar.',
        });
    }
}

function approved(number: string, response: PosSaleResponse | null) {
    if (
        !response ||
        response.sale.document_no !== number ||
        response.sale.total_minor !== snapshot.value.total
    ) {
        cancelled(true);

        return;
    }

    ticket.value = null;
    succeed(response);
}

function succeed(response: PosSaleResponse, keepCart = false): void {
    previousSale.value = keepCart;
    result.value = response;
    stage.value = 'done';
    doubt.value = false;
    attempt = null;
    writeAttempt(null);

    const change =
        response.sale.payment_method === CASH
            ? ` Troco ${formatMinor(response.sale.change_minor)} ${suffix.value}.`
            : '';

    announcement.value = `Venda emitida.${change}`;
    emit('completed', response, keepCart);

    void nextTick(() => newSaleButton.value?.focus());
}

/* ------------------------------------------------------------ the fields */

let changeTimer: ReturnType<typeof setTimeout> | undefined;

watch([tenderedMinor, method], () => {
    clearTimeout(changeTimer);
    changeTimer = setTimeout(() => {
        if (stage.value !== 'form' || !isCash.value) {
            changeAnnouncement.value = '';

            return;
        }

        changeAnnouncement.value =
            changeMinor.value === null
                ? 'Valor recebido inválido.'
                : tenderTooHigh.value
                  ? 'O valor recebido está muito acima do total. Confirme-o.'
                  : changeMinor.value >= 0
                    ? `Troco ${formatMinor(changeMinor.value)} ${suffix.value}.`
                    : `Faltam ${formatMinor(-changeMinor.value)} ${suffix.value}.`;
    }, 600);
});

function chooseDocument(value: 'FR' | 'TV'): void {
    if (documentChoiceLocked.value || isSending.value) {
        return;
    }

    documentType.value = value;
    tvBasis.value = null;
    tvConditionsConfirmed.value = false;
}

function chooseMethod(value: string): void {
    method.value = value;
}

function chooseTender(amount: number): void {
    tenderedText.value = minorToInputString(amount);
    tenderField.value?.focus({ preventScroll: true });
}

function selectAll(event: FocusEvent): void {
    (event.target as HTMLInputElement).select();
}

function printReceipt(): void {
    if (result.value !== null) {
        // Called straight from the click so a popup blocker lets it through.
        window.open(result.value.sale.receipt_url, '_blank');
    }
}

function requestClose(): void {
    if (isSending.value) {
        return;
    }

    if (stage.value === 'done') {
        emit('finished');

        return;
    }

    emit('close');
}

function review(): void {
    emit('review');
}

function reload(): void {
    window.location.reload();
}

const methodIcons: Record<string, typeof Banknote> = {
    NU: Banknote,
    CD: WalletCards,
    CC: CreditCard,
    TB: Landmark,
};

const choiceClass =
    'flex min-h-11 cursor-pointer items-center justify-center gap-2 rounded-[10px] bg-[var(--ui-pop)] px-2.5 py-2 text-center text-[0.8125rem]/[1.125rem] font-medium text-[var(--ui-ink-2)] shadow-[var(--ui-control-shadow)] transition-colors select-none hover:bg-[var(--ui-wash)] has-checked:bg-[var(--ui-ink)] has-checked:text-[var(--ui-pop)] has-checked:shadow-none has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-[var(--ui-gold-ink)] has-disabled:cursor-not-allowed has-disabled:opacity-50';
</script>

<template>
    <TransitionRoot
        as="template"
        :show="open"
        @after-leave="emit('afterLeave')"
    >
        <Dialog
            class="relative z-50"
            :initial-focus="touch ? paymentIntro : tenderField"
            @close="requestClose"
        >
            <TransitionChild
                as="template"
                enter="ease-out duration-200"
                enter-from="opacity-0"
                enter-to="opacity-100"
                leave="ease-out duration-150"
                leave-from="opacity-100"
                leave-to="opacity-0"
            >
                <div class="fixed inset-0 dialog-scrim" />
            </TransitionChild>

            <div class="fixed inset-0 z-50 overflow-y-auto overscroll-contain">
                <div
                    class="flex min-h-full items-end justify-center pt-10 sm:items-center sm:p-6"
                >
                    <TransitionChild
                        as="template"
                        enter="transition-[opacity,translate,scale] ease-out duration-200"
                        enter-from="max-sm:translate-y-full sm:scale-95 sm:opacity-0"
                        enter-to="max-sm:translate-y-0 sm:scale-100 sm:opacity-100"
                        leave="transition-[opacity,translate,scale] ease-out duration-150"
                        leave-from="max-sm:translate-y-0 sm:scale-100 sm:opacity-100"
                        leave-to="max-sm:translate-y-full sm:scale-95 sm:opacity-0"
                    >
                        <DialogPanel
                            class="relative w-full max-w-xl dialog-panel max-sm:rounded-b-none"
                            :class="{ 'p-6 sm:p-8': stage === 'done' }"
                        >
                            <p class="sr-only" role="status" aria-live="polite">
                                {{ announcement }}
                            </p>
                            <p class="sr-only" role="status" aria-live="polite">
                                {{ changeAnnouncement }}
                            </p>

                            <!-- ------------------------------------ issued -->
                            <div v-if="stage === 'done' && result">
                                <div class="flex items-center gap-3">
                                    <span
                                        class="grid size-10 shrink-0 place-items-center rounded-full bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]"
                                    >
                                        <CircleCheck
                                            class="size-6"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <DialogTitle
                                        class="min-w-0 text-base font-semibold text-zinc-950 dark:text-white"
                                    >
                                        <span
                                            v-if="result.sale.document_no"
                                            class="font-mono [overflow-wrap:anywhere]"
                                            >{{ result.sale.document_no }}</span
                                        >
                                        <span v-else>Venda</span>
                                        emitida
                                    </DialogTitle>
                                </div>

                                <p
                                    v-if="previousSale"
                                    class="mt-4 text-sm text-[var(--ui-ink-2)]"
                                >
                                    Esta é a venda anterior. O carrinho actual
                                    foi mantido.
                                </p>
                                <div class="mt-8">
                                    <template
                                        v-if="
                                            result.sale.payment_method === CASH
                                        "
                                    >
                                        <p
                                            class="eyebrow text-zinc-500 dark:text-zinc-400"
                                        >
                                            Troco
                                        </p>
                                        <p
                                            class="mt-2 numeric text-[clamp(2.25rem,12vw,3.5rem)] leading-none font-semibold tracking-[-0.03em] text-zinc-950 dark:text-white"
                                        >
                                            {{
                                                formatMinor(
                                                    result.sale.change_minor,
                                                )
                                            }}<span
                                                class="ms-2 text-base font-normal tracking-normal text-zinc-500 dark:text-zinc-400"
                                                >{{ suffix }}</span
                                            >
                                        </p>
                                        <p
                                            class="mt-3 numeric text-sm text-zinc-600 dark:text-zinc-400"
                                        >
                                            Total
                                            {{
                                                formatMinor(
                                                    result.sale.total_minor,
                                                )
                                            }}
                                            {{ suffix }} · Recebido
                                            {{
                                                formatMinor(
                                                    result.sale.tendered_minor,
                                                )
                                            }}
                                            {{ suffix }}
                                        </p>
                                    </template>
                                    <template v-else>
                                        <p
                                            class="eyebrow text-zinc-500 dark:text-zinc-400"
                                        >
                                            {{
                                                result.sale.payment_method_label
                                            }}
                                        </p>
                                        <p
                                            class="mt-2 numeric text-[clamp(2.25rem,12vw,3.5rem)] leading-none font-semibold tracking-[-0.03em] text-zinc-950 dark:text-white"
                                        >
                                            {{
                                                formatMinor(
                                                    result.sale.total_minor,
                                                )
                                            }}<span
                                                class="ms-2 text-base font-normal tracking-normal text-zinc-500 dark:text-zinc-400"
                                                >{{ suffix }}</span
                                            >
                                        </p>
                                    </template>
                                    <p
                                        v-if="result.sale.replayed"
                                        class="mt-4 text-sm/6 text-zinc-600 dark:text-zinc-400"
                                    >
                                        Esta venda já tinha sido emitida. Não
                                        foi cobrada outra vez.
                                    </p>
                                </div>

                                <div
                                    class="mt-8 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                                >
                                    <AppButton
                                        variant="outline"
                                        @click="printReceipt"
                                    >
                                        <Printer
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Imprimir talão
                                    </AppButton>
                                    <button
                                        ref="newSaleButton"
                                        type="button"
                                        :class="buttonGold"
                                        @click="emit('finished')"
                                    >
                                        {{
                                            previousSale
                                                ? 'Voltar ao carrinho'
                                                : 'Nova venda'
                                        }}
                                    </button>
                                </div>
                            </div>

                            <!-- ------------------------------------- charge -->
                            <form
                                v-else
                                class="flex max-h-[calc(100dvh-2.5rem)] flex-col sm:max-h-[calc(100dvh-3rem)]"
                                novalidate
                                @submit.prevent="confirm"
                            >
                                <div
                                    class="min-h-0 overflow-y-auto overscroll-contain px-4 py-5 sm:px-7 sm:py-6"
                                >
                                    <div :inert="isSending">
                                        <div
                                            ref="paymentIntro"
                                            tabindex="-1"
                                            class="outline-none"
                                        >
                                            <DialogTitle
                                                class="text-[0.8125rem] font-semibold text-[var(--ui-ink-2)]"
                                            >
                                                Cobrar
                                            </DialogTitle>
                                            <p
                                                class="mt-1.5 numeric text-[clamp(1.875rem,9vw,2.25rem)] leading-none font-semibold tracking-[-0.035em] [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                                            >
                                                {{ formatMinor(snapshot.total)
                                                }}<span
                                                    class="ms-2 text-base font-normal tracking-normal text-zinc-500 dark:text-zinc-400"
                                                    >{{ suffix }}</span
                                                >
                                            </p>
                                            <p
                                                class="mt-2 text-sm [overflow-wrap:anywhere] text-zinc-600 dark:text-zinc-400"
                                            >
                                                {{ snapshot.customerLabel }} ·
                                                {{ snapshot.units }}
                                                {{
                                                    snapshot.units === 1
                                                        ? 'artigo'
                                                        : 'artigos'
                                                }}
                                            </p>
                                        </div>
                                        <fieldset
                                            class="mt-5 flex min-w-0 flex-col gap-3"
                                            :disabled="
                                                isSending ||
                                                documentChoiceLocked
                                            "
                                        >
                                            <legend
                                                class="mb-2 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)]"
                                            >
                                                Documento
                                            </legend>
                                            <div
                                                class="grid grid-cols-2 gap-2.5"
                                            >
                                                <label :class="choiceClass">
                                                    <input
                                                        type="radio"
                                                        name="pos-document-type"
                                                        class="sr-only"
                                                        value="FR"
                                                        :disabled="
                                                            invoiceReceiptAvailable ===
                                                            false
                                                        "
                                                        :checked="
                                                            documentType ===
                                                            'FR'
                                                        "
                                                        @change="
                                                            chooseDocument('FR')
                                                        "
                                                    />
                                                    <FileText
                                                        class="hidden size-4 shrink-0 min-[23rem]:block"
                                                        aria-hidden="true"
                                                    />
                                                    Factura-recibo
                                                </label>
                                                <label :class="choiceClass">
                                                    <input
                                                        type="radio"
                                                        name="pos-document-type"
                                                        class="sr-only"
                                                        value="TV"
                                                        :checked="
                                                            documentType ===
                                                            'TV'
                                                        "
                                                        :disabled="
                                                            !salesTicketSeriesAvailable
                                                        "
                                                        @change="
                                                            chooseDocument('TV')
                                                        "
                                                    />
                                                    <ReceiptText
                                                        class="hidden size-4 shrink-0 min-[23rem]:block"
                                                        aria-hidden="true"
                                                    />
                                                    Talão de venda
                                                </label>
                                            </div>
                                            <p
                                                v-if="deviceSeries"
                                                class="text-sm leading-5 wrap-anywhere text-[var(--ui-ink-2)]"
                                            >
                                                Série
                                                <strong>{{
                                                    deviceSeries.code
                                                }}</strong>
                                                · Aprovação do representante no
                                                dispositivo
                                            </p>
                                            <p
                                                v-if="
                                                    invoiceReceiptAvailable ===
                                                    false
                                                "
                                                class="text-xs leading-5 text-[var(--ui-ink-2)]"
                                            >
                                                Sem série FR neste local. Use TV
                                                apenas se a venda cumprir as
                                                condições indicadas.
                                            </p>
                                            <p
                                                v-if="
                                                    !salesTicketSeriesAvailable
                                                "
                                                class="text-sm"
                                            >
                                                TV requer uma série autorizada
                                                neste estabelecimento.
                                            </p>
                                            <template
                                                v-if="documentType === 'TV'"
                                            >
                                                <FormField
                                                    for="pos-tv-basis"
                                                    label="Operação abrangida pelo artigo 5.º"
                                                >
                                                    <SelectInput
                                                        id="pos-tv-basis"
                                                        :model-value="
                                                            tvBasis ?? ''
                                                        "
                                                        :options="
                                                            salesTicketBases
                                                        "
                                                        placeholder="Escolha a operação"
                                                        @update:model-value="
                                                            tvBasis = $event;
                                                            tvConditionsConfirmed = false;
                                                        "
                                                    />
                                                </FormField>
                                                <label
                                                    class="flex min-h-11 items-start gap-3 rounded-xl bg-[var(--ui-head)] p-3.5 text-[0.8125rem]/5"
                                                >
                                                    <input
                                                        v-model="
                                                            tvConditionsConfirmed
                                                        "
                                                        type="checkbox"
                                                        class="form-checkbox mt-0.5 shrink-0 self-start"
                                                    />
                                                    <span
                                                        >Confirmo que o
                                                        comprador é uma pessoa
                                                        singular, a compra é
                                                        pessoal, sem ligação a
                                                        actividade profissional
                                                        ou empresarial, e não
                                                        foi solicitada
                                                        factura-recibo.</span
                                                    >
                                                </label>
                                                <p
                                                    class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                                >
                                                    Se o cliente solicitar
                                                    factura-recibo, ou a
                                                    operação não estiver
                                                    abrangida, escolha
                                                    Factura-recibo.
                                                </p>
                                            </template>
                                        </fieldset>

                                        <fieldset class="mt-5 min-w-0">
                                            <legend
                                                class="mb-2 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)]"
                                            >
                                                Meio de pagamento
                                            </legend>
                                            <div
                                                class="grid grid-cols-2 gap-2.5 sm:grid-cols-6"
                                                role="radiogroup"
                                                aria-label="Meio de pagamento"
                                            >
                                                <label
                                                    v-for="(
                                                        option, index
                                                    ) in paymentMethods"
                                                    :key="option.value"
                                                    :class="[
                                                        choiceClass,
                                                        'max-sm:min-h-12',
                                                        index < 3
                                                            ? 'sm:col-span-2'
                                                            : 'sm:col-span-3',
                                                        paymentMethods.length %
                                                            2 !==
                                                            0 &&
                                                            index ===
                                                                paymentMethods.length -
                                                                    1 &&
                                                            'max-sm:col-span-2',
                                                    ]"
                                                >
                                                    <input
                                                        type="radio"
                                                        name="pos-payment-method"
                                                        class="sr-only"
                                                        :value="option.value"
                                                        :checked="
                                                            method ===
                                                            option.value
                                                        "
                                                        @change="
                                                            chooseMethod(
                                                                option.value,
                                                            )
                                                        "
                                                    />
                                                    <component
                                                        :is="
                                                            methodIcons[
                                                                option.value
                                                            ] ?? Ellipsis
                                                        "
                                                        class="size-4 shrink-0 max-[23rem]:hidden"
                                                        aria-hidden="true"
                                                    />
                                                    {{ option.label }}
                                                </label>
                                            </div>
                                        </fieldset>

                                        <FormField
                                            v-if="isCash"
                                            class="mt-5"
                                            for="pos-tendered"
                                            label="Recebido"
                                            ><div class="relative">
                                                <input
                                                    id="pos-tendered"
                                                    ref="tenderField"
                                                    v-model="tenderedText"
                                                    type="text"
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                    spellcheck="false"
                                                    enterkeyhint="done"
                                                    class="block form-input min-h-12 pe-14 text-end numeric text-xl font-semibold"
                                                    :aria-invalid="
                                                        tenderedMinor === null
                                                            ? 'true'
                                                            : undefined
                                                    "
                                                    aria-describedby="pos-change"
                                                    @focus="selectAll"
                                                />
                                                <span
                                                    class="pointer-events-none absolute inset-y-0 inset-e-4 grid place-items-center text-sm text-zinc-500 dark:text-zinc-400"
                                                    aria-hidden="true"
                                                    >{{ suffix }}</span
                                                >
                                            </div>

                                            <div
                                                v-if="tenders.length > 1"
                                                class="mt-2.5 flex flex-wrap gap-2"
                                            >
                                                <button
                                                    v-for="(
                                                        amount, index
                                                    ) in tenders"
                                                    :key="amount"
                                                    type="button"
                                                    :class="[
                                                        buttonOutlineSmall,
                                                        'min-w-fit flex-1 numeric',
                                                    ]"
                                                    @click="
                                                        chooseTender(amount)
                                                    "
                                                >
                                                    {{
                                                        index === 0
                                                            ? 'Valor exacto'
                                                            : formatWholeMinor(
                                                                  amount,
                                                              )
                                                    }}
                                                </button>
                                            </div>

                                            <div
                                                id="pos-change"
                                                class="mt-3 flex min-h-12 items-center justify-between gap-4 rounded-lg bg-[var(--ui-wash)] px-4 py-2"
                                            >
                                                <template
                                                    v-if="
                                                        changeMinor !== null &&
                                                        changeMinor < 0
                                                    "
                                                >
                                                    <span
                                                        class="flex items-center gap-2 text-sm font-medium text-rose-700 dark:text-rose-400"
                                                    >
                                                        <CircleAlert
                                                            class="size-4 shrink-0"
                                                            aria-hidden="true"
                                                        />
                                                        Faltam
                                                    </span>
                                                    <span
                                                        class="numeric text-lg font-semibold text-rose-700 dark:text-rose-400"
                                                        >{{
                                                            formatMinor(
                                                                -changeMinor,
                                                            )
                                                        }}<span
                                                            class="ms-1 text-xs font-normal"
                                                            >{{ suffix }}</span
                                                        ></span
                                                    >
                                                </template>
                                                <template
                                                    v-else-if="tenderTooHigh"
                                                >
                                                    <span
                                                        class="flex items-center gap-2 text-sm font-medium text-rose-700 dark:text-rose-400"
                                                    >
                                                        <CircleAlert
                                                            class="size-4 shrink-0"
                                                            aria-hidden="true"
                                                        />
                                                        O valor recebido está
                                                        muito acima do total.
                                                        Confirme-o.
                                                    </span>
                                                </template>
                                                <template
                                                    v-else-if="
                                                        changeMinor === null
                                                    "
                                                >
                                                    <span
                                                        class="text-sm text-zinc-600 dark:text-zinc-400"
                                                        >Indique o valor
                                                        recebido, por exemplo 5
                                                        000.</span
                                                    >
                                                </template>
                                                <template v-else>
                                                    <span
                                                        class="text-sm font-medium text-zinc-700 dark:text-zinc-300"
                                                        >Troco</span
                                                    >
                                                    <span
                                                        class="numeric text-lg font-semibold text-zinc-950 dark:text-white"
                                                        >{{
                                                            formatMinor(
                                                                changeMinor,
                                                            )
                                                        }}<span
                                                            class="ms-1 text-xs font-normal text-[var(--ui-ink-2)]"
                                                            >{{ suffix }}</span
                                                        ></span
                                                    >
                                                </template>
                                            </div></FormField
                                        >
                                        <p
                                            v-else
                                            class="mt-6 text-sm/6 text-zinc-600 dark:text-zinc-400"
                                        >
                                            {{
                                                method === 'TB'
                                                    ? 'Confirme a entrada da transferência antes de emitir.'
                                                    : method === 'OU'
                                                      ? 'Verifique o pagamento antes de emitir.'
                                                      : 'Confirme o pagamento no terminal antes de emitir.'
                                            }}
                                        </p>
                                    </div>

                                    <p
                                        v-if="doubt"
                                        class="mt-4 rounded-2xl bg-amber-50 p-4 text-sm/6 text-amber-900 ring-1 ring-amber-200 dark:bg-amber-400/10 dark:text-amber-200 dark:ring-amber-400/20"
                                    >
                                        A tentativa anterior ficou sem resposta.
                                        Antes de cobrar, veja no resumo do turno
                                        se essa venda foi emitida.
                                    </p>

                                    <div
                                        v-if="failure"
                                        ref="failureWell"
                                        tabindex="-1"
                                        role="alert"
                                        class="mt-4 flex gap-3 rounded-2xl bg-rose-50 p-4 text-sm/6 text-rose-800 ring-1 ring-rose-200 outline-hidden dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/20"
                                    >
                                        <CircleAlert
                                            class="mt-0.5 size-5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <div class="min-w-0">
                                            <p>{{ failure.message }}</p>
                                            <div
                                                v-if="
                                                    mismatch ||
                                                    failure.kind === 'expired'
                                                "
                                                class="mt-2.5 flex flex-wrap gap-2"
                                            >
                                                <AppButton
                                                    variant="outline"
                                                    v-if="mismatch"
                                                    @click="review"
                                                >
                                                    Rever venda
                                                </AppButton>
                                                <AppButton
                                                    variant="outline"
                                                    v-if="
                                                        failure.kind ===
                                                        'expired'
                                                    "
                                                    @click="reload"
                                                >
                                                    Recarregar a página
                                                </AppButton>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div
                                    class="flex shrink-0 items-center justify-end gap-2.5 border-t border-[var(--ui-line)] px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-7 sm:py-4"
                                >
                                    <AppButton
                                        variant="outline"
                                        :disabled="isSending"
                                        @click="requestClose"
                                    >
                                        Voltar
                                    </AppButton>
                                    <button
                                        type="submit"
                                        :aria-disabled="
                                            !canConfirm ? 'true' : undefined
                                        "
                                        :aria-busy="
                                            isSending ? 'true' : undefined
                                        "
                                        :class="[
                                            buttonInk,
                                            'min-w-0 shrink whitespace-normal max-sm:flex-1 sm:min-w-60',
                                        ]"
                                        @click="
                                            !canConfirm &&
                                            $event.preventDefault()
                                        "
                                    >
                                        <LoaderCircle
                                            v-if="isSending"
                                            class="size-4 animate-spin-delayed"
                                            aria-hidden="true"
                                        />
                                        {{
                                            isSending
                                                ? checkingSale
                                                    ? 'A consultar venda…'
                                                    : deviceSeries
                                                      ? 'A aguardar aprovação…'
                                                      : 'A emitir…'
                                                : confirmLabel
                                        }}
                                    </button>
                                </div>
                            </form>
                            <DeviceApproval
                                v-if="ticket && deviceSeries"
                                ref="dialog"
                                purpose="issue"
                                embedded
                                :context="{
                                    company: ticket.company,
                                    checkout: ticket.checkout,
                                    series: ticket.series,
                                }"
                                :expected-type="ticket.document_type"
                                :expected-checkout="{
                                    site: ticket.establishment,
                                    code: deviceSeries.code,
                                    total: snapshot.total,
                                }"
                                @checkout="approved"
                                @cancelled="cancelled"
                            />
                        </DialogPanel>
                    </TransitionChild>
                </div>
            </div>
        </Dialog>
    </TransitionRoot>
</template>
