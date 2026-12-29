<script setup lang="ts">
import {
    Dialog,
    DialogPanel,
    DialogTitle,
    TransitionChild,
    TransitionRoot,
} from '@headlessui/vue';
import {
    Head,
    Link,
    useForm,
    useHttp,
    usePage,
    usePoll,
} from '@inertiajs/vue3';
import {
    Check,
    CircleAlert,
    CreditCard,
    Landmark,
    LoaderCircle,
    LockKeyhole,
    PackageOpen,
    ShieldCheck,
    TicketPercent,
    TriangleAlert,
    X,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AccountSettingsNav from '@/components/AccountSettingsNav.vue';
import AppButton from '@/components/AppButton.vue';
import DocumentPackCheckout from '@/components/billing/DocumentPackCheckout.vue';
import PeriodSwitch from '@/components/billing/PeriodSwitch.vue';
import WiPaySandboxPhone from '@/components/billing/WiPaySandboxPhone.vue';
import DataTable from '@/components/DataTable.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { buttonClass } from '@/lib/button';
import {
    formatMinor,
    formatMinorWhole,
    initialPeriod,
    monthlyDocumentLabel,
    periodOptions,
} from '@/lib/packages';
import type { DocumentPack } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { checkout } from '@/routes/billing';
import {
    preview as previewCoupon,
    redeem as redeemCoupon,
} from '@/routes/billing/coupon';
import { resume } from '@/routes/billing/payments';
import { security } from '@/routes/settings';

type BadgeTone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';

interface SubscriptionPlan {
    public_id: string;
    code: string;
    name: string;
    summary: string | null;
    amount_minor: number;
    currency_code: string;
    interval: string;
    interval_label: string;
    monthly_document_limit: number | null;
    trial_days: number;
    features: string[];
    limits: Record<string, unknown>;
}

/** A plan row as a package offers it: one price for one payment period. */
interface PackagePlan extends SubscriptionPlan {
    months: number;
    period_label: string;
    monthly_equivalent_minor: number;
    saving_percentage: number | null;
}

interface BillingPackage {
    public_id: string;
    name: string;
    summary: string | null;
    features: string[];
    monthly_document_limit: number | null;
    trial_days: number;
    is_featured: boolean;
    plans: PackagePlan[];
}

interface PaymentReference {
    public_id: string;
    entity: string;
    reference: string;
    amount_minor: number;
    currency_code: string;
    status: string;
    status_label: string;
    expires_at: string;
    paid_at: string | null;
    last_checked_at: string | null;
    environment: string;
}

interface Subscription {
    public_id: string;
    status: string;
    status_label: string;
    period_started_at: string | null;
    period_ends_at: string | null;
    cancel_at_period_end: boolean;
    plan: SubscriptionPlan;
}

interface SubscriptionCharge {
    public_id: string;
    extra_documents: number | null;
    returned: boolean;
    amount_minor: number;
    currency_code: string;
    status: string;
    status_label: string;
    created_at: string | null;
    paid_at: string | null;
    plan_name: string;
    coupon: {
        code: string;
        list_amount_minor: number;
        discount_minor: number;
    } | null;
    reference: PaymentReference | null;
    payment: HostedPayment | null;
}

interface HostedPayment {
    public_id: string;
    extra_documents: number | null;
    provider_id: string | null;
    sandbox_result: { method: string | null; code: string } | null;
    amount_minor: number;
    currency_code: string;
    status: string;
    status_label: string;
    environment: string;
    retry_after_at: string | null;
    can_resume: boolean;
}

interface Gateway {
    provider: string;
    method: string;
    environment: string;
    environment_label: string;
    available: boolean;
    sandbox_scenarios: { phone: string; label: string }[];
    production_enabled: boolean;
    maximum_amount_minor: number;
}

const props = defineProps<{
    plans: SubscriptionPlan[];
    packages: BillingPackage[];
    subscription: Subscription | null;
    activePayment: HostedPayment | null;
    documentPacks: DocumentPack[];
    charges: SubscriptionCharge[];
    gateway: Gateway;
    canManage: boolean;
}>();

const page = usePage();
const usage = computed(() => page.props.subscriptionAccess?.document_usage);
const returnedCharge = computed(() =>
    props.charges.find((charge) => charge.returned),
);
const selectedPlan = ref<SubscriptionPlan | null>(null);
const checkoutForm = useForm({
    plan_public_id: '',
    customer_phone: props.gateway.sandbox_scenarios[0]?.phone ?? '',
    coupon_code: '',
});
const resumeForm = useForm({});

/** What the plan costs with a discount code, as the server priced it. */
interface CouponQuote {
    code: string;
    description: string | null;
    list_amount_minor: number;
    discount_minor: number;
    amount_minor: number;
    /** Days of the plan for free, with no payment; 0 for money off. */
    free_days: number;
}

const couponOpen = ref(false);
const couponText = ref('');
const appliedCoupon = ref<CouponQuote | null>(null);
const couponRequest = useHttp<
    { plan_public_id: string; coupon_code: string },
    CouponQuote
>(previewCoupon(), { plan_public_id: '', coupon_code: '' });
const couponError = computed(
    () =>
        couponRequest.errors.coupon_code ??
        checkoutForm.errors.coupon_code ??
        null,
);

/** The applied code gives days for free: nothing goes to WiPay. */
const freeDays = computed(() => appliedCoupon.value?.free_days ?? 0);

function daysLabel(days: number): string {
    return days === 1 ? '1 dia' : `${days} dias`;
}

/** The figure the customer pays: the plan's price, less any applied code. */
const amountDue = computed(
    () =>
        appliedCoupon.value?.amount_minor ??
        selectedPlan.value?.amount_minor ??
        0,
);

function resetCoupon(): void {
    couponOpen.value = false;
    couponText.value = '';
    appliedCoupon.value = null;
    couponRequest.clearErrors();
    checkoutForm.clearErrors('coupon_code');
}

async function applyCoupon(): Promise<void> {
    if (selectedPlan.value === null || couponRequest.processing) {
        return;
    }

    checkoutForm.clearErrors('coupon_code');
    appliedCoupon.value = null;

    if (couponText.value.trim() === '') {
        couponRequest.setError('coupon_code', 'Escreva o código de desconto.');

        return;
    }

    couponRequest.plan_public_id = selectedPlan.value.public_id;
    couponRequest.coupon_code = couponText.value.trim();

    try {
        const quote = await couponRequest.submit();

        // A refusal answers 422: the reason is in couponRequest.errors.
        if (quote) {
            appliedCoupon.value = quote;
        }
    } catch {
        couponRequest.setError(
            'coupon_code',
            'Não foi possível verificar o código. Aguarde um momento e tente outra vez.',
        );
    }
}

function removeCoupon(): void {
    appliedCoupon.value = null;
    couponText.value = '';
    couponRequest.clearErrors();
    checkoutForm.clearErrors('coupon_code');
}

// Editing the code after it was applied means it has to be checked again.
watch(couponText, (text) => {
    if (
        appliedCoupon.value !== null &&
        text.trim().toUpperCase() !== appliedCoupon.value.code
    ) {
        appliedCoupon.value = null;
    }

    couponRequest.clearErrors();
});

const mfaEnabled = computed(
    () => page.props.auth.user?.two_factor_enabled === true,
);
const canStartCheckout = computed(
    () =>
        props.canManage &&
        mfaEnabled.value &&
        props.gateway.available &&
        props.activePayment === null,
);

/**
 * Why the plan buttons are off, said once beside them, so a disabled button
 * never looks like a broken one.
 */
const checkoutBlockedReason = computed((): string | null => {
    if (canStartCheckout.value) {
        return null;
    }

    if (!props.canManage) {
        return 'Só o dono ou um administrador pode mudar o plano.';
    }

    if (props.activePayment !== null) {
        return 'Conclua primeiro o pagamento em curso.';
    }

    if (!mfaEnabled.value) {
        return 'Para escolher um plano, active primeiro a verificação em dois passos.';
    }

    return 'Os pagamentos estão indisponíveis de momento. Tente mais tarde.';
});

/*
 * Packages: one card each, priced for the payment period chosen in the switch.
 * Only the periods some package sells are offered, and the person starts on the
 * one they already pay for.
 */
const periods = computed(() =>
    periodOptions(props.packages.flatMap((offer) => offer.plans)),
);
const chosenPeriod = ref(
    initialPeriod(periods.value, props.subscription?.plan.interval ?? null) ??
        '',
);
// A reload can take the chosen period off sale; fall back rather than show nothing.
const activePeriod = computed(() =>
    periods.value.some((option) => option.value === chosenPeriod.value)
        ? chosenPeriod.value
        : (initialPeriod(
              periods.value,
              props.subscription?.plan.interval ?? null,
          ) ?? ''),
);
const periodAnnouncement = ref('');

function choosePeriod(value: string): void {
    chosenPeriod.value = value;

    const option = periods.value.find((candidate) => candidate.value === value);

    periodAnnouncement.value = option ? `Preços: ${option.label}.` : '';
}

interface PackageCard {
    offer: BillingPackage;
    /** The package just below, when this one includes everything it has. */
    includes: string | null;
    /** What this package adds to that one, or everything when it stands alone. */
    features: string[];
    /** Marked «Recomendado»: never to someone already on it or above it. */
    isRecommended: boolean;
    /** The plan row for the chosen period, or null when this package has none. */
    plan: PackagePlan | null;
    /** The plan row the workspace pays for today is this very one. */
    isCurrentPlan: boolean;
    /** The workspace pays for another period of this package. */
    isCurrentPackage: boolean;
}

const packageCards = computed<PackageCard[]>(() => {
    const currentId = props.subscription?.plan.public_id;
    const currentIndex = props.packages.findIndex((offer) =>
        offer.plans.some((candidate) => candidate.public_id === currentId),
    );

    return props.packages.map((offer, index) => {
        const plan =
            offer.plans.find(
                (candidate) => candidate.interval === activePeriod.value,
            ) ?? null;
        const below = props.packages[index - 1];
        const added = below
            ? offer.features.filter(
                  (feature) => !below.features.includes(feature),
              )
            : [];
        const buildsOnBelow =
            below !== undefined &&
            below.features.length > 0 &&
            added.length > 0 &&
            below.features.every((feature) => offer.features.includes(feature));

        return {
            offer,
            plan,
            includes: buildsOnBelow ? below.name : null,
            features: buildsOnBelow ? added : offer.features,
            isRecommended: offer.is_featured && currentIndex < index,
            isCurrentPlan: plan !== null && plan.public_id === currentId,
            isCurrentPackage: index === currentIndex,
        };
    });
});

/** Where today falls in the period already paid for, from 0 to 100. */
const periodProgress = computed((): number | null => {
    const from = Date.parse(props.subscription?.period_started_at ?? '');
    const until = Date.parse(props.subscription?.period_ends_at ?? '');

    if (Number.isNaN(from) || Number.isNaN(until) || until <= from) {
        return null;
    }

    return Math.min(
        100,
        Math.max(0, ((Date.now() - from) / (until - from)) * 100),
    );
});

const periodRemaining = computed((): string | null => {
    const until = Date.parse(props.subscription?.period_ends_at ?? '');

    if (Number.isNaN(until)) {
        return null;
    }

    const days = Math.ceil((until - Date.now()) / 86_400_000);

    if (days <= 0) {
        return 'O período terminou';
    }

    return days === 1 ? 'Falta 1 dia' : `Faltam ${days} dias`;
});

function packageButtonLabel(card: PackageCard): string {
    if (props.activePayment) {
        return 'Conclua o pagamento activo';
    }

    if (card.isCurrentPlan) {
        return 'Renovar este plano';
    }

    return card.isCurrentPackage ? 'Mudar para este período' : 'Escolher plano';
}

function chooseCardPlan(card: PackageCard): void {
    if (card.plan !== null) {
        openCheckout(card.plan);
    }
}

const { start: startPaymentPolling, stop: stopPaymentPolling } = usePoll(
    5000,
    {
        only: [
            'activePayment',
            'subscription',
            'subscriptionAccess',
            'documentPacks',
            'charges',
        ],
    },
    { autoStart: false },
);
watch(
    () => props.activePayment?.status,
    (status) => {
        if (
            status &&
            ['created', 'creating', 'pending', 'paid', 'rejected'].includes(
                status,
            )
        ) {
            startPaymentPolling();
        } else {
            stopPaymentPolling();
        }
    },
    { immediate: true },
);

function resumePayment(): void {
    if (props.activePayment === null) {
        return;
    }

    resumeForm.post(resume.url(props.activePayment.public_id));
}

function formatMoney(amountMinor: number, currencyCode = 'AOA'): string {
    return new Intl.NumberFormat('pt-AO', {
        style: 'currency',
        currency: currencyCode,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(amountMinor / 100);
}

function formatDate(value: string | null, includeTime = false): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('pt-AO', {
        dateStyle: 'medium',
        ...(includeTime ? { timeStyle: 'short' as const } : {}),
        timeZone: 'Africa/Luanda',
    }).format(new Date(value));
}

function statusTone(status: string): BadgeTone {
    if (['active', 'paid'].includes(status)) {
        return 'success';
    }

    if (
        ['created', 'creating', 'pending', 'past_due', 'review'].includes(
            status,
        )
    ) {
        return 'warning';
    }

    if (['failed', 'cancelled', 'rejected'].includes(status)) {
        return 'danger';
    }

    if (status === 'trialing') {
        return 'info';
    }

    return 'neutral';
}

function isCurrentPlan(plan: SubscriptionPlan): boolean {
    return props.subscription?.plan.public_id === plan.public_id;
}

function openCheckout(plan: SubscriptionPlan): void {
    if (!canStartCheckout.value) {
        return;
    }

    checkoutForm.clearErrors();
    checkoutForm.plan_public_id = plan.public_id;
    resetCoupon();
    selectedPlan.value = plan;
}

function closeCheckout(): void {
    if (!checkoutForm.processing) {
        selectedPlan.value = null;
    }
}

function submitCheckout(): void {
    if (selectedPlan.value === null) {
        return;
    }

    checkoutForm.coupon_code = appliedCoupon.value?.code ?? '';
    checkoutForm.post(
        freeDays.value > 0 ? redeemCoupon.url() : checkout.url(),
        {
            preserveScroll: true,
            onSuccess: () => {
                selectedPlan.value = null;
            },
            onError: (errors) => {
                // The code stopped applying between the preview and the payment.
                if (errors.coupon_code) {
                    appliedCoupon.value = null;
                    couponOpen.value = true;
                }
            },
        },
    );
}
</script>

<template>
    <AppLayout>
        <Head title="Plano e cobrança" />

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-8">
                <AccountSettingsNav />
                <FlashBanner />
                <PageHeader
                    eyebrow="Configuração"
                    title="Plano e cobrança"
                    description="Consulte a sua assinatura e os pagamentos. As compras ficam disponíveis após confirmação da WiPay."
                >
                </PageHeader>

                <section
                    v-if="returnedCharge && !activePayment"
                    role="status"
                    class="notice"
                    :class="
                        returnedCharge.status === 'paid'
                            ? 'notice-positive'
                            : 'notice-critical'
                    "
                >
                    <strong class="font-semibold">
                        {{
                            returnedCharge.status === 'paid'
                                ? 'Pagamento confirmado pela WiPay.'
                                : 'Pagamento recusado pela WiPay.'
                        }}
                    </strong>
                    {{ returnedCharge.plan_name }} ·
                    {{
                        formatMoney(
                            returnedCharge.amount_minor,
                            returnedCharge.currency_code,
                        )
                    }}.
                    <template v-if="returnedCharge.status !== 'paid'">
                        A assinatura e o saldo de documentos não mudaram.
                    </template>
                    <template v-else-if="returnedCharge.extra_documents">
                        O pacote foi creditado sem alterar a validade da
                        assinatura.
                    </template>
                    <template v-else-if="subscription?.period_ends_at">
                        Assinatura activa até
                        {{ formatDate(subscription.period_ends_at) }}.
                    </template>
                </section>

                <section
                    v-if="gateway.environment === 'sandbox'"
                    class="notice notice-warning"
                    aria-labelledby="simulation-heading"
                >
                    <p class="flex gap-3">
                        <TriangleAlert
                            class="mt-0.5 size-4 shrink-0 text-[var(--ui-warning)]"
                            aria-hidden="true"
                        />
                        <span class="text-[var(--ui-ink-2)]">
                            <strong
                                id="simulation-heading"
                                class="font-semibold text-[var(--ui-ink)]"
                                >Ambiente de testes, sem movimento de
                                dinheiro.</strong
                            >
                            <template v-if="gateway.sandbox_scenarios.length">
                                Na WiPay, escolha Multicaixa para pagar por
                                referência ou com Multicaixa Express. Para
                                é-Kwanza, escolha Carteira Digital. Use apenas
                                os números de teste.
                            </template>
                            <template v-else>
                                Use os números de teste da WiPay e nunca dados
                                de pagamento reais. O que confirmar aqui não
                                activa uma assinatura em produção.
                            </template>
                        </span>
                    </p>
                </section>

                <section
                    v-if="!gateway.available"
                    class="rounded-xl surface p-5"
                    role="status"
                >
                    <h2 class="text-sm font-semibold text-[var(--ui-ink)]">
                        Pagamentos temporariamente indisponíveis
                    </h2>
                    <p class="mt-1 text-sm text-[var(--ui-ink-3)]">
                        A ligação com o operador ainda não está pronta. Pode
                        consultar o plano e o histórico; não efectue
                        transferências manuais.
                    </p>
                </section>

                <section
                    v-if="!mfaEnabled && activePayment !== null"
                    class="notice notice-info"
                    aria-labelledby="mfa-heading"
                >
                    <p class="flex gap-3">
                        <LockKeyhole
                            class="mt-0.5 size-4 shrink-0 text-[var(--ui-ink-2)]"
                            aria-hidden="true"
                        />
                        <span class="text-[var(--ui-ink-2)]">
                            <strong
                                id="mfa-heading"
                                class="font-semibold text-[var(--ui-ink)]"
                                >Active a verificação em dois passos.</strong
                            >
                            É precisa para continuar o pagamento.
                            <Link
                                :href="security.url()"
                                class="font-semibold text-[var(--ui-ink)] underline underline-offset-2 hover:no-underline"
                                >Configurar segurança</Link
                            >
                        </span>
                    </p>
                </section>

                <!-- The payment card exists only while a payment is under
                     way. With none, the plan stands alone across the page. -->
                <div
                    :class="[
                        'grid gap-6',
                        activePayment
                            ? 'xl:grid-cols-[minmax(0,1.55fr)_minmax(22rem,0.85fr)]'
                            : '',
                    ]"
                >
                    <section
                        v-if="activePayment"
                        class="rounded-xl surface p-6"
                        aria-labelledby="hosted-payment-heading"
                        aria-live="polite"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-3"
                        >
                            <h2
                                id="hosted-payment-heading"
                                class="text-base font-semibold text-[var(--ui-ink)]"
                            >
                                <template v-if="activePayment.extra_documents">
                                    {{
                                        plural(
                                            activePayment.extra_documents,
                                            'documento extra',
                                            'documentos extra',
                                        )
                                    }}
                                </template>
                                <template v-else>Pagamento WiPay</template>
                            </h2>
                            <StatusBadge
                                :label="activePayment.status_label"
                                :tone="statusTone(activePayment.status)"
                            />
                        </div>
                        <p
                            class="mt-5 numeric text-3xl font-semibold text-[var(--ui-ink)]"
                        >
                            {{
                                formatMoney(
                                    activePayment.amount_minor,
                                    activePayment.currency_code,
                                )
                            }}
                        </p>
                        <p class="mt-2 text-sm text-[var(--ui-ink-3)]">
                            <template v-if="activePayment.status === 'review'"
                                >Ainda não foi possível confirmar o resultado.
                                Não repita o pagamento. Contacte o apoio e
                                indique o identificador abaixo.</template
                            >
                            <template
                                v-else-if="activePayment.status === 'paid'"
                                >Pagamento confirmado. Estamos a actualizar
                                {{
                                    activePayment.extra_documents
                                        ? 'o limite de documentos'
                                        : 'a assinatura'
                                }}.</template
                            >
                            <template
                                v-else-if="activePayment.status === 'rejected'"
                            >
                                O operador recusou o pagamento. Estamos a fechar
                                este pedido; poderá iniciar outro quando o
                                estado for actualizado.
                            </template>
                            <template
                                v-else-if="activePayment.status === 'created'"
                                >O pedido ainda não foi iniciado. Pode tentar
                                novamente com o mesmo identificador.</template
                            >
                            <template v-else
                                >A confirmação chega directamente da WiPay.
                                Voltar da página de pagamento não confirma, por
                                si só, o pagamento.</template
                            >
                        </p>
                        <p
                            class="mt-4 numeric text-xs break-all text-[var(--ui-ink-3)]"
                        >
                            {{ activePayment.public_id }}
                        </p>
                        <p
                            v-if="activePayment.retry_after_at"
                            class="mt-3 text-sm text-[var(--ui-ink-3)]"
                        >
                            Tente novamente após
                            {{
                                formatDate(activePayment.retry_after_at, true)
                            }}.
                        </p>
                        <AppButton
                            variant="gold"
                            v-if="activePayment.can_resume && canManage"
                            :disabled="resumeForm.processing || !mfaEnabled"
                            @click="resumePayment"
                        >
                            <LoaderCircle
                                v-if="resumeForm.processing"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />
                            <CreditCard
                                v-else
                                class="size-4"
                                aria-hidden="true"
                            />
                            {{
                                activePayment.status === 'created'
                                    ? 'Tentar novamente'
                                    : 'Continuar na WiPay'
                            }}
                        </AppButton>
                    </section>

                    <aside
                        class="overflow-hidden rounded-xl surface"
                        aria-labelledby="subscription-heading"
                    >
                        <div
                            v-if="subscription"
                            :class="[
                                'grid gap-x-12 gap-y-6 p-5 sm:p-6',
                                activePayment
                                    ? ''
                                    : 'lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)] lg:items-end',
                            ]"
                        >
                            <div class="min-w-0">
                                <div class="flex items-center gap-2.5">
                                    <h2
                                        id="subscription-heading"
                                        class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                    >
                                        O seu plano
                                    </h2>
                                    <StatusBadge
                                        :label="subscription.status_label"
                                        :tone="statusTone(subscription.status)"
                                        quiet
                                    />
                                </div>
                                <p
                                    class="mt-1.5 text-[1.75rem]/9 display text-[var(--ui-ink)]"
                                >
                                    {{ subscription.plan.name }}
                                </p>
                                <p
                                    class="mt-0.5 numeric text-sm text-[var(--ui-ink-2)]"
                                >
                                    {{
                                        formatMinor(
                                            subscription.plan.amount_minor,
                                        )
                                    }}
                                    {{
                                        currencyLabel(
                                            subscription.plan.currency_code,
                                        )
                                    }},
                                    {{
                                        subscription.plan.interval_label.toLowerCase()
                                    }}
                                </p>
                            </div>

                            <!-- The period already paid for, with the gold dot
                                 where today is. -->
                            <div v-if="periodProgress !== null">
                                <p
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    {{ periodRemaining }}
                                </p>
                                <div
                                    class="relative mt-3 h-1 rounded-full bg-[var(--ui-line-strong)]"
                                    aria-hidden="true"
                                >
                                    <span
                                        class="absolute inset-y-0 start-0 rounded-full bg-[var(--ui-ink)]"
                                        :style="{ width: `${periodProgress}%` }"
                                    />
                                    <span
                                        class="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full bg-accent-400 ring-[3px] ring-[var(--surface-raised)]"
                                        :style="{
                                            insetInlineStart: `clamp(0.375rem, ${periodProgress}%, calc(100% - 0.375rem))`,
                                        }"
                                    />
                                </div>
                                <dl
                                    class="mt-3 flex justify-between gap-4 numeric text-[0.8125rem]"
                                >
                                    <div class="flex gap-1.5">
                                        <dt class="text-[var(--ui-ink-3)]">
                                            Desde
                                        </dt>
                                        <dd class="text-[var(--ui-ink-2)]">
                                            {{
                                                formatDate(
                                                    subscription.period_started_at,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                    <div class="flex gap-1.5">
                                        <dt class="text-[var(--ui-ink-3)]">
                                            Válido até
                                        </dt>
                                        <dd
                                            class="font-medium text-[var(--ui-ink)]"
                                        >
                                            {{
                                                formatDate(
                                                    subscription.period_ends_at,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                            <p
                                v-else-if="subscription.period_ends_at"
                                class="text-sm text-[var(--ui-ink-2)]"
                            >
                                Válido até
                                {{ formatDate(subscription.period_ends_at) }}
                            </p>
                            <div
                                v-if="usage"
                                class="col-span-full flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-t border-[var(--ui-line)] pt-4 text-sm"
                            >
                                <div>
                                    <h3
                                        class="font-semibold text-[var(--ui-ink)]"
                                    >
                                        {{
                                            usage.sandbox_usage
                                                ? 'Documentos este mês · Consumo de teste'
                                                : 'Documentos fiscais em produção este mês'
                                        }}
                                    </h3>
                                    <p class="mt-1 text-[var(--ui-ink-2)]">
                                        <template v-if="usage.limit !== null">
                                            <strong
                                                v-if="usage.near_limit"
                                                class="text-[var(--ui-gold-ink)]"
                                                >Perto do limite mensal.</strong
                                            >
                                            <span v-if="usage.extra_documents">
                                                Inclui
                                                {{
                                                    plural(
                                                        usage.extra_documents,
                                                        'documento extra',
                                                        'documentos extra',
                                                    )
                                                }}.
                                            </span>
                                            O limite renova-se em
                                            {{ formatDate(usage.resets_at) }}.
                                        </template>
                                        <template v-else
                                            >Emissão ilimitada.</template
                                        >
                                    </p>
                                </div>
                                <div class="numeric sm:text-right">
                                    <p
                                        class="font-semibold text-[var(--ui-ink)]"
                                    >
                                        {{ usage.used.toLocaleString('pt-AO') }}
                                        <template v-if="usage.limit !== null">
                                            de
                                            {{
                                                usage.limit.toLocaleString(
                                                    'pt-AO',
                                                )
                                            }}</template
                                        >
                                    </p>
                                    <p
                                        v-if="usage.remaining !== null"
                                        class="mt-1 text-[var(--ui-ink-2)]"
                                    >
                                        {{
                                            usage.remaining === 0
                                                ? 'Limite atingido'
                                                : plural(
                                                      usage.remaining,
                                                      'disponível',
                                                      'disponíveis',
                                                  )
                                        }}
                                    </p>
                                </div>
                            </div>
                            <DocumentPackCheckout
                                v-if="
                                    usage?.remaining === 0 &&
                                    documentPacks.length > 0 &&
                                    !activePayment &&
                                    page.props.subscriptionAccess?.features
                                        .invoicing
                                "
                                :packs="documentPacks"
                                :can-manage="canManage"
                                :gateway-available="gateway.available"
                                :sandbox-scenarios="gateway.sandbox_scenarios"
                            />
                        </div>

                        <div v-else class="p-5 sm:p-6">
                            <h2
                                id="subscription-heading"
                                class="text-base font-semibold text-[var(--ui-ink)]"
                            >
                                Sem assinatura activa
                            </h2>
                            <p class="mt-1 text-sm/6 text-[var(--ui-ink-2)]">
                                Escolha um plano abaixo para continuar a
                                facturar. Os documentos que já emitiu não se
                                perdem.
                            </p>
                        </div>
                    </aside>
                </div>

                <section aria-labelledby="plans-heading">
                    <div
                        class="flex flex-wrap items-end justify-between gap-x-8 gap-y-4"
                    >
                        <div class="min-w-0">
                            <h2
                                id="plans-heading"
                                class="text-xl display text-[var(--ui-ink)]"
                            >
                                {{
                                    subscription ? 'Mudar ou renovar' : 'Planos'
                                }}
                            </h2>
                            <p
                                v-if="checkoutBlockedReason"
                                class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                            >
                                <LockKeyhole
                                    class="me-1 inline size-3.5 align-[-0.15em]"
                                    aria-hidden="true"
                                />
                                {{ checkoutBlockedReason }}
                                <Link
                                    v-if="
                                        canManage &&
                                        !mfaEnabled &&
                                        activePayment === null
                                    "
                                    :href="security.url()"
                                    class="font-semibold text-[var(--ui-ink)] underline underline-offset-2 hover:no-underline"
                                    >Activar</Link
                                >
                            </p>
                            <p
                                v-else
                                class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                            >
                                O preço de cada plano é o total do período, em
                                kwanzas. O limite é mensal e inclui apenas
                                documentos fiscais emitidos em produção.
                            </p>
                        </div>
                        <PeriodSwitch
                            v-if="packages.length > 0 && periods.length > 1"
                            :model-value="activePeriod"
                            :options="periods"
                            label="Período de pagamento"
                            @update:model-value="choosePeriod"
                        />
                    </div>

                    <template v-if="packages.length > 0">
                        <p class="sr-only" role="status" aria-live="polite">
                            {{ periodAnnouncement }}
                        </p>

                        <div
                            class="mt-6 grid grid-cols-1 items-stretch gap-4 md:grid-cols-[repeat(auto-fit,minmax(15rem,1fr))]"
                        >
                            <article
                                v-for="card in packageCards"
                                :key="card.offer.public_id"
                                :aria-labelledby="`package-${card.offer.public_id}`"
                                :class="[
                                    'bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)]',
                                    card.isRecommended
                                        ? 'ring-[1.5px] ring-accent-400'
                                        : card.isCurrentPlan
                                          ? 'ring-[1.5px] ring-[var(--ui-ink)]'
                                          : 'ring-1 ring-[var(--ui-line)]',
                                    'relative flex rounded-xl p-6',
                                ]"
                            >
                                <!-- On the card's top edge, so it adds nothing to the flow and the cards stay aligned. -->
                                <p
                                    v-if="card.isRecommended"
                                    :class="[
                                        'bg-[var(--surface-raised)] text-[var(--ui-ink)] dark:text-accent-300',
                                        'absolute start-5 -top-3 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-[1.5px] ring-accent-400',
                                    ]"
                                >
                                    Recomendado
                                </p>
                                <div class="flex w-full min-w-0 flex-col">
                                    <div
                                        class="flex items-start justify-between gap-4"
                                    >
                                        <div class="min-w-0">
                                            <h3
                                                :id="`package-${card.offer.public_id}`"
                                                :class="[
                                                    'text-[var(--ui-ink-2)]',
                                                    'text-base font-semibold [overflow-wrap:anywhere]',
                                                ]"
                                            >
                                                {{ card.offer.name }}
                                            </h3>
                                        </div>
                                        <StatusBadge
                                            v-if="card.isCurrentPlan"
                                            label="Plano actual"
                                            tone="success"
                                        />
                                        <StatusBadge
                                            v-else-if="card.isCurrentPackage"
                                            label="O seu pacote"
                                            tone="neutral"
                                        />
                                    </div>

                                    <!--
                                        The price block keeps one height whatever
                                        the period: tabular figures, the period on
                                        its own line, and room for two lines of
                                        saving, so switching never moves the card.
                                    -->
                                    <div class="mt-4 min-h-[6.5rem]">
                                        <template v-if="card.plan">
                                            <p
                                                class="flex items-baseline gap-x-2"
                                            >
                                                <span
                                                    class="numeric text-[2rem]/10 font-semibold tracking-tight [overflow-wrap:anywhere]"
                                                >
                                                    {{
                                                        formatMinor(
                                                            card.plan
                                                                .amount_minor,
                                                        )
                                                    }}
                                                </span>
                                                <span
                                                    :class="[
                                                        'text-[var(--ui-ink-3)]',
                                                        'text-sm font-medium',
                                                    ]"
                                                >
                                                    {{
                                                        currencyLabel(
                                                            card.plan
                                                                .currency_code,
                                                        )
                                                    }}
                                                </span>
                                            </p>
                                            <p
                                                :class="[
                                                    'text-[var(--ui-ink-3)]',
                                                    'mt-1 text-sm/5',
                                                ]"
                                            >
                                                {{ card.plan.period_label }}
                                            </p>
                                            <p
                                                :class="[
                                                    'text-[var(--ui-ink-2)]',
                                                    'mt-2 min-h-10 numeric text-sm/5',
                                                ]"
                                            >
                                                <template
                                                    v-if="card.plan.months > 1"
                                                >
                                                    ≈
                                                    {{
                                                        formatMinorWhole(
                                                            card.plan
                                                                .monthly_equivalent_minor,
                                                        )
                                                    }}
                                                    {{
                                                        currencyLabel(
                                                            card.plan
                                                                .currency_code,
                                                        )
                                                    }}
                                                    por mês<template
                                                        v-if="
                                                            card.plan
                                                                .saving_percentage !==
                                                            null
                                                        "
                                                    >
                                                        · poupa
                                                        {{
                                                            card.plan
                                                                .saving_percentage
                                                        }}%</template
                                                    >
                                                </template>
                                            </p>
                                        </template>
                                        <p
                                            v-else
                                            :id="`package-${card.offer.public_id}-unavailable`"
                                            :class="[
                                                'text-[var(--ui-ink-2)]',
                                                'text-sm/6 font-medium',
                                            ]"
                                        >
                                            Não disponível neste período
                                        </p>
                                    </div>

                                    <p
                                        :class="[
                                            'text-[var(--ui-ink-2)]',
                                            'mt-3 text-sm/6 [overflow-wrap:anywhere]',
                                        ]"
                                    >
                                        {{
                                            card.offer.summary ??
                                            'Facturação electrónica preparada para crescer consigo.'
                                        }}
                                    </p>
                                    <p
                                        class="mt-3 numeric text-sm font-semibold text-[var(--ui-ink)]"
                                    >
                                        {{
                                            monthlyDocumentLabel(
                                                card.offer
                                                    .monthly_document_limit,
                                            )
                                        }}
                                    </p>
                                    <p
                                        v-if="card.includes"
                                        class="mt-5 text-sm/5 font-semibold text-[var(--ui-ink)]"
                                    >
                                        Tudo do {{ card.includes }}, e ainda:
                                    </p>
                                    <ul
                                        role="list"
                                        :class="[
                                            'text-[var(--ui-ink-2)]',
                                            card.includes ? 'mt-3' : 'mt-5',
                                            'flex-1 space-y-2 text-sm/5',
                                        ]"
                                    >
                                        <li
                                            v-for="feature in card.features"
                                            :key="feature"
                                            class="flex gap-x-2.5"
                                        >
                                            <Check
                                                :class="[
                                                    'text-[var(--ui-positive)]',
                                                    'mt-0.5 size-4 shrink-0',
                                                ]"
                                                aria-hidden="true"
                                            />
                                            <span
                                                class="min-w-0 [overflow-wrap:anywhere]"
                                                >{{ feature }}</span
                                            >
                                        </li>
                                    </ul>
                                    <!-- An offer to try it means nothing to
                                         someone already on a plan. -->
                                    <p
                                        v-if="
                                            card.offer.trial_days > 0 &&
                                            subscription === null
                                        "
                                        :class="[
                                            'text-[var(--ui-ink-2)]',
                                            'mt-6 text-sm/6 font-medium',
                                        ]"
                                    >
                                        {{
                                            card.offer.trial_days === 1
                                                ? '1 dia de experiência'
                                                : `${card.offer.trial_days} dias de experiência desde a criação do espaço`
                                        }}
                                    </p>
                                    <button
                                        type="button"
                                        :aria-describedby="
                                            card.plan === null
                                                ? `package-${card.offer.public_id}-unavailable`
                                                : `package-${card.offer.public_id}`
                                        "
                                        :aria-disabled="card.plan === null"
                                        :disabled="!canStartCheckout"
                                        :class="[
                                            buttonClass(
                                                card.isCurrentPlan
                                                    ? 'outline'
                                                    : 'ink',
                                                'lg',
                                            ),
                                            'mt-7 w-full',
                                        ]"
                                        @click="chooseCardPlan(card)"
                                    >
                                        {{ packageButtonLabel(card) }}
                                    </button>
                                </div>
                            </article>
                        </div>
                    </template>

                    <div
                        v-else-if="plans.length > 0"
                        class="mt-6 grid grid-cols-1 items-stretch gap-4 lg:grid-cols-3"
                    >
                        <article
                            v-for="plan in plans"
                            :key="plan.public_id"
                            :class="[
                                isCurrentPlan(plan)
                                    ? 'ring-[1.5px] ring-[var(--ui-ink)]'
                                    : 'ring-1 ring-[var(--ui-line)]',
                                'relative flex rounded-xl bg-[var(--surface-raised)] p-6 text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)]',
                            ]"
                        >
                            <div class="flex w-full flex-col">
                                <div
                                    class="flex items-start justify-between gap-4"
                                >
                                    <h3
                                        :id="`plan-${plan.code}`"
                                        :class="[
                                            'text-[var(--ui-ink-2)]',
                                            'text-base font-semibold',
                                        ]"
                                    >
                                        {{ plan.name }}
                                    </h3>
                                    <StatusBadge
                                        v-if="isCurrentPlan(plan)"
                                        label="Plano actual"
                                        tone="success"
                                    />
                                </div>
                                <p class="mt-5 flex items-baseline gap-x-2">
                                    <span
                                        class="numeric text-4xl font-semibold tracking-tight"
                                    >
                                        {{
                                            formatMoney(
                                                plan.amount_minor,
                                                plan.currency_code,
                                            )
                                        }}
                                    </span>
                                    <span
                                        :class="[
                                            'text-[var(--ui-ink-3)]',
                                            'text-sm',
                                        ]"
                                    >
                                        /
                                        {{ plan.interval_label.toLowerCase() }}
                                    </span>
                                </p>
                                <p
                                    :class="[
                                        'text-[var(--ui-ink-2)]',
                                        'mt-5 min-h-12 text-sm/6',
                                    ]"
                                >
                                    {{
                                        plan.summary ??
                                        'Facturação electrónica preparada para crescer consigo.'
                                    }}
                                </p>
                                <p
                                    class="mt-3 numeric text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    {{
                                        monthlyDocumentLabel(
                                            plan.monthly_document_limit,
                                        )
                                    }}
                                </p>
                                <ul
                                    role="list"
                                    :class="[
                                        'text-[var(--ui-ink-2)]',
                                        'mt-5 flex-1 space-y-2 text-sm/5',
                                    ]"
                                >
                                    <li
                                        v-for="feature in plan.features"
                                        :key="feature"
                                        class="flex gap-x-2.5"
                                    >
                                        <Check
                                            :class="[
                                                'text-[var(--ui-positive)]',
                                                'mt-0.5 size-4 shrink-0',
                                            ]"
                                            aria-hidden="true"
                                        />
                                        {{ feature }}
                                    </li>
                                </ul>
                                <button
                                    type="button"
                                    :aria-describedby="`plan-${plan.code}`"
                                    :disabled="!canStartCheckout"
                                    :class="[
                                        buttonClass(
                                            isCurrentPlan(plan)
                                                ? 'outline'
                                                : 'ink',
                                            'lg',
                                        ),
                                        'mt-7 w-full',
                                    ]"
                                    @click="openCheckout(plan)"
                                >
                                    {{
                                        activePayment
                                            ? 'Conclua o pagamento activo'
                                            : isCurrentPlan(plan)
                                              ? 'Renovar este plano'
                                              : 'Escolher plano'
                                    }}
                                </button>
                            </div>
                        </article>
                    </div>

                    <div
                        v-else
                        class="mt-8 rounded-xl border border-dashed border-[var(--ui-line-strong)] bg-[var(--surface-raised)] px-6 py-12 text-center"
                    >
                        <PackageOpen
                            class="mx-auto size-12 text-[var(--ui-ink-3)]"
                            aria-hidden="true"
                        />
                        <h3
                            class="mt-3 text-sm font-semibold text-[var(--ui-ink)]"
                        >
                            Ainda não existem planos publicados
                        </h3>
                        <p
                            class="mx-auto mt-1 max-w-lg text-sm/6 text-[var(--ui-ink-3)]"
                        >
                            Estamos a fechar os preços. Assim que houver planos
                            disponíveis, aparecem aqui e pode subscrever sem
                            sair desta página.
                        </p>
                    </div>
                </section>

                <section
                    class="overflow-hidden rounded-xl surface"
                    aria-labelledby="history-heading"
                >
                    <div class="px-5 py-4 sm:px-6">
                        <h2
                            id="history-heading"
                            class="text-sm font-semibold text-[var(--ui-ink)]"
                        >
                            Histórico de cobranças
                        </h2>
                        <p
                            class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            {{
                                charges.length > 0
                                    ? 'As vinte cobranças mais recentes.'
                                    : 'Ainda não há cobranças. A primeira aparece aqui assim que pagar.'
                            }}
                        </p>
                    </div>

                    <div
                        v-if="charges.length > 0"
                        class="flow-root border-t border-[var(--ui-line)]"
                    >
                        <div class="overflow-x-auto">
                            <div class="inline-block min-w-full align-middle">
                                <DataTable
                                    ><template #head>
                                        <th scope="col">Compra</th>
                                        <th scope="col">Pagamento</th>
                                        <th scope="col">Data</th>
                                        <th scope="col">Estado</th>
                                        <th scope="col" class="text-right">
                                            Valor
                                        </th>
                                    </template>
                                    <tr
                                        v-for="charge in charges"
                                        :key="charge.public_id"
                                        class="transition hover:bg-[var(--ui-head)]"
                                    >
                                        <td class="text-sm whitespace-nowrap">
                                            <p
                                                class="font-semibold text-[var(--ui-ink)]"
                                            >
                                                {{ charge.plan_name }}
                                            </p>
                                            <p
                                                class="mt-0.5 numeric text-[0.7rem] text-[var(--ui-ink-3)]"
                                            >
                                                {{ charge.public_id }}
                                            </p>
                                            <p
                                                v-if="charge.coupon"
                                                class="mt-0.5 inline-flex items-center gap-1 text-xs text-[var(--ui-ink-3)]"
                                            >
                                                <TicketPercent
                                                    class="size-3.5"
                                                    aria-hidden="true"
                                                />
                                                Código
                                                <span class="numeric">{{
                                                    charge.coupon.code
                                                }}</span>
                                                · −{{
                                                    formatMoney(
                                                        charge.coupon
                                                            .discount_minor,
                                                        charge.currency_code,
                                                    )
                                                }}
                                            </p>
                                        </td>
                                        <td
                                            class="text-sm whitespace-nowrap text-[var(--ui-ink-2)]"
                                        >
                                            <span
                                                v-if="charge.reference"
                                                class="numeric font-medium tracking-wide"
                                            >
                                                Registo antigo:
                                                {{ charge.reference.entity }}
                                                ·
                                                {{ charge.reference.reference }}
                                            </span>
                                            <span
                                                v-else-if="charge.payment"
                                                class="numeric text-xs"
                                            >
                                                <span
                                                    v-if="
                                                        charge.payment
                                                            .sandbox_result
                                                    "
                                                    class="mb-1 block font-medium text-[var(--ui-ink)]"
                                                >
                                                    {{
                                                        charge.payment
                                                            .sandbox_result
                                                            .method ??
                                                        'Pagamento online'
                                                    }}
                                                    ·
                                                    {{
                                                        charge.payment
                                                            .sandbox_result.code
                                                    }}
                                                </span>
                                                WiPay ·
                                                {{ charge.payment.public_id }}
                                            </span>
                                            <span
                                                v-else-if="
                                                    charge.coupon &&
                                                    charge.amount_minor === 0
                                                "
                                                >Grátis com código</span
                                            >
                                            <span v-else>—</span>
                                        </td>
                                        <td
                                            class="text-sm whitespace-nowrap text-[var(--ui-ink-3)]"
                                        >
                                            {{
                                                formatDate(
                                                    charge.created_at,
                                                    true,
                                                )
                                            }}
                                        </td>
                                        <td class="text-sm whitespace-nowrap">
                                            <StatusBadge
                                                :label="
                                                    charge.payment
                                                        ?.status_label ??
                                                    charge.status_label
                                                "
                                                :tone="
                                                    statusTone(
                                                        charge.payment
                                                            ?.status ??
                                                            charge.status,
                                                    )
                                                "
                                            />
                                        </td>
                                        <td
                                            class="text-right text-sm font-semibold whitespace-nowrap text-[var(--ui-ink)]"
                                        >
                                            {{
                                                formatMoney(
                                                    charge.amount_minor,
                                                    charge.currency_code,
                                                )
                                            }}
                                        </td>
                                    </tr>
                                </DataTable>
                            </div>
                        </div>
                    </div>
                </section>

                <p
                    class="flex max-w-3xl gap-2.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                >
                    <ShieldCheck
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        Paga na página segura da WiPay e não guardamos PINs nem
                        dados bancários. Só confirmamos o pagamento se o valor
                        corresponder ao da compra. Clicar duas vezes ou repetir
                        o pedido não cria uma segunda cobrança.
                    </span>
                </p>
            </div>
        </div>

        <TransitionRoot as="template" :show="selectedPlan !== null">
            <Dialog class="relative z-50" @close="closeCheckout">
                <TransitionChild
                    as="template"
                    enter="ease-out duration-300"
                    enter-from="opacity-0"
                    enter-to="opacity-100"
                    leave="ease-in duration-200"
                    leave-from="opacity-100"
                    leave-to="opacity-0"
                >
                    <div
                        class="fixed inset-0 dialog-scrim transition-opacity"
                    />
                </TransitionChild>

                <div class="fixed inset-0 z-50 w-screen overflow-y-auto">
                    <div
                        class="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-6"
                    >
                        <TransitionChild
                            as="template"
                            enter="ease-out duration-300"
                            enter-from="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                            enter-to="opacity-100 translate-y-0 sm:scale-100"
                            leave="ease-in duration-200"
                            leave-from="opacity-100 translate-y-0 sm:scale-100"
                            leave-to="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                        >
                            <DialogPanel
                                class="relative w-full transform overflow-hidden dialog-panel p-6 text-left transition-all sm:max-w-lg sm:p-7"
                            >
                                <button
                                    type="button"
                                    class="absolute top-4 right-4 icon-button text-[var(--ui-ink-3)] transition hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink-2)] focus-visible:outline-2 focus-visible:outline-brand-600"
                                    aria-label="Fechar confirmação"
                                    @click="closeCheckout"
                                >
                                    <X class="size-5" aria-hidden="true" />
                                </button>

                                <div
                                    class="grid size-9 place-items-center rounded-lg bg-[var(--ui-well)] text-[var(--ui-ink-2)]"
                                >
                                    <CreditCard
                                        class="size-5"
                                        aria-hidden="true"
                                    />
                                </div>
                                <DialogTitle
                                    as="h2"
                                    class="mt-5 pr-10 text-lg font-semibold text-[var(--ui-ink)]"
                                >
                                    {{
                                        freeDays > 0
                                            ? 'Activar tempo grátis'
                                            : 'Continuar para a WiPay'
                                    }}
                                </DialogTitle>
                                <p
                                    class="mt-2 text-sm/6 text-[var(--ui-ink-3)]"
                                >
                                    <template v-if="freeDays > 0"
                                        >Confirme antes de activar sem pagamento
                                        o plano</template
                                    ><template v-else
                                        >Confirme os dados antes de criar uma
                                        instrução de pagamento para o
                                        plano</template
                                    >
                                    <strong
                                        class="font-semibold text-[var(--ui-ink)]"
                                        >{{ selectedPlan?.name }}</strong
                                    >.
                                </p>

                                <dl
                                    v-if="selectedPlan"
                                    class="mt-6 divide-y divide-[var(--ui-line)] rounded-xl border border-[var(--ui-line)]"
                                >
                                    <div
                                        class="flex items-center justify-between gap-4 px-4 py-3"
                                    >
                                        <dt
                                            class="text-sm text-[var(--ui-ink-3)]"
                                        >
                                            Plano
                                        </dt>
                                        <dd
                                            class="text-sm font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{ selectedPlan.name }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex items-center justify-between gap-4 px-4 py-3"
                                    >
                                        <dt
                                            class="text-sm text-[var(--ui-ink-3)]"
                                        >
                                            Emissão em produção
                                        </dt>
                                        <dd
                                            class="text-right numeric text-sm font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{
                                                monthlyDocumentLabel(
                                                    selectedPlan.monthly_document_limit,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex items-center justify-between gap-4 px-4 py-3"
                                    >
                                        <dt
                                            class="text-sm text-[var(--ui-ink-3)]"
                                        >
                                            Período
                                        </dt>
                                        <dd
                                            class="text-sm font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{
                                                freeDays > 0
                                                    ? `${daysLabel(freeDays)} grátis`
                                                    : selectedPlan.interval_label
                                            }}
                                        </dd>
                                    </div>
                                    <template v-if="appliedCoupon">
                                        <div
                                            class="flex items-center justify-between gap-4 px-4 py-3"
                                        >
                                            <dt
                                                class="text-sm text-[var(--ui-ink-3)]"
                                            >
                                                Preço do plano
                                            </dt>
                                            <dd
                                                class="numeric text-sm text-[var(--ui-ink-3)] line-through"
                                            >
                                                {{
                                                    formatMoney(
                                                        appliedCoupon.list_amount_minor,
                                                        selectedPlan.currency_code,
                                                    )
                                                }}
                                            </dd>
                                        </div>
                                        <div
                                            class="flex items-center justify-between gap-4 px-4 py-3"
                                        >
                                            <dt
                                                class="text-sm text-[var(--ui-ink-3)]"
                                            >
                                                {{
                                                    freeDays > 0
                                                        ? 'Tempo grátis'
                                                        : 'Desconto'
                                                }}
                                                <span
                                                    class="numeric text-xs text-[var(--ui-ink-2)]"
                                                    >{{
                                                        appliedCoupon.code
                                                    }}</span
                                                >
                                            </dt>
                                            <dd
                                                class="numeric text-sm font-semibold text-[var(--ui-positive)]"
                                            >
                                                −{{
                                                    formatMoney(
                                                        appliedCoupon.discount_minor,
                                                        selectedPlan.currency_code,
                                                    )
                                                }}
                                            </dd>
                                        </div>
                                    </template>
                                    <div
                                        class="flex items-center justify-between gap-4 px-4 py-3"
                                    >
                                        <dt
                                            class="text-sm text-[var(--ui-ink-3)]"
                                        >
                                            Total a pagar
                                        </dt>
                                        <dd
                                            class="numeric text-lg font-semibold text-[var(--ui-ink)]"
                                            aria-live="polite"
                                        >
                                            {{
                                                formatMoney(
                                                    amountDue,
                                                    selectedPlan.currency_code,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                </dl>

                                <div class="mt-4">
                                    <button
                                        v-if="!couponOpen && !appliedCoupon"
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-md text-sm font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                                        :disabled="checkoutForm.processing"
                                        @click="couponOpen = true"
                                    >
                                        <TicketPercent
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Tem um código de desconto?
                                    </button>

                                    <div
                                        v-else-if="appliedCoupon"
                                        class="flex items-center justify-between gap-3 rounded-lg bg-[var(--ui-wash)] px-3 py-2 text-sm"
                                        role="status"
                                    >
                                        <span
                                            class="inline-flex min-w-0 items-center gap-2 text-[var(--ui-ink-2)]"
                                        >
                                            <Check
                                                class="size-4 shrink-0 text-[var(--ui-positive)]"
                                                aria-hidden="true"
                                            />
                                            <span class="truncate"
                                                >Código
                                                <strong
                                                    class="numeric font-semibold text-[var(--ui-ink)]"
                                                    >{{
                                                        appliedCoupon.code
                                                    }}</strong
                                                >
                                                aplicado<template
                                                    v-if="
                                                        appliedCoupon.description
                                                    "
                                                >
                                                    ·
                                                    {{
                                                        appliedCoupon.description
                                                    }}</template
                                                ></span
                                            >
                                        </span>
                                        <AppButton
                                            variant="quiet"
                                            size="sm"
                                            :disabled="checkoutForm.processing"
                                            @click="removeCoupon"
                                        >
                                            Remover
                                        </AppButton>
                                    </div>

                                    <FormField
                                        v-else
                                        for="payment-coupon-code"
                                        label="Código de desconto"
                                        :error="couponError ?? undefined"
                                        error-id="payment-coupon-error"
                                    >
                                        <div class="flex gap-2">
                                            <input
                                                id="payment-coupon-code"
                                                v-model="couponText"
                                                type="text"
                                                maxlength="32"
                                                autocomplete="off"
                                                autocapitalize="characters"
                                                spellcheck="false"
                                                class="form-input min-w-0 flex-1 numeric uppercase"
                                                :disabled="
                                                    checkoutForm.processing ||
                                                    couponRequest.processing
                                                "
                                                :aria-invalid="
                                                    couponError
                                                        ? 'true'
                                                        : undefined
                                                "
                                                :aria-describedby="
                                                    couponError
                                                        ? 'payment-coupon-error'
                                                        : undefined
                                                "
                                                @keydown.enter.prevent="
                                                    applyCoupon
                                                "
                                            />
                                            <AppButton
                                                variant="outline"
                                                :disabled="
                                                    checkoutForm.processing ||
                                                    couponRequest.processing
                                                "
                                                @click="applyCoupon"
                                            >
                                                <LoaderCircle
                                                    v-if="
                                                        couponRequest.processing
                                                    "
                                                    class="size-4 animate-spin"
                                                    aria-hidden="true"
                                                />
                                                Aplicar
                                            </AppButton>
                                        </div>
                                    </FormField>
                                </div>

                                <WiPaySandboxPhone
                                    v-if="
                                        freeDays === 0 &&
                                        gateway.sandbox_scenarios.length
                                    "
                                    v-model="checkoutForm.customer_phone"
                                    class="mt-5"
                                    :scenarios="gateway.sandbox_scenarios"
                                    :disabled="checkoutForm.processing"
                                    :error="checkoutForm.errors.customer_phone"
                                />
                                <FormField
                                    v-else-if="freeDays === 0"
                                    class="mt-5"
                                    for="payment-customer-phone"
                                    label="Telemóvel do pagador"
                                    ><input
                                        id="payment-customer-phone"
                                        v-model="checkoutForm.customer_phone"
                                        type="tel"
                                        inputmode="numeric"
                                        autocomplete="tel-national"
                                        maxlength="9"
                                        pattern="9[0-9]{8}"
                                        required
                                        class="form-input numeric"
                                        placeholder="9xxxxxxxx"
                                        :disabled="checkoutForm.processing"
                                        :aria-invalid="
                                            Boolean(
                                                checkoutForm.errors
                                                    .customer_phone,
                                            )
                                        "
                                        aria-describedby="payment-phone-hint payment-phone-error"
                                        @keydown.enter="submitCheckout"
                                    />
                                    <p
                                        id="payment-phone-hint"
                                        class="mt-2 text-xs/5 text-[var(--ui-ink-3)]"
                                    >
                                        Indique os 9 dígitos, sem +244.
                                        <template
                                            v-if="
                                                gateway.environment ===
                                                'sandbox'
                                            "
                                        >
                                            No sandbox, use 900000000 para
                                            simular um pagamento
                                            aceite.</template
                                        >
                                    </p>
                                    <p
                                        v-if="
                                            checkoutForm.errors.customer_phone
                                        "
                                        id="payment-phone-error"
                                        class="mt-2 text-sm text-[var(--ui-critical)]"
                                        role="alert"
                                    >
                                        {{ checkoutForm.errors.customer_phone }}
                                    </p></FormField
                                >

                                <div
                                    v-if="freeDays > 0"
                                    class="mt-5 flex gap-3 rounded-xl bg-[var(--ui-wash)] p-3 text-xs/5 text-[var(--ui-ink-2)]"
                                >
                                    <Check
                                        class="mt-0.5 size-4 shrink-0 text-[var(--ui-positive)]"
                                        aria-hidden="true"
                                    />
                                    O plano fica activo já, sem pagamento,
                                    durante {{ daysLabel(freeDays) }}. Se já tem
                                    este plano activo, os dias somam-se ao
                                    período actual. Para continuar depois,
                                    renove aqui com a WiPay.
                                </div>
                                <div
                                    v-else
                                    class="mt-5 flex gap-3 notice notice-warning"
                                >
                                    <CircleAlert
                                        class="mt-0.5 size-4 shrink-0"
                                        aria-hidden="true"
                                    />
                                    Preparar o pedido não activa o plano. A
                                    activação ocorre apenas depois de o operador
                                    confirmar o pagamento exacto.
                                </div>

                                <p
                                    v-if="checkoutForm.errors.plan_public_id"
                                    class="mt-4 flex items-start gap-2 text-sm text-[var(--ui-critical)]"
                                >
                                    <CircleAlert
                                        class="mt-0.5 size-4 shrink-0"
                                        aria-hidden="true"
                                    />
                                    {{ checkoutForm.errors.plan_public_id }}
                                </p>

                                <div
                                    class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end"
                                >
                                    <AppButton
                                        variant="outline"
                                        :disabled="checkoutForm.processing"
                                        @click="closeCheckout"
                                        class="w-full sm:w-auto"
                                    >
                                        Cancelar
                                    </AppButton>
                                    <AppButton
                                        variant="gold"
                                        :disabled="checkoutForm.processing"
                                        @click="submitCheckout"
                                        class="w-full"
                                    >
                                        <LoaderCircle
                                            v-if="checkoutForm.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        <TicketPercent
                                            v-else-if="freeDays > 0"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        <Landmark
                                            v-else
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        {{
                                            freeDays > 0
                                                ? `Activar ${daysLabel(freeDays)} grátis`
                                                : 'Continuar para a WiPay'
                                        }}
                                    </AppButton>
                                </div>
                            </DialogPanel>
                        </TransitionChild>
                    </div>
                </div>
            </Dialog>
        </TransitionRoot>
    </AppLayout>
</template>
