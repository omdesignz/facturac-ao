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
    BadgeCheck,
    ArrowRight,
    CalendarRange,
    Banknote,
    CheckCircle2,
    CircleAlert,
    CreditCard,
    History,
    Landmark,
    LoaderCircle,
    LockKeyhole,
    PackageOpen,
    ReceiptText,
    RefreshCw,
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
import DocumentAllowance from '@/components/dashboard/DocumentAllowance.vue';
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
    assignedCoupons?: { code: string; days: number }[];
}>();

const page = usePage();
const usage = computed(() => page.props.subscriptionAccess?.document_usage);
const canOfferPacks = computed(
    () =>
        usage.value?.remaining === 0 &&
        props.documentPacks?.length > 0 &&
        !props.activePayment &&
        page.props.subscriptionAccess?.features.invoicing,
);
const selectedPlan = ref<SubscriptionPlan | null>(null);
const checkoutForm = useForm({
    plan_public_id: '',
    customer_phone: '',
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

function useAssignedCoupon(code: string) {
    couponOpen.value = true;
    couponText.value = code;
    void applyCoupon();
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
    () => props.canManage && mfaEnabled.value && props.activePayment === null,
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
    /** The plan row for the chosen period, or null when this package has none. */
    plan: PackagePlan | null;
    /** The plan row the workspace pays for today is this very one. */
    isCurrentPlan: boolean;
    /** The workspace pays for another period of this package. */
    isCurrentPackage: boolean;
}

const packageCards = computed<PackageCard[]>(() =>
    props.packages.map((offer) => {
        const plan =
            offer.plans.find(
                (candidate) => candidate.interval === activePeriod.value,
            ) ?? null;
        const currentId = props.subscription?.plan.public_id;

        return {
            offer,
            plan,
            isCurrentPlan: plan !== null && plan.public_id === currentId,
            isCurrentPackage: offer.plans.some(
                (candidate) => candidate.public_id === currentId,
            ),
        };
    }),
);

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
    couponOpen.value = !props.gateway.available;
}

function closeCheckout(): void {
    if (!checkoutForm.processing) {
        selectedPlan.value = null;
    }
}

function submitCheckout(): void {
    if (
        selectedPlan.value === null ||
        !canStartCheckout.value ||
        couponRequest.processing ||
        (!props.gateway.available && freeDays.value <= 0)
    ) {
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

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <AccountSettingsNav />
                <FlashBanner />
                <PageHeader eyebrow="Configuração" title="Plano e cobrança">
                    <template v-if="gateway.available" #actions>
                        <StatusBadge
                            :label="gateway.provider + ' · ' + gateway.method"
                            tone="neutral"
                        />
                    </template>
                </PageHeader>
                <section
                    v-if="
                        gateway.available && gateway.environment === 'sandbox'
                    "
                    class="rounded-2xl bg-amber-50 p-4 ring-1 ring-amber-600/15 dark:bg-amber-400/10 dark:ring-amber-400/20"
                    aria-labelledby="simulation-heading"
                >
                    <div class="flex gap-3">
                        <TriangleAlert
                            class="mt-0.5 size-5 shrink-0 text-amber-600 dark:text-amber-300"
                            aria-hidden="true"
                        />
                        <div>
                            <h2
                                id="simulation-heading"
                                class="text-sm font-semibold text-amber-900 dark:text-amber-100"
                            >
                                Ambiente de testes — sem movimento de dinheiro
                            </h2>
                            <p
                                class="mt-1 text-sm/6 text-amber-800/80 dark:text-amber-100/75"
                            >
                                Está no sandbox da WiPay. Use os números de
                                teste fornecidos pelo operador; não introduza
                                dados de pagamentos reais. Uma confirmação de
                                teste não activa uma assinatura em produção.
                            </p>
                        </div>
                    </div>
                </section>

                <section
                    v-if="!mfaEnabled && !canOfferPacks && canManage"
                    class="rounded-2xl bg-sky-50 p-4 ring-1 ring-sky-600/15 dark:bg-sky-400/10 dark:ring-sky-400/20"
                    aria-labelledby="mfa-heading"
                >
                    <div class="flex gap-3">
                        <LockKeyhole
                            class="mt-0.5 size-5 shrink-0 text-sky-600 dark:text-sky-300"
                            aria-hidden="true"
                        />
                        <div>
                            <h2
                                id="mfa-heading"
                                class="text-sm font-semibold text-sky-900 dark:text-sky-100"
                            >
                                Active a autenticação multifactor
                            </h2>
                            <p
                                class="mt-1 text-sm/6 text-sky-800/80 dark:text-sky-100/75"
                            >
                                Gerar ou confirmar uma cobrança altera o acesso
                                ao serviço e exige MFA.
                                <Link
                                    :href="security.url()"
                                    class="font-semibold underline underline-offset-2 hover:no-underline"
                                >
                                    Configurar segurança
                                </Link>
                            </p>
                        </div>
                    </div>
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
                        class="rounded-2xl surface p-6"
                        aria-labelledby="hosted-payment-heading"
                        aria-live="polite"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-3"
                        >
                            <h2
                                id="hosted-payment-heading"
                                class="text-base font-semibold text-zinc-950 dark:text-white"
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
                            class="mt-5 numeric text-3xl font-semibold text-zinc-950 dark:text-white"
                        >
                            {{
                                formatMoney(
                                    activePayment.amount_minor,
                                    activePayment.currency_code,
                                )
                            }}
                        </p>
                        <p
                            class="mt-2 text-sm text-zinc-500 dark:text-zinc-400"
                        >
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
                            class="mt-4 font-mono text-xs break-all text-zinc-500 dark:text-zinc-400"
                        >
                            {{ activePayment.public_id }}
                        </p>
                        <p
                            v-if="activePayment.retry_after_at"
                            class="mt-3 text-sm text-zinc-500 dark:text-zinc-400"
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
                        class="@container/subscription min-w-0 overflow-hidden rounded-2xl surface"
                        aria-labelledby="subscription-heading"
                    >
                        <div
                            class="flex flex-col gap-5 p-5 sm:p-6 @min-[38rem]/subscription:flex-row @min-[38rem]/subscription:items-center @min-[38rem]/subscription:justify-between"
                        >
                            <div class="flex min-w-0 items-center gap-4">
                                <span
                                    v-if="subscription"
                                    :class="[
                                        'grid size-12 shrink-0 place-items-center rounded-2xl',
                                        statusTone(subscription.status) ===
                                        'success'
                                            ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                                            : 'bg-[var(--ui-well)] text-[var(--ui-ink-2)]',
                                    ]"
                                >
                                    <BadgeCheck
                                        v-if="
                                            statusTone(subscription.status) ===
                                            'success'
                                        "
                                        class="size-6"
                                        aria-hidden="true"
                                    />
                                    <CreditCard
                                        v-else
                                        class="size-6"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-x-2.5 gap-y-1"
                                    >
                                        <h2
                                            id="subscription-heading"
                                            class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                        >
                                            Assinatura actual
                                        </h2>
                                        <StatusBadge
                                            v-if="subscription"
                                            :label="subscription.status_label"
                                            :tone="
                                                statusTone(subscription.status)
                                            "
                                        />
                                    </div>
                                    <p
                                        class="mt-1 text-[1.375rem] font-semibold tracking-[-0.03em] [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                                    >
                                        {{
                                            subscription?.plan.name ??
                                            'Sem assinatura activa'
                                        }}
                                    </p>
                                    <p
                                        v-if="subscription"
                                        class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)] tabular-nums"
                                    >
                                        {{
                                            formatMoney(
                                                subscription.plan.amount_minor,
                                                subscription.plan.currency_code,
                                            )
                                        }}
                                        · {{ subscription.plan.interval_label }}
                                    </p>
                                    <p
                                        v-else
                                        class="mt-1 text-[0.84375rem] text-[var(--ui-ink-2)]"
                                    >
                                        Escolha um plano para começar a
                                        facturar. Os documentos já emitidos
                                        ficam guardados.
                                    </p>
                                </div>
                            </div>
                            <dl
                                v-if="subscription"
                                class="flex shrink-0 flex-wrap gap-y-4 border-t border-[var(--ui-line)] pt-4 text-[0.8125rem] @min-[38rem]/subscription:border-t-0 @min-[38rem]/subscription:pt-0"
                            >
                                <div
                                    class="flex-1 pe-5 @min-[38rem]/subscription:flex-none @min-[38rem]/subscription:pe-8"
                                >
                                    <dt
                                        class="inline-flex items-center gap-1.5 whitespace-nowrap text-[var(--ui-ink-3)]"
                                    >
                                        <CalendarRange
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />Início
                                    </dt>
                                    <dd
                                        class="mt-1 font-semibold text-[var(--ui-ink)] tabular-nums"
                                    >
                                        {{
                                            formatDate(
                                                subscription.period_started_at,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div
                                    class="flex-1 border-s border-[var(--ui-line)] ps-5 @min-[38rem]/subscription:ps-8"
                                >
                                    <dt
                                        class="inline-flex items-center gap-1.5 whitespace-nowrap text-[var(--ui-ink-3)]"
                                    >
                                        <CalendarRange
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />Válida até
                                    </dt>
                                    <dd
                                        class="mt-1 font-semibold text-[var(--ui-ink)] tabular-nums"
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
                        <div
                            v-if="
                                !gateway.available ||
                                (canManage && assignedCoupons?.length)
                            "
                            class="flex items-start gap-3 border-t border-[var(--ui-line)] bg-[var(--ui-head)] px-5 py-3.5 text-[0.8125rem]/5 text-[var(--ui-ink-2)] sm:px-6"
                            role="status"
                        >
                            <TicketPercent
                                class="mt-0.5 size-4 shrink-0 text-[var(--ui-gold-ink)]"
                                aria-hidden="true"
                            />
                            <div>
                                <p
                                    v-if="!gateway.available"
                                    class="font-medium text-[var(--ui-ink)]"
                                >
                                    Pagamentos temporariamente indisponíveis
                                </p>
                                <p v-if="canManage && assignedCoupons?.length">
                                    <strong
                                        class="font-semibold text-[var(--ui-ink)]"
                                        >{{
                                            assignedCoupons.length === 1
                                                ? 'Tem um código de ' +
                                                  daysLabel(
                                                      assignedCoupons[0].days,
                                                  ) +
                                                  ' grátis.'
                                                : 'Tem ' +
                                                  assignedCoupons.length +
                                                  ' códigos de dias grátis.'
                                        }}</strong
                                    >
                                    Escolha um plano e reveja o código antes de
                                    confirmar. Não precisa de pagar.
                                </p>
                                <p v-else-if="canManage">
                                    Se tem um código de dias grátis, escolha um
                                    plano e aplique o código para activar a
                                    assinatura sem pagamento.
                                </p>
                            </div>
                        </div>
                    </aside>
                    <DocumentAllowance class="col-span-full" billing />
                    <DocumentPackCheckout
                        v-if="canOfferPacks"
                        :packs="documentPacks"
                        :can-manage="canManage"
                        :gateway-available="gateway.available"
                    />
                </div>
                <section aria-labelledby="plans-heading" class="pt-2">
                    <div
                        class="flex flex-wrap items-center justify-between gap-4"
                    >
                        <div>
                            <h2
                                id="plans-heading"
                                class="text-xl font-semibold tracking-[-0.025em] text-[var(--ui-ink)]"
                            >
                                {{
                                    subscription
                                        ? 'Mudar ou renovar'
                                        : 'Escolher plano'
                                }}
                            </h2>
                            <p
                                class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                            >
                                Preço total do período em kwanzas. O limite é
                                mensal e aplica-se à emissão fiscal em produção.
                            </p>
                            <p
                                v-if="checkoutBlockedReason"
                                class="mt-3 inline-flex items-center gap-1.5 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                            >
                                <LockKeyhole
                                    class="size-3.5"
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
                                    class="underline underline-offset-2 hover:text-[var(--ui-ink)]"
                                    >Activar</Link
                                >
                            </p>
                        </div>

                        <PeriodSwitch
                            v-if="packages.length && periods.length > 1"
                            :model-value="activePeriod"
                            :options="periods"
                            label="Período de pagamento"
                            compact
                            @update:model-value="choosePeriod"
                        />
                    </div>
                    <template v-if="packages.length > 0">
                        <p class="sr-only" role="status" aria-live="polite">
                            {{ periodAnnouncement }}
                        </p>

                        <div
                            class="mx-auto mt-5 grid max-w-7xl grid-cols-1 items-stretch gap-4 md:grid-cols-[repeat(auto-fit,minmax(15rem,1fr))]"
                        >
                            <article
                                v-for="card in packageCards"
                                :key="card.offer.public_id"
                                :aria-labelledby="`package-${card.offer.public_id}`"
                                :class="[
                                    'flex min-w-0 flex-col rounded-2xl bg-[var(--surface-raised)] p-5 text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)] xl:p-6',
                                    card.offer.is_featured &&
                                    !card.isCurrentPlan
                                        ? 'ring-[1.5px] ring-accent-400'
                                        : '',
                                ]"
                            >
                                <div
                                    class="flex min-h-7 flex-wrap items-center justify-between gap-2"
                                >
                                    <h3
                                        :id="`package-${card.offer.public_id}`"
                                        class="text-[1.0625rem] font-semibold tracking-[-0.02em] [overflow-wrap:anywhere]"
                                    >
                                        {{ card.offer.name }}
                                    </h3>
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
                                    <span
                                        v-else-if="card.offer.is_featured"
                                        class="rounded-md bg-[var(--ui-gold-wash)] px-2 py-1 text-xs font-[550] text-[var(--ui-gold-ink)]"
                                        >Recomendado</span
                                    >
                                </div>
                                <div
                                    :class="[
                                        'mt-4',
                                        card.plan && card.plan.months > 1
                                            ? 'md:min-h-[4.75rem]'
                                            : '',
                                    ]"
                                >
                                    <template v-if="card.plan">
                                        <p
                                            class="flex flex-wrap items-baseline gap-x-1.5"
                                        >
                                            <span
                                                class="text-[1.75rem] leading-9 font-semibold tracking-[-0.04em] [overflow-wrap:anywhere] tabular-nums"
                                                >{{
                                                    formatMinor(
                                                        card.plan.amount_minor,
                                                    )
                                                }}</span
                                            >
                                            <span
                                                class="text-sm font-medium text-[var(--ui-ink-2)]"
                                                >{{
                                                    currencyLabel(
                                                        card.plan.currency_code,
                                                    )
                                                }}</span
                                            ><span
                                                class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                                >{{
                                                    card.plan.period_label
                                                }}</span
                                            >
                                        </p>
                                        <p
                                            v-if="card.plan.months > 1"
                                            class="mt-1 flex flex-wrap items-center gap-x-1.5 text-xs/5 text-[var(--ui-ink-2)] tabular-nums"
                                        >
                                            <span
                                                >≈
                                                {{
                                                    formatMinorWhole(
                                                        card.plan
                                                            .monthly_equivalent_minor,
                                                    )
                                                }}
                                                {{
                                                    currencyLabel(
                                                        card.plan.currency_code,
                                                    )
                                                }}
                                                por mês</span
                                            >
                                            <span
                                                v-if="
                                                    card.plan
                                                        .saving_percentage !==
                                                    null
                                                "
                                                class="font-semibold text-[var(--ui-positive)]"
                                                >Poupa
                                                {{
                                                    card.plan.saving_percentage
                                                }}%</span
                                            >
                                        </p>
                                    </template>
                                    <p
                                        v-else
                                        :id="`package-${card.offer.public_id}-unavailable`"
                                        class="mt-2 text-sm/6 font-medium text-[var(--ui-ink-2)]"
                                    >
                                        Não disponível neste período
                                    </p>
                                </div>
                                <p
                                    class="mt-2 text-[0.84375rem]/5 [overflow-wrap:anywhere] text-[var(--ui-ink-2)] md:min-h-10"
                                >
                                    {{
                                        card.offer.summary ??
                                        'Facturação electrónica'
                                    }}
                                </p>
                                <p
                                    class="mt-3 text-[0.8125rem] font-semibold text-[var(--ui-ink)] tabular-nums"
                                >
                                    {{
                                        monthlyDocumentLabel(
                                            card.offer.monthly_document_limit,
                                        )
                                    }}
                                </p>
                                <button
                                    type="button"
                                    :aria-describedby="
                                        card.plan === null
                                            ? `package-${card.offer.public_id}-unavailable`
                                            : `package-${card.offer.public_id}`
                                    "
                                    :disabled="!canStartCheckout || !card.plan"
                                    :class="[
                                        buttonClass(
                                            card.offer.is_featured &&
                                                !card.isCurrentPlan
                                                ? 'ink'
                                                : 'outline',
                                            'lg',
                                        ),
                                        'mt-5 h-auto! min-h-10 w-full py-2 whitespace-normal!',
                                    ]"
                                    @click="chooseCardPlan(card)"
                                >
                                    {{ packageButtonLabel(card)
                                    }}<ArrowRight
                                        v-if="canStartCheckout && card.plan"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </button>
                                <p
                                    v-if="
                                        card.offer.trial_days > 0 &&
                                        subscription === null
                                    "
                                    class="mt-4 text-[0.8125rem]/5 font-medium text-[var(--ui-ink-2)]"
                                >
                                    {{
                                        card.offer.trial_days === 1
                                            ? '1 dia de experiência'
                                            : `${card.offer.trial_days} dias de experiência desde a criação do espaço`
                                    }}
                                </p>
                                <ul
                                    role="list"
                                    class="mt-5 space-y-3 border-t border-[var(--ui-line)] pt-5 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                >
                                    <li
                                        v-for="feature in card.offer.features"
                                        :key="feature"
                                        class="flex gap-2.5"
                                    >
                                        <CheckCircle2
                                            class="mt-0.5 size-4 shrink-0 text-[var(--ui-positive)]"
                                            aria-hidden="true"
                                        />
                                        <span
                                            class="min-w-0 [overflow-wrap:anywhere]"
                                            >{{ feature }}</span
                                        >
                                    </li>
                                </ul>
                            </article>
                        </div>
                    </template>

                    <div
                        v-else-if="plans.length > 0"
                        class="mx-auto mt-8 grid max-w-7xl grid-cols-1 items-stretch gap-5 lg:grid-cols-3"
                    >
                        <article
                            v-for="plan in plans"
                            :key="plan.public_id"
                            :class="[
                                isCurrentPlan(plan)
                                    ? 'ring-2 ring-[var(--ui-ink)]'
                                    : 'ring-1 ring-[var(--ui-line)]',
                                'relative flex rounded-xl bg-[var(--surface-raised)] p-7 text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)] sm:p-8',
                            ]"
                        >
                            <div class="flex w-full flex-col">
                                <div
                                    class="flex items-start justify-between gap-4"
                                >
                                    <h3
                                        :id="`plan-${plan.code}`"
                                        :class="[
                                            'text-brand-700 dark:text-brand-300',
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
                                            'text-zinc-500 dark:text-zinc-400',
                                            'text-sm',
                                        ]"
                                    >
                                        /
                                        {{ plan.interval_label.toLowerCase() }}
                                    </span>
                                </p>
                                <p
                                    :class="[
                                        'text-zinc-600 dark:text-zinc-300',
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
                                        'text-zinc-600 dark:text-zinc-300',
                                        'mt-7 flex-1 space-y-3 text-sm/6',
                                    ]"
                                >
                                    <li
                                        v-for="feature in plan.features"
                                        :key="feature"
                                        class="flex gap-x-3"
                                    >
                                        <CheckCircle2
                                            :class="[
                                                'text-emerald-600 dark:text-emerald-400',
                                                'mt-0.5 size-5 shrink-0',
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
                                        'mt-8 w-full',
                                    ]"
                                    @click="openCheckout(plan)"
                                >
                                    <CreditCard
                                        class="size-4"
                                        aria-hidden="true"
                                    />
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
                        class="mt-8 rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center dark:border-white/15 dark:bg-zinc-900"
                    >
                        <PackageOpen
                            class="mx-auto size-12 text-zinc-400 dark:text-zinc-500"
                            aria-hidden="true"
                        />
                        <h3
                            class="mt-3 text-sm font-semibold text-zinc-950 dark:text-white"
                        >
                            Ainda não existem planos publicados
                        </h3>
                        <p
                            class="mx-auto mt-1 max-w-lg text-sm/6 text-zinc-500 dark:text-zinc-400"
                        >
                            Estamos a fechar os preços. Assim que houver planos
                            disponíveis, aparecem aqui e pode subscrever sem
                            sair desta página.
                        </p>
                    </div>
                </section>

                <section
                    class="overflow-hidden rounded-2xl surface"
                    aria-labelledby="history-heading"
                >
                    <div
                        class="flex items-start gap-3 border-b border-zinc-200 px-5 py-5 sm:px-7 dark:border-white/10"
                    >
                        <span
                            class="grid size-9 shrink-0 place-items-center rounded-xl bg-zinc-100 text-zinc-600 dark:bg-white/5 dark:text-zinc-300"
                        >
                            <History class="size-5" aria-hidden="true" />
                        </span>
                        <div>
                            <h2
                                id="history-heading"
                                class="text-base font-semibold text-zinc-950 dark:text-white"
                            >
                                Histórico de cobranças
                            </h2>
                            <p
                                class="mt-1 text-sm/6 text-zinc-500 dark:text-zinc-400"
                            >
                                As vinte cobranças mais recentes.
                            </p>
                        </div>
                    </div>

                    <div v-if="charges.length > 0" class="flow-root">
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
                                        class="transition hover:bg-zinc-50/70 dark:hover:bg-white/[0.025]"
                                    >
                                        <td class="text-sm whitespace-nowrap">
                                            <p
                                                class="font-semibold text-zinc-950 dark:text-white"
                                            >
                                                {{ charge.plan_name }}
                                            </p>
                                            <p
                                                class="mt-0.5 font-mono text-[0.7rem] text-zinc-400"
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
                                                <span class="font-mono">{{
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
                                            class="text-sm whitespace-nowrap text-zinc-600 dark:text-zinc-300"
                                        >
                                            <span
                                                v-if="charge.reference"
                                                class="font-mono font-medium tracking-wide"
                                            >
                                                Registo antigo:
                                                {{ charge.reference.entity }}
                                                ·
                                                {{ charge.reference.reference }}
                                            </span>
                                            <span
                                                v-else-if="charge.payment"
                                                class="font-mono text-xs"
                                            >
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
                                            class="text-sm whitespace-nowrap text-zinc-500 dark:text-zinc-400"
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
                                            class="text-right text-sm font-semibold whitespace-nowrap text-zinc-950 dark:text-white"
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

                    <div v-else class="px-6 py-12 text-center">
                        <ReceiptText
                            class="mx-auto size-11 text-zinc-300 dark:text-zinc-600"
                            aria-hidden="true"
                        />
                        <h3
                            class="mt-3 text-sm font-semibold text-zinc-950 dark:text-white"
                        >
                            Sem cobranças
                        </h3>
                        <p
                            class="mt-1 text-sm text-zinc-500 dark:text-zinc-400"
                        >
                            O primeiro pagamento aparecerá aqui.
                        </p>
                    </div>
                </section>

                <section
                    class="grid gap-4 rounded-2xl border border-zinc-200 bg-zinc-50 p-5 sm:grid-cols-3 dark:border-white/10 dark:bg-white/[0.025]"
                    aria-label="Como protegemos o pagamento"
                >
                    <div class="flex gap-3">
                        <Banknote
                            class="mt-0.5 size-5 shrink-0 text-brand-700 dark:text-brand-300"
                            aria-hidden="true"
                        />
                        <div>
                            <p
                                class="text-sm font-semibold text-zinc-900 dark:text-white"
                            >
                                Valor exacto
                            </p>
                            <p
                                class="mt-1 text-xs/5 text-zinc-500 dark:text-zinc-400"
                            >
                                Só confirmamos o pagamento se o valor e a moeda
                                forem os da compra.
                            </p>
                        </div>
                    </div>
                    <div class="flex gap-3">
                        <RefreshCw
                            class="mt-0.5 size-5 shrink-0 text-brand-700 dark:text-brand-300"
                            aria-hidden="true"
                        />
                        <div>
                            <p
                                class="text-sm font-semibold text-zinc-900 dark:text-white"
                            >
                                Sem pagar duas vezes
                            </p>
                            <p
                                class="mt-1 text-xs/5 text-zinc-500 dark:text-zinc-400"
                            >
                                Clicar duas vezes ou repetir o pedido não cria
                                uma segunda cobrança.
                            </p>
                        </div>
                    </div>
                    <div class="flex gap-3">
                        <ShieldCheck
                            class="mt-0.5 size-5 shrink-0 text-brand-700 dark:text-brand-300"
                            aria-hidden="true"
                        />
                        <div>
                            <p
                                class="text-sm font-semibold text-zinc-900 dark:text-white"
                            >
                                Histórico guardado
                            </p>
                            <p
                                class="mt-1 text-xs/5 text-zinc-500 dark:text-zinc-400"
                            >
                                Os pedidos e as confirmações ficam guardados e
                                não são alterados.
                            </p>
                        </div>
                    </div>
                </section>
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
                                    class="absolute top-4 right-4 icon-button text-zinc-400 transition hover:bg-zinc-100 hover:text-zinc-700 focus-visible:outline-2 focus-visible:outline-brand-600 dark:hover:bg-white/5 dark:hover:text-white"
                                    aria-label="Fechar confirmação"
                                    @click="closeCheckout"
                                >
                                    <X class="size-5" aria-hidden="true" />
                                </button>

                                <div
                                    class="grid size-11 place-items-center rounded-xl bg-brand-50 text-brand-700 dark:bg-brand-400/10 dark:text-brand-300"
                                >
                                    <CreditCard
                                        class="size-5"
                                        aria-hidden="true"
                                    />
                                </div>
                                <DialogTitle
                                    as="h2"
                                    class="mt-5 pr-10 text-lg font-semibold text-zinc-950 dark:text-white"
                                >
                                    {{
                                        freeDays > 0
                                            ? 'Activar tempo grátis'
                                            : gateway.available
                                              ? 'Continuar para a WiPay'
                                              : 'Activar com código de desconto'
                                    }}
                                </DialogTitle>
                                <p
                                    class="mt-2 text-sm/6 text-zinc-500 dark:text-zinc-400"
                                >
                                    <template v-if="freeDays > 0"
                                        >Confirme antes de activar sem pagamento
                                        o plano</template
                                    ><template v-else-if="!gateway.available"
                                        >Aplique um código de dias grátis para o
                                        plano </template
                                    ><template v-else
                                        >Confirme os dados antes de criar uma
                                        instrução de pagamento para o
                                        plano</template
                                    >
                                    <strong
                                        class="font-semibold text-zinc-900 dark:text-white"
                                        >{{ selectedPlan?.name }}</strong
                                    >.
                                </p>

                                <dl
                                    v-if="selectedPlan"
                                    class="mt-6 divide-y divide-zinc-100 rounded-xl border border-zinc-200 dark:divide-white/5 dark:border-white/10"
                                >
                                    <div
                                        class="flex items-center justify-between gap-4 px-4 py-3"
                                    >
                                        <dt
                                            class="text-sm text-zinc-500 dark:text-zinc-400"
                                        >
                                            Plano
                                        </dt>
                                        <dd
                                            class="text-sm font-semibold text-zinc-900 dark:text-white"
                                        >
                                            {{ selectedPlan.name }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex items-center justify-between gap-4 px-4 py-3"
                                    >
                                        <dt
                                            class="text-sm text-zinc-500 dark:text-zinc-400"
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
                                            class="text-sm font-semibold text-zinc-900 dark:text-white"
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
                                                class="text-sm text-zinc-500 dark:text-zinc-400"
                                            >
                                                Preço do plano
                                            </dt>
                                            <dd
                                                class="numeric text-sm text-zinc-500 line-through dark:text-zinc-400"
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
                                                class="text-sm text-zinc-500 dark:text-zinc-400"
                                            >
                                                {{
                                                    freeDays > 0
                                                        ? 'Tempo grátis'
                                                        : 'Desconto'
                                                }}
                                                <span
                                                    class="font-mono text-xs text-zinc-700 dark:text-zinc-300"
                                                    >{{
                                                        appliedCoupon.code
                                                    }}</span
                                                >
                                            </dt>
                                            <dd
                                                class="numeric text-sm font-semibold text-emerald-700 dark:text-emerald-300"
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
                                            class="text-sm text-zinc-500 dark:text-zinc-400"
                                        >
                                            {{
                                                !gateway.available &&
                                                !appliedCoupon
                                                    ? 'Preço sem código'
                                                    : 'Total a pagar'
                                            }}
                                        </dt>
                                        <dd
                                            class="numeric text-lg font-semibold text-zinc-950 dark:text-white"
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

                                <div
                                    v-if="
                                        assignedCoupons?.length &&
                                        !appliedCoupon
                                    "
                                    class="mt-4 space-y-2"
                                >
                                    <p class="text-sm font-semibold">
                                        Disponível para a sua empresa
                                    </p>
                                    <AppButton
                                        v-for="coupon in assignedCoupons"
                                        :key="coupon.code"
                                        class="w-full"
                                        :disabled="
                                            couponRequest.processing ||
                                            checkoutForm.processing
                                        "
                                        @click="useAssignedCoupon(coupon.code)"
                                        >Aplicar {{ coupon.code }} ·
                                        {{ daysLabel(coupon.days) }}
                                        grátis</AppButton
                                    >
                                </div>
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
                                            <CheckCircle2
                                                class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                                aria-hidden="true"
                                            />
                                            <span class="truncate"
                                                >Código
                                                <strong
                                                    class="font-mono font-semibold text-[var(--ui-ink)]"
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
                                                class="form-input min-w-0 flex-1 font-mono uppercase"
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

                                <FormField
                                    v-if="gateway.available && freeDays === 0"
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
                                        class="mt-2 text-xs/5 text-zinc-500 dark:text-zinc-400"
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
                                        class="mt-2 text-sm text-rose-600 dark:text-rose-400"
                                        role="alert"
                                    >
                                        {{ checkoutForm.errors.customer_phone }}
                                    </p></FormField
                                >

                                <div
                                    v-if="freeDays > 0"
                                    class="mt-5 flex gap-3 rounded-xl bg-[var(--ui-wash)] p-3 text-xs/5 text-[var(--ui-ink-2)]"
                                >
                                    <CheckCircle2
                                        class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-hidden="true"
                                    />
                                    O plano fica activo já, sem pagamento,
                                    durante {{ daysLabel(freeDays) }}. Se já tem
                                    este plano activo, os dias somam-se ao
                                    período actual.
                                </div>
                                <div
                                    v-else-if="gateway.available"
                                    class="mt-5 flex gap-3 rounded-xl bg-amber-50 p-3 text-xs/5 text-amber-800 ring-1 ring-amber-600/15 dark:bg-amber-400/10 dark:text-amber-100 dark:ring-amber-400/20"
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
                                    class="mt-4 flex items-start gap-2 text-sm text-rose-600 dark:text-rose-400"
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
                                        :disabled="
                                            checkoutForm.processing ||
                                            (!gateway.available &&
                                                freeDays <= 0)
                                        "
                                        @click="submitCheckout"
                                        class="h-auto! min-h-10 w-full py-2 whitespace-normal! sm:w-auto"
                                    >
                                        <LoaderCircle
                                            v-if="checkoutForm.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        <TicketPercent
                                            v-else-if="
                                                freeDays > 0 ||
                                                !gateway.available
                                            "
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
                                                : gateway.available
                                                  ? 'Continuar para a WiPay'
                                                  : 'Activar com código'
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
