<script setup lang="ts">
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/vue';
import { useForm, useHttp, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    CheckCircle2,
    LoaderCircle,
    LockKeyhole,
    Phone,
    TicketPercent,
    X,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CheckoutPassword from '@/components/billing/CheckoutPassword.vue';
import PlanMark from '@/components/billing/PlanMark.vue';
import FormField from '@/components/FormField.vue';
import { daysLabel, paymentPhone, canPayOnline } from '@/lib/billing';
import { useCheckoutIdentity } from '@/lib/checkout-identity';
import { formatPrice, monthlyDocumentLabel } from '@/lib/packages';
import { currencyLabel } from '@/lib/pos-ui';
import { checkout } from '@/routes/billing';
import {
    preview as previewCoupon,
    redeem as redeemCoupon,
} from '@/routes/billing/coupon';
import type {
    AssignedCoupon,
    CouponQuote,
    Gateway,
    SubscriptionPlan,
} from '@/types/billing';

const props = defineProps<{
    plan: SubscriptionPlan;
    activePlan: SubscriptionPlan | null;
    level: number;
    gateway: Gateway;
    assignedCoupons: AssignedCoupon[];
}>();
const emit = defineEmits<{ close: [] }>();
const page = usePage();
const { required, verified, finish, options, review } = useCheckoutIdentity();
const canPay = computed(() => canPayOnline(props.gateway, props.plan));
const checkoutForm = useForm({
    workspace_public_id: page.props.currentWorkspace?.public_id ?? '',
    plan_public_id: props.plan.public_id,
    price_revision: props.plan.price_revision,
    reviewed_amount_minor: props.plan.amount_minor,
    customer_phone: '',
    coupon_code: '',
});
const couponRequest = useHttp<
    {
        workspace_public_id: string;
        plan_public_id: string;
        coupon_code: string;
    },
    CouponQuote
>(previewCoupon(), {
    workspace_public_id: checkoutForm.workspace_public_id,
    plan_public_id: props.plan.public_id,
    coupon_code: '',
});
const phone = ref<HTMLInputElement | null>(null);
const code = ref<HTMLInputElement | null>(null);
const appliedMessage = ref<HTMLElement | null>(null);
const couponOpen = ref(!canPay.value && !props.assignedCoupons.length);
const applied = ref<CouponQuote | null>(null);
const couponError = computed(
    () => couponRequest.errors.coupon_code ?? checkoutForm.errors.coupon_code,
);
const planError = computed(
    () =>
        couponRequest.errors.workspace_public_id ??
        checkoutForm.errors.workspace_public_id ??
        couponRequest.errors.plan_public_id ??
        checkoutForm.errors.plan_public_id,
);
const freeDays = computed(() => applied.value?.free_days ?? 0);
const amount = computed(
    () => applied.value?.amount_minor ?? props.plan.amount_minor,
);
const differentPlan = computed(
    () =>
        props.activePlan && props.activePlan.public_id !== props.plan.public_id,
);
const processing = computed(
    () => checkoutForm.processing || couponRequest.processing,
);
const unverifiedCode = computed(
    () => !applied.value && !!couponRequest.coupon_code.trim(),
);
const blocked = computed(() => {
    if (differentPlan.value && freeDays.value) {
        return (
            'Os dias grátis só podem ser adicionados ao plano actual (' +
            props.activePlan?.name +
            ' · ' +
            props.activePlan?.interval_label +
            ').'
        );
    }

    if (!freeDays.value && !canPay.value && applied.value) {
        return 'Este desconto requer um pagamento. Neste momento só pode utilizar um código de dias grátis.';
    }

    return '';
});
const title = computed(() => {
    if (freeDays.value) {
        return 'Confirmar activação';
    }

    if (!canPay.value) {
        return 'Activar com código';
    }

    return 'Pagamento';
});
const timing = computed(() => {
    if (!props.activePlan) {
        return 'O acesso começa quando a WiPay confirmar o pagamento.';
    }

    if (!differentPlan.value) {
        return 'Após confirmação do pagamento, a renovação prolonga o período actual.';
    }

    return `Após confirmação do pagamento, a nova assinatura substitui ${props.activePlan.name} · ${props.activePlan.interval_label}. Os dias restantes não passam para o novo período.`;
});

function money(value: number): string {
    return formatPrice(value, currencyLabel(props.plan.currency_code));
}

function resetErrors(): void {
    couponRequest.clearErrors();
    checkoutForm.clearErrors('coupon_code');
}

async function editCode(): Promise<void> {
    if (processing.value) {
        return;
    }

    applied.value = null;
    couponOpen.value = true;
    couponRequest.coupon_code = '';
    resetErrors();
    await nextTick();
    code.value?.focus();
}

async function applyCode(assigned?: string): Promise<void> {
    if (processing.value || applied.value) {
        return;
    }

    resetErrors();
    couponOpen.value = true;
    const value = (assigned ?? couponRequest.coupon_code).trim();
    couponRequest.coupon_code = value;

    if (!value) {
        couponRequest.setError('coupon_code', 'Escreva o código de desconto.');
        code.value?.focus();

        return;
    }

    try {
        const quote = await couponRequest.submit();

        if (quote && quote.list_amount_minor !== props.plan.amount_minor) {
            couponRequest.setError(
                'plan_public_id',
                'O preço ou o número de locais mudou. Feche e actualize a página antes de pagar.',
            );

            return;
        }

        if (quote) {
            applied.value = quote;

            if (quote.free_days > 0) {
                checkoutForm.customer_phone = '';
                checkoutForm.clearErrors('customer_phone');
            }
        }
    } catch {
        if (!couponRequest.hasErrors) {
            couponRequest.setError(
                'coupon_code',
                'Não foi possível verificar o código. Aguarde um momento e tente outra vez.',
            );
        }
    }

    await nextTick();

    if (applied.value) {
        appliedMessage.value?.focus();
    } else {
        code.value?.focus();
    }
}

function submit(): void {
    if (processing.value || blocked.value || required.value) {
        return;
    }

    if (unverifiedCode.value || (!canPay.value && !applied.value)) {
        void applyCode();

        return;
    }

    if (!freeDays.value) {
        if (!canPay.value) {
            return;
        }

        const number = paymentPhone(checkoutForm.customer_phone);

        if (!number) {
            checkoutForm.setError(
                'customer_phone',
                'Indique os 9 algarismos do telemóvel, a começar por 9.',
            );
            phone.value?.focus();

            return;
        }

        checkoutForm.customer_phone = number;
    }

    checkoutForm.coupon_code = applied.value?.code ?? '';
    checkoutForm.reviewed_amount_minor = amount.value;
    checkoutForm.post(freeDays.value ? redeemCoupon.url() : checkout.url(), {
        ...options,
        preserveScroll: true,
        onSuccess: () => emit('close'),
        onError: (errors) => {
            if (errors.coupon_code) {
                applied.value = null;
                couponOpen.value = true;
                void nextTick(() => code.value?.focus());
            }
        },
    });
}
function close(): void {
    if (!checkoutForm.processing) {
        emit('close');
    }
}
onBeforeUnmount(() => couponRequest.cancel());
</script>

<template>
    <Dialog :open="true" class="relative z-[90]" @close="close">
        <div class="fixed inset-0 dialog-scrim" aria-hidden="true" />
        <div class="fixed inset-0 overflow-y-auto overscroll-contain">
            <div class="grid min-h-full place-items-center p-3 sm:p-6">
                <DialogPanel class="checkout dialog-panel">
                    <section class="receipt" aria-label="Resumo do pedido">
                        <div class="product">
                            <PlanMark :level="level" class="shop" />
                            <div>
                                <p class="workspace">
                                    {{ page.props.currentWorkspace?.name }}
                                </p>
                                <p class="plan">{{ plan.name }}</p>
                            </div>
                        </div>
                        <dl>
                            <div>
                                <dt>{{ freeDays ? 'Acesso' : 'Período' }}</dt>
                                <dd>
                                    {{
                                        freeDays
                                            ? daysLabel(freeDays)
                                            : plan.interval_label
                                    }}
                                </dd>
                            </div>
                            <div>
                                <dt>Estabelecimentos</dt>
                                <dd>
                                    {{
                                        freeDays
                                            ? '1 incluído'
                                            : plan.establishment_count +
                                              ' × ' +
                                              money(plan.unit_amount_minor)
                                    }}
                                </dd>
                            </div>
                            <div v-if="!freeDays && (!canPay || applied)">
                                <dt>
                                    {{ canPay ? 'Preço' : 'Preço de tabela' }}
                                </dt>
                                <dd>
                                    {{
                                        money(
                                            applied?.list_amount_minor ??
                                                plan.amount_minor,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div v-if="applied && !freeDays" class="discount">
                                <dt>Desconto</dt>
                                <dd>−{{ money(applied.discount_minor) }}</dd>
                            </div>
                            <div
                                v-if="freeDays || canPay"
                                class="total"
                                aria-live="polite"
                                aria-atomic="true"
                            >
                                <dt>Total a pagar</dt>
                                <dd>{{ money(amount) }}</dd>
                            </div>
                        </dl>
                        <p class="capacity">
                            {{
                                monthlyDocumentLabel(
                                    plan.monthly_document_limit,
                                )
                            }}
                        </p>
                    </section>
                    <CheckoutPassword v-if="required" @finish="finish">
                        <DialogTitle as="h2"
                            >Confirme a sua identidade</DialogTitle
                        >
                    </CheckoutPassword>
                    <form
                        v-else
                        ref="review"
                        tabindex="-1"
                        novalidate
                        @submit.prevent="submit"
                    >
                        <DialogTitle as="h2">{{ title }}</DialogTitle>
                        <p
                            v-if="verified"
                            class="hint intro flex items-start gap-2"
                            role="status"
                        >
                            <CheckCircle2
                                class="mt-0.5 size-4 shrink-0 text-emerald-700 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            Identidade confirmada. Reveja os dados antes de
                            continuar.
                        </p>
                        <p
                            v-if="!canPay && !freeDays && !blocked"
                            class="hint intro"
                        >
                            {{
                                gateway.available
                                    ? 'O pagamento online não está disponível para este plano.'
                                    : 'Os pagamentos online estão indisponíveis.'
                            }}
                            Pode usar um código de dias grátis.
                        </p>
                        <p
                            v-if="
                                canPay &&
                                !freeDays &&
                                gateway.environment === 'sandbox'
                            "
                            class="sandbox"
                        >
                            Ambiente de testes. Use 900000000 para simular um
                            pagamento aceite.
                        </p>
                        <div
                            v-if="
                                !applied &&
                                assignedCoupons.length &&
                                !differentPlan
                            "
                            class="coupons"
                        >
                            <button
                                v-for="coupon in assignedCoupons"
                                :key="coupon.code"
                                type="button"
                                class="assigned focus-ring"
                                :disabled="processing"
                                @click="applyCode(coupon.code)"
                            >
                                <TicketPercent
                                    class="size-[1.125rem] shrink-0"
                                    aria-hidden="true"
                                />
                                <span
                                    ><strong>Aplicar {{ coupon.code }}</strong
                                    ><span class="block"
                                        >{{
                                            daysLabel(coupon.days)
                                        }}
                                        grátis</span
                                    ></span
                                >
                                <LoaderCircle
                                    v-if="
                                        couponRequest.processing &&
                                        couponRequest.coupon_code ===
                                            coupon.code
                                    "
                                    class="ms-auto size-4 shrink-0 animate-spin"
                                    aria-hidden="true"
                                />
                                <ArrowRight
                                    v-else
                                    class="ms-auto size-4 shrink-0"
                                    aria-hidden="true"
                                />
                            </button>
                        </div>
                        <div
                            v-if="applied"
                            ref="appliedMessage"
                            tabindex="-1"
                            class="applied"
                            role="status"
                        >
                            <div class="flex items-center gap-2">
                                <CheckCircle2
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <strong>{{ applied.code }}</strong>
                                <button
                                    type="button"
                                    class="text-action ms-auto focus-ring"
                                    :disabled="processing"
                                    @click="editCode"
                                >
                                    Remover
                                </button>
                            </div>
                            <p v-if="applied.description" class="hint">
                                {{ applied.description }}
                            </p>
                            <p v-if="freeDays && !blocked" class="hint">
                                {{
                                    activePlan
                                        ? 'Os dias grátis serão adicionados no fim do período actual.'
                                        : 'O acesso começa assim que confirmar.'
                                }}
                                Sem cobrança.
                            </p>
                        </div>
                        <template v-else-if="!blocked">
                            <button
                                v-if="!couponOpen"
                                type="button"
                                class="text-action flex items-center gap-2 self-start focus-ring"
                                :disabled="processing"
                                @click="editCode"
                            >
                                <TicketPercent
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{
                                    assignedCoupons.length && !differentPlan
                                        ? 'Usar outro código'
                                        : 'Tenho um código de desconto'
                                }}
                            </button>
                            <FormField
                                v-else
                                v-slot="{ validation }"
                                for="billing-code"
                                label="Código de desconto"
                                :error="couponError"
                            >
                                <div class="flex items-center gap-2">
                                    <input
                                        id="billing-code"
                                        ref="code"
                                        v-model="couponRequest.coupon_code"
                                        v-bind="validation"
                                        type="text"
                                        autocomplete="off"
                                        autocapitalize="characters"
                                        :spellcheck="false"
                                        maxlength="32"
                                        class="form-input min-w-0 flex-1 uppercase"
                                        :disabled="processing"
                                        @input="resetErrors"
                                        @keydown.enter.prevent="applyCode()"
                                    />
                                    <AppButton
                                        :variant="canPay ? 'outline' : 'ink'"
                                        size="lg"
                                        :disabled="processing"
                                        @click="applyCode()"
                                    >
                                        <LoaderCircle
                                            v-if="couponRequest.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />Aplicar
                                    </AppButton>
                                </div>
                            </FormField>
                        </template>
                        <p v-if="blocked" class="hint" role="status">
                            {{ blocked }}
                        </p>
                        <p
                            v-if="planError"
                            role="alert"
                            class="text-[var(--ui-critical)]"
                        >
                            {{ planError }}
                        </p>
                        <template v-if="!blocked && (canPay || freeDays)">
                            <FormField
                                v-if="!freeDays"
                                v-slot="{ validation }"
                                for="billing-phone"
                                label="Telemóvel do pagador"
                                :error="checkoutForm.errors.customer_phone"
                            >
                                <div class="field-adorned">
                                    <Phone
                                        class="field-adornment-start size-4"
                                        aria-hidden="true"
                                    />
                                    <input
                                        id="billing-phone"
                                        ref="phone"
                                        v-model="checkoutForm.customer_phone"
                                        v-bind="validation"
                                        type="tel"
                                        inputmode="numeric"
                                        autocomplete="tel-national"
                                        maxlength="18"
                                        class="form-input numeric"
                                        placeholder="9xx xxx xxx"
                                        required
                                        :disabled="processing"
                                        @input="
                                            checkoutForm.clearErrors(
                                                'customer_phone',
                                            )
                                        "
                                    />
                                </div>
                            </FormField>
                            <div class="actions">
                                <p v-if="unverifiedCode" class="hint">
                                    Aplique o código ou apague-o antes de
                                    continuar.
                                </p>
                                <AppButton
                                    type="submit"
                                    :aria-describedby="
                                        !freeDays ? 'billing-timing' : undefined
                                    "
                                    variant="ink"
                                    size="lg"
                                    class="confirm"
                                    :disabled="processing || unverifiedCode"
                                >
                                    <LoaderCircle
                                        v-if="checkoutForm.processing"
                                        class="size-4 animate-spin"
                                        aria-hidden="true"
                                    />
                                    {{
                                        checkoutForm.processing
                                            ? 'A processar…'
                                            : freeDays
                                              ? 'Activar ' +
                                                daysLabel(freeDays) +
                                                ' grátis'
                                              : 'Continuar na WiPay'
                                    }}
                                    <ArrowRight
                                        v-if="!checkoutForm.processing"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </AppButton>
                                <p
                                    v-if="!freeDays"
                                    class="hint secure"
                                    id="billing-timing"
                                >
                                    <LockKeyhole
                                        class="size-3.5 shrink-0"
                                        aria-hidden="true"
                                    />
                                    {{ timing }}
                                </p>
                            </div>
                        </template>
                    </form>
                    <button
                        class="dismiss focus-ring"
                        type="button"
                        aria-label="Fechar confirmação"
                        :disabled="checkoutForm.processing"
                        @click="close"
                    >
                        <X class="size-5" aria-hidden="true" />
                    </button>
                </DialogPanel>
            </div>
        </div>
    </Dialog>
</template>

<style scoped>
.checkout {
    display: grid;
    grid-template-columns: minmax(0, 0.92fr) minmax(0, 1.08fr);
    position: relative;
    inline-size: min(100%, 48.5rem);
    color: var(--ui-ink);
    font-size: 0.875rem;
    line-height: 1.55;
    overflow-wrap: anywhere;
    font-variant-numeric: tabular-nums;
    border-radius: 1rem;
    overflow: hidden;
}
.receipt,
form {
    min-inline-size: 0;
    padding: 2.375rem 2rem;
}
.receipt {
    background: var(--ui-desk);
    border-inline-end: 1px solid var(--ui-line);
}
.product {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 1.125rem;
}
.shop {
    inline-size: 5.25rem;
    margin-inline-start: -0.375rem;
}
.hint,
.workspace,
.capacity {
    color: var(--ui-ink-2);
    font-size: 0.8125rem;
    line-height: 1.55;
}
.plan,
h2 {
    font-size: 1.375rem;
    line-height: 1.25;
    font-weight: 625;
    letter-spacing: -0.03em;
}
.plan {
    margin-block-start: 0.25rem;
}
dl {
    margin-block-start: 1.5rem;
    color: var(--ui-ink-2);
}
dl > div {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.5rem;
    flex-wrap: wrap;
}
dl > div + div {
    margin-block-start: 0.625rem;
}
dd {
    color: var(--ui-ink);
    font-weight: 550;
}
.discount,
.discount dd,
.applied strong,
.applied svg {
    color: var(--ui-positive);
}
.total {
    border-block-start: 1px solid var(--ui-line-strong);
    padding-block-start: 1rem;
    margin-block-start: 1.25rem;
    color: var(--ui-ink);
    font-weight: 550;
}
.total dd {
    font-size: 1.375rem;
    line-height: 1.25;
    font-weight: 625;
    letter-spacing: -0.035em;
}
.capacity {
    margin-block-start: 0.75rem;
}
form {
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 1.25rem;
    background: var(--surface-raised);
}
h2 {
    padding-inline-end: 1.125rem;
}
.intro {
    margin-block-start: -0.625rem;
}
.sandbox {
    color: var(--ui-gold-ink);
    font-size: 0.8125rem;
}
.coupons {
    display: grid;
    gap: 0.5rem;
}
.assigned {
    display: flex;
    align-items: center;
    text-align: start;
    gap: 0.75rem;
    padding: 0.75rem 1rem;
    cursor: pointer;
    border: 1px solid var(--ui-line-strong);
    border-radius: 0.625rem;
    font-size: 0.8125rem;
    line-height: 1.5;
}
.assigned:hover {
    background: var(--ui-wash);
}
.assigned strong {
    font-size: 0.875rem;
}
.applied .hint {
    margin-block-start: 0.5rem;
}
.text-action {
    cursor: pointer;
    min-block-size: 1.75rem;
    font-size: 0.8125rem;
    font-weight: 550;
    border-radius: 0.25rem;
}
.text-action:hover {
    text-decoration: underline;
    text-underline-offset: 0.2em;
}
.actions {
    display: grid;
    gap: 0.75rem;
}
.confirm {
    inline-size: 100%;
    padding-block: 0.75rem;
    line-height: 1.4;
    min-block-size: 2.875rem;
    block-size: auto;
    white-space: normal;
}
.secure {
    display: flex;
    align-items: flex-start;
    gap: 0.5rem;
    font-size: 0.8125rem;
}
.secure svg {
    margin-block-start: 0.1875rem;
}
.dismiss {
    position: absolute;
    inset-block-start: 0.625rem;
    inset-inline-end: 0.625rem;
    display: grid;
    place-items: center;
    inline-size: 2.25rem;
    block-size: 2.25rem;
    color: var(--ui-ink-2);
    border-radius: 0.5rem;
    cursor: pointer;
}
.dismiss:hover {
    background: var(--ui-wash);
    color: var(--ui-ink);
}
button:disabled {
    cursor: default;
}
.form-input {
    min-block-size: 2.75rem;
}
@media (pointer: coarse) {
    .dismiss {
        inline-size: 2.75rem;
        block-size: 2.75rem;
    }
    .form-input {
        font-size: 1rem;
    }
    .text-action {
        min-block-size: 2.75rem;
    }
}
@media (max-width: 44rem) {
    .checkout {
        grid-template-columns: 1fr;
        max-inline-size: 27rem;
    }
    .receipt,
    form {
        padding: 1.5rem 1.25rem;
    }
    .receipt {
        border-inline-end: 0;
        border-block-end: 1px solid var(--ui-line);
    }
    .shop {
        inline-size: 4rem;
        margin: 0;
    }
    .product {
        flex-direction: row;
        align-items: center;
        gap: 1rem;
        padding-inline-end: 1.75rem;
    }
    .plan,
    h2,
    .total dd {
        font-size: 1.25rem;
    }
    dl {
        margin-block-start: 1.125rem;
    }
    dl > div + div {
        margin-block-start: 0.375rem;
    }
    .total {
        margin-block-start: 0.75rem;
        padding-block-start: 0.75rem;
    }
    .capacity {
        margin-block-start: 0.5rem;
    }
    .dismiss {
        inset-inline-end: 0.375rem;
        inset-block-start: 0.375rem;
    }
}
@media (max-width: 22rem) {
    .receipt,
    form {
        padding: 1rem;
    }
    .shop {
        display: none;
    }
}
</style>
