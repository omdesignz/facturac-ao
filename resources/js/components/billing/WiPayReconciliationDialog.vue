<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { ArrowUpRight, LoaderCircle } from '@lucide/vue';
import { nextTick, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CheckoutPassword from '@/components/billing/CheckoutPassword.vue';
import DateInput from '@/components/DateInput.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import { billingDate } from '@/lib/billing';
import { createConfirmScope } from '@/lib/confirm';
import { parseScaled } from '@/lib/decimal';
import { formatPrice } from '@/lib/packages';
import { store } from '@/routes/support/wipay/reconciliations';

export interface ReviewPayment {
    reference: string;
    company: string;
    description: string;
    isPack: boolean;
    isEstablishment: boolean;
    needsReview: boolean;
    amountMinor: number;
    requestedAt: string;
    phoneEnding: string | null;
}

type Evidence = {
    reference: string;
    transaction_id: string;
    order: string;
    amount: string;
    processed_at: string | null;
    confirmed: boolean;
    payment?: string;
};

const props = defineProps<{ payment: ReviewPayment }>();
const emit = defineEmits<{ close: []; applied: []; refresh: [] }>();
const confirmation = createConfirmScope();
const passwordRequired = ref(false);
const stale = ref(false);
const failure = ref('');
const fields = ref<HTMLFormElement | null>(null);
const form = useHttp<Evidence, { reconciled: boolean; reference: string }>({
    reference: '',
    transaction_id: '',
    order: '',
    amount: '',
    processed_at: null,
    confirmed: false,
});

function close() {
    if (!form.processing) {
        emit('close');
    }
}

async function focusError() {
    await nextTick();
    fields.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
}

function verified(confirmed: boolean) {
    passwordRequired.value = false;
    form.confirmed = false;
    failure.value = confirmed
        ? ''
        : 'Confirme a sua identidade para continuar.';
}

async function review() {
    if (form.processing || stale.value || passwordRequired.value) {
        return;
    }

    failure.value = '';
    form.clearErrors();
    const item = props.payment;

    if (form.reference.trim().toLowerCase() !== item.reference) {
        form.setError(
            'reference',
            'A referência não corresponde a este pedido.',
        );
    }

    if (parseScaled(form.amount, 2) !== BigInt(item.amountMinor)) {
        form.setError('amount', 'Confira o valor bruto antes da taxa.');
    }

    if (!form.processed_at) {
        form.setError('processed_at', 'Preencha a data e a hora do pagamento.');
    }

    if (form.hasErrors || !form.processed_at) {
        form.confirmed = false;
        await focusError();

        return;
    }

    const processed = billingDate(form.processed_at + ':00+01:00', true);
    const effect = item.isPack
        ? 'O pacote só é válido até ao fim do mês do pagamento, mesmo que esse mês já tenha terminado.'
        : item.isEstablishment
          ? 'O estabelecimento fica activo até ao fim do período já contratado. A data de renovação mantém-se.'
          : 'A compra será aplicada imediatamente.';

    if (
        !form.confirmed ||
        !(await confirmation.confirmAction({
            title: item.isPack
                ? 'Creditar os documentos?'
                : item.isEstablishment
                  ? 'Activar este estabelecimento?'
                  : 'Aplicar o pagamento ao plano?',
            message:
                item.company +
                ' · ' +
                item.description +
                '. Vai registar ' +
                formatPrice(item.amountMinor, 'Kz') +
                ' da ordem ' +
                form.order +
                ' de ' +
                processed +
                ' (Luanda). ' +
                effect +
                ' Não será enviada outra cobrança.',
            confirmLabel: 'Confirmar reconciliação',
            cancelLabel: 'Voltar à revisão',
            tone: 'neutral',
        }))
    ) {
        return;
    }

    try {
        const result = await form.submit(store(item.reference), {
            onHttpException: ({ status }) => {
                if (status === 423) {
                    passwordRequired.value = true;
                } else {
                    stale.value = true;
                    failure.value =
                        status === 429
                            ? 'Aguarde um minuto e actualize a lista antes de continuar.'
                            : 'Não foi possível verificar o resultado. Consulte o histórico antes de repetir.';
                }

                return false;
            },
        });

        if (result?.reconciled && result.reference === item.reference) {
            emit('applied');

            return;
        }
    } catch {
        // Field errors are held by useHttp. An interrupted response may have already committed.
    }

    if (passwordRequired.value || stale.value) {
        return;
    }

    if (form.hasErrors && !form.errors.payment) {
        form.confirmed = false;
        await focusError();

        return;
    }

    stale.value = true;
    failure.value =
        form.errors.payment ||
        'A ligação foi interrompida. Verifique o histórico antes de repetir.';
}
</script>

<template>
    <RecordDialog
        :open="true"
        eyebrow="Reconciliação manual"
        :title="payment.company"
        :description="
            payment.description + ' · ' + formatPrice(payment.amountMinor, 'Kz')
        "
        :confirmation="confirmation"
        @close="close"
    >
        <CheckoutPassword v-if="passwordRequired" @finish="verified" />
        <form
            v-else
            ref="fields"
            class="grid min-w-0 gap-5 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
            autocomplete="off"
            @submit.prevent="review"
        >
            <fieldset
                :disabled="form.processing || stale"
                class="grid min-w-0 gap-4"
            >
                <legend class="mb-3 w-full">
                    <span
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span class="font-semibold text-[var(--ui-ink)]"
                            >1. Confira o pedido</span
                        >
                        <a
                            class="inline-flex items-center gap-1 rounded text-blue-700 focus-ring hover:underline dark:text-blue-400"
                            href="https://portal.wipay.ao/transactions"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            Abrir WiPay
                            <ArrowUpRight class="size-3.5" aria-hidden="true" />
                        </a>
                    </span>
                    <span class="mt-1 block text-[var(--ui-ink-3)]"
                        >Pedido de
                        {{ billingDate(payment.requestedAt, true) }} · Telemóvel
                        •••• {{ payment.phoneEnding }}</span
                    >
                </legend>
                <FormField
                    v-slot="{ validation }"
                    label="A sua referência na WiPay"
                    for="wi-ref"
                    :error="form.errors.reference"
                >
                    <input
                        id="wi-ref"
                        v-model.trim="form.reference"
                        v-bind="validation"
                        class="form-input font-mono"
                        placeholder="Cole a referência do comerciante"
                        :spellcheck="false"
                        required
                        maxlength="26"
                    />
                </FormField>
                <FormField
                    v-slot="{ validation }"
                    label="ID da transacção WiPay"
                    for="wi-transaction"
                    :error="form.errors.transaction_id"
                >
                    <input
                        id="wi-transaction"
                        v-model.trim="form.transaction_id"
                        v-bind="validation"
                        class="form-input font-mono"
                        placeholder="Copie o ID da transacção"
                        :spellcheck="false"
                        pattern="[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}"
                        required
                        maxlength="36"
                    />
                </FormField>
            </fieldset>
            <fieldset
                :disabled="form.processing || stale"
                class="grid min-w-0 gap-4 sm:grid-cols-2"
            >
                <legend class="mb-3 w-full">
                    <span
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span class="font-semibold text-[var(--ui-ink)]"
                            >2. Verifique o crédito</span
                        >
                        <a
                            class="inline-flex items-center gap-1 rounded text-blue-700 focus-ring hover:underline dark:text-blue-400"
                            href="https://comerciante.e-kwanza.ao/Account/MenuTransactions"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            Abrir é-Kwanza
                            <ArrowUpRight class="size-3.5" aria-hidden="true" />
                        </a>
                    </span>
                    <span class="mt-1 block text-[var(--ui-ink-3)]"
                        >Use o movimento «Pagamento» com o estado «Processado».
                        Ignore a linha da taxa.</span
                    >
                </legend>
                <FormField
                    v-slot="{ validation }"
                    label="N.º de ordem é-Kwanza"
                    for="ek-order"
                    :error="form.errors.order"
                >
                    <input
                        id="ek-order"
                        v-model.trim="form.order"
                        v-bind="validation"
                        class="form-input numeric"
                        inputmode="numeric"
                        placeholder="Número de ordem"
                        pattern="[1-9][0-9]{0,19}"
                        required
                        maxlength="20"
                    />
                </FormField>
                <FormField
                    v-slot="{ validation }"
                    label="Valor bruto (Kz)"
                    for="ek-amount"
                    :error="form.errors.amount"
                >
                    <DecimalInput
                        id="ek-amount"
                        v-model="form.amount"
                        v-bind="validation"
                        :scale="2"
                        fixed
                        required
                        placeholder="0,00"
                    />
                </FormField>
                <FormField
                    class="sm:col-span-2"
                    label="Data e hora do pagamento em Luanda"
                    for="ek-time"
                    :error="form.errors.processed_at"
                >
                    <DateInput
                        id="ek-time"
                        v-model="form.processed_at"
                        mode="datetime"
                        :min-date="payment.requestedAt.slice(0, 10)"
                        :invalid="!!form.errors.processed_at"
                        :describedby="
                            form.errors.processed_at
                                ? 'ek-time-error'
                                : undefined
                        "
                        required
                    />
                </FormField>
            </fieldset>
            <div class="border-t border-[var(--ui-line)] pt-4">
                <label class="flex items-start gap-2.5">
                    <input
                        v-model="form.confirmed"
                        class="form-checkbox mt-0.5"
                        type="checkbox"
                        required
                        :disabled="form.processing || stale"
                    />
                    <span
                        >Conferi a conta do comerciante, o pagador, a hora e o
                        valor nos dois portais. Este crédito corresponde apenas
                        a este pedido e não foi revertido.</span
                    >
                </label>
                <FormError :message="form.errors.confirmed || failure" />
            </div>
            <div class="flex flex-wrap justify-end gap-2">
                <AppButton :disabled="form.processing" @click="close"
                    >Cancelar</AppButton
                >
                <AppButton v-if="stale" variant="ink" @click="emit('refresh')"
                    >Actualizar lista</AppButton
                >
                <AppButton
                    v-else
                    type="submit"
                    variant="ink"
                    :disabled="form.processing || !form.confirmed"
                >
                    <LoaderCircle
                        v-if="form.processing"
                        class="size-4 motion-safe:animate-spin"
                        aria-hidden="true"
                    />
                    {{
                        form.processing ? 'A registar…' : 'Rever reconciliação'
                    }}
                </AppButton>
            </div>
        </form>
    </RecordDialog>
</template>
