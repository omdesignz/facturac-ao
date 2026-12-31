<script setup lang="ts">
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import {
    ArrowRight,
    Check,
    ChevronDown,
    CircleAlert,
    CreditCard,
    LoaderCircle,
    LockKeyhole,
    PackageOpen,
    RefreshCw,
    ShieldCheck,
    TicketPercent,
    TriangleAlert,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import AccountSettingsNav from '@/components/AccountSettingsNav.vue';
import AppButton from '@/components/AppButton.vue';
import BillingHistory from '@/components/billing/BillingHistory.vue';
import CheckoutPassword from '@/components/billing/CheckoutPassword.vue';
import DocumentPackCheckout from '@/components/billing/DocumentPackCheckout.vue';
import EstablishmentCheckout from '@/components/billing/EstablishmentCheckout.vue';
import PeriodSwitch from '@/components/billing/PeriodSwitch.vue';
import PlanCheckout from '@/components/billing/PlanCheckout.vue';
import PlanMark from '@/components/billing/PlanMark.vue';
import DocumentAllowance from '@/components/dashboard/DocumentAllowance.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    billingDate,
    billingTone,
    daysLabel,
    canPayOnline,
    planHighlights,
} from '@/lib/billing';
import { buttonClass } from '@/lib/button';
import { useCheckoutIdentity } from '@/lib/checkout-identity';
import {
    formatMinor,
    formatMinorWhole,
    formatPrice,
    initialPeriod,
    monthlyDocumentLabel,
    periodOptions,
} from '@/lib/packages';
import type { DocumentPack } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { currencyLabel } from '@/lib/pos-ui';
import { resume } from '@/routes/billing/payments';
import { index as establishments } from '@/routes/establishments';
import { security } from '@/routes/settings';
import type {
    AssignedCoupon,
    SiteActivation,
    SiteBilling,
    SubscriptionPlan,
    PackagePlan,
    BillingPackage,
    Subscription,
    SubscriptionCharge,
    HostedPayment,
    Gateway,
} from '@/types/billing';

const props = defineProps<{
    plans: SubscriptionPlan[];
    siteBilling: SiteBilling;
    siteActivation: SiteActivation | null;
    siteNotice: string | null;
    packages: BillingPackage[];
    subscription: Subscription | null;
    activePayment: HostedPayment | null;
    documentPacks: DocumentPack[];
    charges: SubscriptionCharge[];
    gateway: Gateway;
    canManage: boolean;
    assignedCoupons?: AssignedCoupon[];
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

const resumeForm = useForm({});
const { required, verified, finish, options, review } = useCheckoutIdentity();
const checkingPayment = ref(false);
const paymentMessage = ref('');
const lastPaymentId = ref(props.activePayment?.public_id);
const paymentResult = computed(() => {
    if (props.activePayment || !lastPaymentId.value) {
        return null;
    }

    const charge = props.charges.find(
        (item) => item.payment?.public_id === lastPaymentId.value,
    );

    if (charge?.payment?.status === 'paid' && charge.status === 'paid') {
        return 'paid';
    }

    if (charge?.payment?.status === 'rejected' && charge.status === 'failed') {
        return 'rejected';
    }

    return null;
});
const access = computed(() => page.props.subscriptionAccess);
const isTrial = computed(() => access.value?.status === 'trial');
const hasCurrentPlan = computed(
    () =>
        !!props.subscription &&
        (access.value?.status ?? props.subscription.status) === 'active' &&
        props.subscription.status === 'active',
);
const inactivePlan = computed(
    () => !!props.subscription && !hasCurrentPlan.value && !isTrial.value,
);
const selectedLevel = ref(0);
let opener: HTMLElement | null = null;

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
        return props.activePayment.status === 'review'
            ? 'Aguarde a análise do pagamento antes de fazer outro pedido.'
            : 'Aguarde a conclusão do pagamento em curso antes de fazer outro pedido.';
    }

    if (!mfaEnabled.value) {
        return 'Para escolher um plano, active primeiro a verificação em dois passos.';
    }

    return null;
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
    baseName?: string;
    inherited: string[];
    highlights: string[];
}

const packageCards = computed<PackageCard[]>(() =>
    props.packages.map((offer, index) => {
        const plan =
            offer.plans.find(
                (candidate) => candidate.interval === activePeriod.value,
            ) ?? null;
        const currentId = hasCurrentPlan.value
            ? props.subscription?.plan.public_id
            : null;

        const previous = props.packages[index - 1];
        const comparison = previous?.plans.some(
            (candidate) => candidate.interval === activePeriod.value,
        )
            ? previous
            : null;

        return {
            baseName: comparison?.name,
            ...planHighlights(offer.features, comparison?.features),
            offer,
            plan,
            isCurrentPlan: plan !== null && plan.public_id === currentId,
            isCurrentPackage: offer.plans.some(
                (candidate) => candidate.public_id === currentId,
            ),
        };
    }),
);

const commonTrial = computed(() => {
    const days = props.packages[0]?.trial_days;

    return days && props.packages.every((offer) => offer.trial_days === days)
        ? days
        : 0;
});
const currentOffer = computed(() => {
    if (!hasCurrentPlan.value || !props.subscription) {
        return null;
    }

    const id = props.subscription.plan.public_id;
    const catalogue = props.packages.length
        ? props.packages.map((offer) => offer.plans)
        : props.plans.map((plan) => [plan]);

    for (const [level, plans] of catalogue.entries()) {
        const plan = plans.find((candidate) => candidate.public_id === id);

        if (plan) {
            return { level, plan };
        }
    }

    return null;
});

function codeOnly(plan: SubscriptionPlan): boolean {
    return !canPayOnline(props.gateway, plan);
}

function canChoose(plan: SubscriptionPlan | null): boolean {
    if (!canStartCheckout.value || !plan) {
        return false;
    }

    return !codeOnly(plan) || !hasCurrentPlan.value || isCurrentPlan(plan);
}

function planActionLabel(
    plan: SubscriptionPlan | null,
    samePackage = false,
): string {
    if (!plan) {
        return 'Indisponível';
    }

    const samePlan = isCurrentPlan(plan);

    if (canStartCheckout.value && codeOnly(plan) && hasCurrentPlan.value) {
        return samePlan ? 'Usar código' : 'Pagamento indisponível';
    }

    if (samePlan) {
        return 'Renovar este plano';
    }

    return samePackage ? 'Mudar para este período' : 'Escolher plano';
}

function chooseCardPlan(
    card: PackageCard,
    level: number,
    event: MouseEvent,
): void {
    if (card.plan !== null) {
        openCheckout(card.plan, level, event);
    }
}

const paymentProps = [
    'activePayment',
    'siteBilling',
    'siteActivation',
    'siteNotice',
    'plans',
    'packages',
    'subscription',
    'subscriptionAccess',
    'documentPacks',
    'charges',
];
const { start: startPaymentPolling, stop: stopPaymentPolling } = usePoll(
    5000,
    { only: paymentProps },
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

watch(
    () => props.activePayment?.public_id,
    (id) => {
        if (id) {
            lastPaymentId.value = id;
        }

        required.value = false;
        verified.value = false;
        paymentMessage.value = '';
    },
);

function toggleResume(event: Event): void {
    if (
        event.currentTarget instanceof HTMLDetailsElement &&
        !event.currentTarget.open
    ) {
        required.value = false;
        verified.value = false;
    }
}

function checkPayment(): void {
    if (
        !props.activePayment ||
        checkingPayment.value ||
        resumeForm.processing
    ) {
        return;
    }

    checkingPayment.value = true;
    paymentMessage.value = '';
    const failed = () => {
        paymentMessage.value =
            'Não foi possível consultar o estado. Volte a verificar dentro de alguns instantes.';
    };

    router.reload({
        only: paymentProps,
        onSuccess: () => {
            const time = new Intl.DateTimeFormat('pt-AO', {
                timeZone: 'Africa/Luanda',
                timeStyle: 'medium',
            }).format(new Date());
            paymentMessage.value = `Estado no Facturac consultado às ${time} (Luanda).`;
        },
        onError: failed,
        onNetworkError: failed,
        onHttpException: failed,
        onFinish: () => {
            checkingPayment.value = false;
        },
    });
}

function resumePayment(): void {
    if (
        required.value ||
        checkingPayment.value ||
        props.activePayment === null ||
        !props.activePayment.can_resume ||
        !mfaEnabled.value ||
        !props.canManage ||
        resumeForm.processing
    ) {
        return;
    }

    resumeForm.post(resume.url(props.activePayment.public_id), options);
}

function isCurrentPlan(plan: SubscriptionPlan): boolean {
    return (
        hasCurrentPlan.value &&
        props.subscription?.plan.public_id === plan.public_id
    );
}
function openCheckout(
    plan: SubscriptionPlan,
    level: number,
    event: MouseEvent,
): void {
    if (!canChoose(plan)) {
        return;
    }

    opener = event.currentTarget as HTMLElement;
    selectedLevel.value = level;
    selectedPlan.value = plan;
}

async function closeCheckout(): Promise<void> {
    selectedPlan.value = null;
    const trigger = opener;
    opener = null;
    await nextTick();

    if (trigger?.isConnected) {
        trigger.focus({ preventScroll: true });
    }
}

const currentTitle = computed(() => {
    if (isTrial.value) {
        return 'Período de experiência';
    }

    return props.subscription?.plan.name ?? 'Sem assinatura activa';
});
const displayCoupon = computed(() =>
    canStartCheckout.value && props.assignedCoupons?.length
        ? props.assignedCoupons[0]
        : null,
);
</script>

<template>
    <AppLayout>
        <Head title="Plano e cobrança" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="billing page-shell">
                <AccountSettingsNav />
                <FlashBanner />
                <PageHeader title="Plano e cobrança" class="billing-heading">
                    <template v-if="gateway.available" #actions>
                        <span class="gateway"
                            ><CreditCard class="size-4" aria-hidden="true" />{{
                                gateway.provider
                            }}
                            · {{ gateway.method }}</span
                        >
                    </template>
                </PageHeader>

                <div
                    v-if="
                        gateway.available && gateway.environment === 'sandbox'
                    "
                    class="notice warning"
                    role="note"
                >
                    <TriangleAlert class="notice-icon" aria-hidden="true" />
                    <p>
                        <strong class="block"
                            >Ambiente de testes da WiPay</strong
                        >Use apenas números de teste. Não há movimento de
                        dinheiro e o pagamento não activa uma assinatura em
                        produção.
                    </p>
                </div>

                <EstablishmentCheckout
                    v-if="siteActivation && canManage && !activePayment"
                    :key="siteActivation.establishment_public_id"
                    :offer="siteActivation"
                    :gateway-available="gateway.available"
                />
                <div v-if="siteNotice" class="notice" role="status">
                    <p>
                        {{ siteNotice }}
                        <Link
                            :href="establishments.url()"
                            class="rounded font-semibold underline underline-offset-2 focus-ring"
                            >Ver estabelecimentos</Link
                        >
                    </p>
                </div>
                <section
                    v-if="activePayment"
                    :key="activePayment.public_id"
                    class="live-payment"
                    aria-labelledby="payment-title"
                >
                    <div class="grow">
                        <div
                            class="flex flex-wrap items-center gap-2"
                            aria-live="polite"
                        >
                            <h2 id="payment-title">
                                {{
                                    activePayment.establishment_name
                                        ? 'Activação de ' +
                                          activePayment.establishment_name
                                        : activePayment.extra_documents
                                          ? plural(
                                                activePayment.extra_documents,
                                                'documento extra',
                                                'documentos extra',
                                            )
                                          : 'Pagamento WiPay'
                                }}
                            </h2>
                            <StatusBadge
                                :label="activePayment.status_label"
                                :tone="billingTone(activePayment.status)"
                            />
                        </div>
                        <p v-if="activePayment.status === 'review'">
                            Ainda não foi possível confirmar o resultado. Não
                            repita o pagamento. Contacte o apoio e indique o
                            identificador abaixo.
                        </p>
                        <p v-else-if="activePayment.status === 'paid'">
                            Pagamento confirmado. Estamos a actualizar
                            {{
                                activePayment.establishment_name
                                    ? 'o estabelecimento'
                                    : activePayment.extra_documents
                                      ? 'o limite de documentos'
                                      : 'a assinatura'
                            }}.
                        </p>
                        <p v-else-if="activePayment.status === 'rejected'">
                            O operador comunicou uma recusa. Se houve débito,
                            não volte a pagar. Contacte o apoio com a referência
                            abaixo.
                        </p>
                        <p v-else-if="activePayment.status === 'created'">
                            O pagamento ainda não foi iniciado. Pode tentar
                            novamente com o mesmo identificador.
                        </p>
                        <p v-else>
                            Aguardamos a confirmação da WiPay. O estado é
                            actualizado automaticamente.
                        </p>
                        <p
                            v-if="activePayment.status === 'pending'"
                            class="debit-advice"
                        >
                            <strong
                                >Já confirmou no banco ou houve débito?</strong
                            >
                            Não volte a pagar, mesmo que a WiPay mostre
                            «Rejeitado». Se a dúvida persistir, indique ao apoio
                            a referência abaixo.
                        </p>
                        <p class="payment-id">
                            Referência
                            <span class="font-mono wrap-anywhere select-all">{{
                                activePayment.public_id
                            }}</span>
                        </p>
                        <p
                            v-if="
                                activePayment.status === 'created' &&
                                activePayment.retry_after_at
                            "
                        >
                            Tente novamente após
                            {{
                                billingDate(activePayment.retry_after_at, true)
                            }}.
                        </p>
                    </div>
                    <div
                        ref="review"
                        tabindex="-1"
                        class="grid min-w-0 gap-2 sm:justify-items-end"
                    >
                        <div class="flex flex-wrap items-center gap-3">
                            <strong class="text-xl tabular-nums">{{
                                formatPrice(
                                    activePayment.amount_minor,
                                    currencyLabel(activePayment.currency_code),
                                )
                            }}</strong>
                            <AppButton
                                variant="outline"
                                :disabled="
                                    checkingPayment || resumeForm.processing
                                "
                                @click="checkPayment"
                            >
                                <RefreshCw
                                    class="size-4"
                                    :class="{
                                        'motion-safe:animate-spin':
                                            checkingPayment,
                                    }"
                                    aria-hidden="true"
                                />
                                {{
                                    checkingPayment
                                        ? 'A verificar…'
                                        : 'Verificar estado'
                                }}
                            </AppButton>
                        </div>
                        <span class="text-xs" role="status">{{
                            paymentMessage
                        }}</span>
                        <details
                            v-if="activePayment.can_resume && canManage"
                            class="resume-payment"
                            :open="activePayment.status === 'created'"
                            @toggle="toggleResume"
                        >
                            <summary class="focus-ring">
                                Ainda não pagou?
                            </summary>
                            <CheckoutPassword
                                v-if="required"
                                class="mt-3 max-w-xs text-start"
                                @finish="finish"
                            />
                            <div v-else class="mt-2 grid max-w-xs gap-2">
                                <span v-if="verified" role="status"
                                    >Identidade confirmada. Reveja o pedido
                                    antes de continuar.</span
                                >
                                <span
                                    >Continue apenas se ainda não autorizou o
                                    pagamento e não houve débito.</span
                                >
                                <AppButton
                                    variant="outline"
                                    :disabled="
                                        resumeForm.processing ||
                                        checkingPayment ||
                                        !mfaEnabled
                                    "
                                    @click="resumePayment"
                                >
                                    <LoaderCircle
                                        v-if="resumeForm.processing"
                                        class="size-4 animate-spin"
                                        aria-hidden="true"
                                    />
                                    {{
                                        activePayment.status === 'created'
                                            ? 'Tentar novamente'
                                            : 'Continuar na WiPay'
                                    }}
                                    <ArrowRight
                                        v-if="!resumeForm.processing"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </AppButton>
                            </div>
                        </details>
                    </div>
                </section>
                <div
                    v-else-if="paymentResult"
                    role="status"
                    class="notice"
                    :class="{ warning: paymentResult === 'rejected' }"
                >
                    <Check
                        v-if="paymentResult === 'paid'"
                        class="notice-icon"
                        aria-hidden="true"
                    />
                    <CircleAlert
                        v-else
                        class="notice-icon"
                        aria-hidden="true"
                    />
                    <div class="min-w-0">
                        <strong>{{
                            paymentResult === 'paid'
                                ? 'Pagamento confirmado'
                                : 'Pagamento recusado pela WiPay'
                        }}</strong>
                        <p v-if="paymentResult === 'paid'">
                            Consulte os detalhes no histórico de cobranças.
                        </p>
                        <p v-else>
                            Se houve débito, não volte a pagar. Contacte o apoio
                            com esta referência.
                        </p>
                        <span
                            class="font-mono text-xs wrap-anywhere select-all"
                            >{{ lastPaymentId }}</span
                        >
                    </div>
                </div>

                <section
                    v-if="!siteActivation"
                    aria-labelledby="subscription-heading"
                    class="membership"
                >
                    <div>
                        <div
                            class="inline-flex flex-wrap items-center gap-x-3 gap-y-1"
                        >
                            <h2 id="subscription-heading" class="small-label">
                                {{
                                    inactivePlan
                                        ? 'Última assinatura'
                                        : 'Assinatura actual'
                                }}
                            </h2>
                            <StatusBadge
                                v-if="subscription && !isTrial"
                                :label="subscription.status_label"
                                :tone="billingTone(subscription.status)"
                            />
                        </div>
                        <p class="membership-name">
                            {{ currentTitle
                            }}<span
                                v-if="hasCurrentPlan && subscription"
                                class="period-label"
                            >
                                · {{ subscription.plan.interval_label }}</span
                            >
                        </p>
                        <p
                            v-if="
                                commonTrial && subscription === null && isTrial
                            "
                            class="supporting"
                        >
                            {{ daysLabel(commonTrial) }} desde a criação do
                            espaço
                        </p>
                    </div>
                    <div v-if="isTrial && access?.trial_ends_at">
                        <p class="small-label">Experimente até</p>
                        <time
                            class="membership-dates"
                            :datetime="access.trial_ends_at"
                            >{{ billingDate(access.trial_ends_at) }}</time
                        >
                    </div>
                    <div v-else-if="subscription">
                        <p class="small-label">
                            {{
                                inactivePlan
                                    ? 'Último período'
                                    : 'Período de acesso'
                            }}
                        </p>
                        <p class="membership-dates">
                            <template v-if="subscription.period_started_at">
                                <time
                                    :datetime="subscription.period_started_at"
                                    >{{
                                        billingDate(
                                            subscription.period_started_at,
                                        )
                                    }}</time
                                >
                                <span
                                    v-if="subscription.period_ends_at"
                                    class="date-until"
                                    >a</span
                                >
                            </template>
                            <template v-else-if="subscription.period_ends_at"
                                >Até
                            </template>
                            <time
                                v-if="subscription.period_ends_at"
                                :datetime="subscription.period_ends_at"
                                >{{
                                    billingDate(subscription.period_ends_at)
                                }}</time
                            >
                            <template
                                v-if="
                                    !subscription.period_started_at &&
                                    !subscription.period_ends_at
                                "
                                >Sem datas confirmadas</template
                            >
                        </p>
                        <p
                            v-if="
                                subscription.cancel_at_period_end &&
                                hasCurrentPlan
                            "
                            class="small-label"
                        >
                            Cancelamento no fim do período
                        </p>
                    </div>
                    <DocumentAllowance
                        v-if="usage && (isTrial || hasCurrentPlan)"
                        billing
                    />
                    <p
                        v-else-if="
                            !isTrial && !hasCurrentPlan && !activePayment
                        "
                        class="supporting"
                    >
                        Escolha um plano para facturar. Pode continuar a
                        consultar os documentos e a exportar o SAF-T.
                    </p>
                </section>
                <DocumentPackCheckout
                    v-if="!siteActivation && canOfferPacks"
                    :key="page.props.currentWorkspace?.public_id"
                    :packs="documentPacks"
                    :can-manage="canManage"
                    :gateway-available="gateway.available"
                />
                <div
                    v-if="
                        !siteActivation &&
                        !activePayment &&
                        (displayCoupon || !gateway.available)
                    "
                    class="notice"
                    id="payment-options"
                    role="status"
                >
                    <TicketPercent
                        v-if="displayCoupon || canManage"
                        class="notice-icon"
                        aria-hidden="true"
                    />
                    <CircleAlert
                        v-else
                        class="notice-icon"
                        aria-hidden="true"
                    />
                    <div>
                        <p v-if="displayCoupon">
                            <strong>{{
                                assignedCoupons?.length === 1
                                    ? 'Tem um código de ' +
                                      daysLabel(displayCoupon.days) +
                                      ' grátis.'
                                    : 'Tem ' +
                                      assignedCoupons?.length +
                                      ' códigos de dias grátis.'
                            }}</strong>
                            {{
                                hasCurrentPlan
                                    ? 'Reveja o código no plano actual antes de confirmar.'
                                    : 'Escolha um plano e reveja o código antes de confirmar.'
                            }}
                        </p>
                        <p v-if="!gateway.available">
                            <strong v-if="!displayCoupon"
                                >Pagamentos temporariamente
                                indisponíveis.</strong
                            ><span v-else
                                >Pagamentos temporariamente indisponíveis.</span
                            >
                            <template
                                v-if="
                                    canManage && hasCurrentPlan && currentOffer
                                "
                            >
                                Só pode prolongar o plano actual com um código
                                de dias grátis.</template
                            >
                            <template v-else-if="canManage && hasCurrentPlan">
                                O plano actual já não está à venda. Contacte o
                                apoio para o prolongar.</template
                            >
                            <template v-else-if="canManage && !displayCoupon">
                                Se tem um código de dias grátis, escolha o plano
                                e aplique o código.</template
                            >
                        </p>
                    </div>
                    <button
                        v-if="canStartCheckout && currentOffer"
                        type="button"
                        class="quick-renew focus-ring"
                        @click="
                            openCheckout(
                                currentOffer.plan,
                                currentOffer.level,
                                $event,
                            )
                        "
                    >
                        Usar código
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </button>
                </div>

                <section
                    v-if="!siteActivation"
                    class="offers"
                    aria-labelledby="plans-heading"
                >
                    <header class="plans-top">
                        <div>
                            <h2 id="plans-heading">
                                {{
                                    hasCurrentPlan
                                        ? gateway.available
                                            ? 'Mudar ou renovar'
                                            : 'Comparar planos'
                                        : 'Escolher plano'
                                }}
                            </h2>
                            <p class="supporting">
                                <template v-if="siteBilling.active > 1">
                                    Total para
                                    {{
                                        plural(
                                            siteBilling.active,
                                            'estabelecimento activo',
                                            'estabelecimentos activos',
                                        )
                                    }}. A empresa partilha o limite mensal.
                                </template>
                                <template v-else>
                                    Preço por estabelecimento activo. O período
                                    experimental e os dias grátis incluem um
                                    local.
                                </template>
                                <Link
                                    :href="establishments.url()"
                                    class="rounded font-medium text-[var(--ui-ink)] underline underline-offset-4 focus-ring"
                                >
                                    Ver locais
                                </Link>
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
                    </header>
                    <div
                        v-if="checkoutBlockedReason"
                        class="notice"
                        id="checkout-conditions"
                    >
                        <LockKeyhole class="notice-icon" aria-hidden="true" />
                        <p>
                            {{ checkoutBlockedReason }}
                            <Link
                                v-if="canManage && !mfaEnabled"
                                :href="security.url()"
                                class="rounded font-semibold text-[var(--ui-ink)] underline underline-offset-2 focus-ring"
                                >Configurar segurança</Link
                            >
                        </p>
                    </div>
                    <template v-if="packages.length">
                        <p role="status" class="sr-only">
                            {{ periodAnnouncement }}
                        </p>
                        <div
                            class="price-grid md:grid-cols-[repeat(auto-fit,minmax(15rem,1fr))]"
                        >
                            <article
                                v-for="(card, index) in packageCards"
                                :key="card.offer.public_id"
                                :aria-labelledby="`package-${card.offer.public_id}`"
                                class="offer"
                                :class="{
                                    current: card.isCurrentPlan,
                                    featured:
                                        card.offer.is_featured &&
                                        !card.isCurrentPackage,
                                }"
                            >
                                <div class="offer-heading">
                                    <PlanMark :level="index" class="shop" />
                                    <StatusBadge
                                        v-if="card.isCurrentPlan"
                                        label="Plano actual"
                                        tone="success"
                                    />
                                    <span
                                        v-else-if="card.isCurrentPackage"
                                        class="recommended"
                                        >O seu pacote</span
                                    >
                                    <span
                                        v-else-if="card.offer.is_featured"
                                        class="recommended"
                                        >Recomendado</span
                                    >
                                </div>
                                <div>
                                    <h3 :id="`package-${card.offer.public_id}`">
                                        {{ card.offer.name }}
                                    </h3>
                                    <p class="supporting">
                                        {{
                                            card.offer.summary ??
                                            'Facturação electrónica'
                                        }}
                                    </p>
                                </div>
                                <div class="price">
                                    <template v-if="card.plan">
                                        <p class="amount">
                                            <span
                                                >{{
                                                    formatMinor(
                                                        card.plan.amount_minor,
                                                    )
                                                }}
                                                <span class="currency">{{
                                                    currencyLabel(
                                                        card.plan.currency_code,
                                                    )
                                                }}</span></span
                                            >
                                            <span class="term">{{
                                                card.plan.period_label
                                            }}</span>
                                        </p>
                                        <p
                                            v-if="
                                                card.plan.establishment_count >
                                                1
                                            "
                                            class="supporting tabular-nums"
                                        >
                                            {{ card.plan.establishment_count }}
                                            ×
                                            {{
                                                formatPrice(
                                                    card.plan.unit_amount_minor,
                                                    currencyLabel(
                                                        card.plan.currency_code,
                                                    ),
                                                )
                                            }}
                                        </p>
                                        <div
                                            v-if="card.plan.months > 1"
                                            class="equivalent"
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
                                                class="saving"
                                                v-if="
                                                    card.plan.saving_percentage
                                                "
                                                >Poupa
                                                {{
                                                    card.plan.saving_percentage
                                                }}%</span
                                            >
                                        </div>
                                    </template>
                                    <p
                                        v-else
                                        :id="`package-${card.offer.public_id}-unavailable`"
                                        class="supporting"
                                    >
                                        Não disponível neste período
                                    </p>
                                </div>
                                <p class="limit">
                                    {{
                                        monthlyDocumentLabel(
                                            card.plan
                                                ? card.plan
                                                      .monthly_document_limit
                                                : card.offer
                                                      .monthly_document_limit,
                                        )
                                    }}
                                </p>
                                <div>
                                    <button
                                        type="button"
                                        :aria-describedby="
                                            !card.plan
                                                ? `package-${card.offer.public_id}-unavailable`
                                                : checkoutBlockedReason
                                                  ? 'checkout-conditions'
                                                  : !canChoose(card.plan) &&
                                                      !gateway.available
                                                    ? 'payment-options'
                                                    : undefined
                                        "
                                        :disabled="!canChoose(card.plan)"
                                        :class="[
                                            buttonClass(
                                                canChoose(card.plan) &&
                                                    (hasCurrentPlan
                                                        ? card.isCurrentPlan
                                                        : card.offer
                                                              .is_featured)
                                                    ? 'ink'
                                                    : 'outline',
                                                'lg',
                                            ),
                                            'choose',
                                        ]"
                                        @click="
                                            chooseCardPlan(card, index, $event)
                                        "
                                    >
                                        {{
                                            planActionLabel(
                                                card.plan,
                                                card.isCurrentPackage,
                                            )
                                        }}<span class="sr-only">
                                            · {{ card.offer.name }}</span
                                        >
                                        <ArrowRight
                                            v-if="canChoose(card.plan)"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                    <p
                                        v-if="
                                            card.offer.trial_days > 0 &&
                                            subscription === null &&
                                            isTrial &&
                                            !commonTrial
                                        "
                                        class="trial"
                                    >
                                        {{ daysLabel(card.offer.trial_days) }}
                                        de experiência desde a criação do espaço
                                    </p>
                                </div>
                                <ul role="list" class="features">
                                    <li v-if="card.inherited.length">
                                        <details class="included">
                                            <summary class="focus-ring">
                                                Funcionalidades do
                                                {{ card.baseName }}
                                                <ChevronDown
                                                    aria-hidden="true"
                                                />
                                            </summary>
                                            <ul role="list">
                                                <li
                                                    v-for="feature in card.inherited"
                                                    :key="feature"
                                                >
                                                    <Check
                                                        aria-hidden="true"
                                                    /><span>{{ feature }}</span>
                                                </li>
                                            </ul>
                                        </details>
                                    </li>
                                    <li
                                        v-for="feature in card.highlights"
                                        :key="feature"
                                    >
                                        <Check aria-hidden="true" /><span>{{
                                            feature
                                        }}</span>
                                    </li>
                                </ul>
                            </article>
                        </div>
                    </template>

                    <div
                        v-else-if="plans.length"
                        class="price-grid md:grid-cols-[repeat(auto-fit,minmax(15rem,1fr))]"
                    >
                        <article
                            v-for="(plan, index) in plans"
                            :key="plan.public_id"
                            class="offer"
                            :aria-labelledby="`plan-${plan.public_id}`"
                        >
                            <div class="offer-heading">
                                <PlanMark :level="index" class="shop" />
                                <StatusBadge
                                    v-if="isCurrentPlan(plan)"
                                    label="Plano actual"
                                    tone="success"
                                />
                            </div>
                            <div>
                                <h3 :id="`plan-${plan.public_id}`">
                                    {{ plan.name }}
                                </h3>
                                <p v-if="plan.summary" class="supporting">
                                    {{ plan.summary }}
                                </p>
                            </div>
                            <div class="price">
                                <p class="amount">
                                    <span
                                        >{{ formatMinor(plan.amount_minor) }}
                                        <span class="currency">{{
                                            currencyLabel(plan.currency_code)
                                        }}</span></span
                                    ><span class="term">{{
                                        plan.interval_label
                                    }}</span>
                                </p>
                                <p
                                    v-if="plan.establishment_count > 1"
                                    class="supporting tabular-nums"
                                >
                                    {{ plan.establishment_count }} ×
                                    {{
                                        formatPrice(
                                            plan.unit_amount_minor,
                                            currencyLabel(plan.currency_code),
                                        )
                                    }}
                                </p>
                            </div>
                            <p class="limit">
                                {{
                                    monthlyDocumentLabel(
                                        plan.monthly_document_limit,
                                    )
                                }}
                            </p>
                            <button
                                type="button"
                                :disabled="!canChoose(plan)"
                                :aria-describedby="
                                    checkoutBlockedReason
                                        ? 'checkout-conditions'
                                        : undefined
                                "
                                :class="[
                                    buttonClass(
                                        isCurrentPlan(plan) ? 'outline' : 'ink',
                                        'lg',
                                    ),
                                    'choose',
                                ]"
                                @click="openCheckout(plan, index, $event)"
                            >
                                {{ planActionLabel(plan)
                                }}<span class="sr-only">
                                    · {{ plan.name }}</span
                                >
                            </button>
                            <ul role="list" class="features">
                                <li
                                    v-for="feature in plan.features"
                                    :key="feature"
                                >
                                    <Check aria-hidden="true" /><span>{{
                                        feature
                                    }}</span>
                                </li>
                            </ul>
                        </article>
                    </div>
                    <EmptyState
                        v-else
                        :icon="PackageOpen"
                        heading="h3"
                        title="Ainda não existem planos publicados"
                        description="Consulte esta página mais tarde para ver os preços e escolher um plano."
                    />
                </section>
                <BillingHistory v-if="!siteActivation" :charges="charges" />
                <details class="safety">
                    <summary class="focus-ring">
                        <ShieldCheck class="size-4" aria-hidden="true" />
                        Como protegemos o pagamento
                        <ChevronDown
                            class="ms-auto size-4"
                            aria-hidden="true"
                        />
                    </summary>
                    <p>
                        O Facturac verifica a confirmação assinada da WiPay, o
                        valor, a moeda e a referência. Se já autorizou o
                        pagamento, consulte o estado e o histórico antes de
                        qualquer novo pedido.
                    </p>
                </details>
            </div>
        </div>
        <PlanCheckout
            v-if="selectedPlan && canStartCheckout"
            :key="
                [
                    page.props.currentWorkspace?.public_id,
                    selectedPlan.public_id,
                ].join('-')
            "
            :plan="selectedPlan"
            :level="selectedLevel"
            :gateway="gateway"
            :assigned-coupons="assignedCoupons ?? []"
            :active-plan="
                hasCurrentPlan && subscription ? subscription.plan : null
            "
            @close="closeCheckout"
        />
    </AppLayout>
</template>

<style scoped>
.billing {
    container: billing / inline-size;
    color: var(--ui-ink);
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}
.billing-heading {
    margin-block-start: 1.75rem;
}
.gateway {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    color: var(--ui-ink-2);
    font-size: 0.8125rem;
    line-height: 1.5rem;
}
h2 {
    font-size: 1.25rem;
    font-weight: 625;
    line-height: 1.3;
    letter-spacing: -0.025em;
}
.supporting {
    color: var(--ui-ink-2);
    font-size: 0.875rem;
    line-height: 1.5;
    margin-block-start: 0.375rem;
}
.membership {
    display: flex;
    flex-wrap: wrap;
    gap: 1.25rem 3rem;
    align-items: flex-start;
    padding-block: 1.5rem;
    border-block-end: 1px solid var(--ui-line);
}
.membership > div {
    flex: 1 0 auto;
    min-inline-size: 0;
    max-inline-size: 100%;
}
.membership > aside {
    flex: 1.6 1 17rem;
    min-inline-size: 0;
}
.membership > .supporting {
    flex: 1 1 18rem;
    margin: 0;
}
.small-label {
    font-size: 0.8125rem;
    line-height: 1.25rem;
    color: var(--ui-ink-2);
    font-weight: 450;
    letter-spacing: normal;
}
.membership-name {
    margin-block-start: 0.375rem;
    font-size: 1.125rem;
    font-weight: 600;
    letter-spacing: -0.025em;
    line-height: 1.5rem;
}
.membership-dates {
    display: block;
    margin-block-start: 0.375rem;
    font-weight: 550;
    font-size: 0.9375rem;
    line-height: 1.5rem;
}
.period-label {
    font-size: 0.875rem;
    letter-spacing: normal;
    color: var(--ui-ink-2);
    font-weight: 450;
}
.date-until {
    color: var(--ui-ink-3);
    font-weight: 400;
    margin-inline: 0.375rem;
}
.live-payment,
.notice {
    display: flex;
    align-items: flex-start;
    gap: 0.625rem;
    padding: 0.875rem 1rem;
    background: var(--ui-wash);
    font-size: 0.8125rem;
    line-height: 1.6;
    color: var(--ui-ink-2);
    border-radius: 0.625rem;
    margin-block-start: 1rem;
}
.live-payment {
    background: var(--surface-raised);
    border: 1px solid var(--ui-line-strong);
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 1.25rem;
    padding: 1.25rem;
}
.live-payment > div:first-child {
    flex-basis: 22rem;
    min-inline-size: 0;
}
.resume-payment {
    max-inline-size: 100%;
}
.resume-payment summary {
    cursor: pointer;
    text-decoration: underline;
    text-underline-offset: 0.2em;
}
.resume-payment:not([open]) summary {
    text-align: end;
}
.live-payment .debit-advice {
    margin-block-start: 0.75rem;
    max-inline-size: 64ch;
}
.live-payment h2,
.live-payment strong,
.notice strong {
    color: var(--ui-ink);
    font-weight: 600;
}
.live-payment p {
    margin-block-start: 0.375rem;
}
.payment-id {
    font-size: 0.75rem;
    color: var(--ui-ink-3);
}
.notice-icon {
    block-size: 1.125rem;
    inline-size: 1.125rem;
    flex-shrink: 0;
    margin-block-start: 0.0625rem;
    color: var(--ui-ink);
}
.quick-renew {
    display: inline-flex;
    min-block-size: 1.75rem;
    align-items: center;
    gap: 0.5rem;
    cursor: pointer;
    margin-inline-start: auto;
    flex-shrink: 0;
    font-weight: 600;
    color: var(--ui-ink);
    border-radius: 0.25rem;
}
.quick-renew:hover {
    text-decoration: underline;
    text-underline-offset: 0.2em;
}
.notice:has(.quick-renew) {
    align-items: center;
    flex-wrap: wrap;
}
.notice:has(.quick-renew) > div {
    flex: 1 1 24rem;
}
.notice.warning {
    background: var(--ui-gold-wash);
}
.notice.warning,
.notice.warning strong,
.notice.warning .notice-icon {
    color: var(--ui-gold-ink);
}
.offers {
    margin-block: 2.25rem 2.75rem;
}
.plans-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 1.25rem;
}
.price-grid {
    display: grid;
    gap: 1rem;
    margin-block-start: 1.25rem;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
}
.offer {
    display: grid;
    grid-row: span 6;
    grid-template-rows: subgrid;
    align-items: start;
    min-inline-size: 0;
    padding: 1.375rem 1.5rem 1.5rem;
    border: 1px solid var(--ui-line-strong);
    border-radius: 1rem;
    background: var(--surface-raised);
    box-shadow: 0 2px 3px rgb(23 34 56/0.035);
}
.offer-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
    justify-content: space-between;
}
.shop {
    inline-size: 4.875rem;
    margin-inline-start: -0.25rem;
}
.recommended {
    color: var(--ui-gold-ink);
    font-size: 0.8125rem;
    font-weight: 550;
}
.offer h3 {
    font-size: 1.25rem;
    line-height: 1.3;
    letter-spacing: -0.03em;
    font-weight: 625;
}
.offer .supporting {
    font-size: 0.875rem;
    line-height: 1.5;
}
.price {
    padding-block-start: 0.375rem;
}
.amount {
    display: flex;
    align-items: baseline;
    gap: 0.25rem 0.5rem;
    flex-wrap: wrap;
}
.amount > span:first-child {
    font-size: clamp(1.75rem, 2.7cqi, 2.125rem);
    line-height: 1.2;
    font-weight: 625;
    letter-spacing: -0.04em;
}
.currency {
    font-size: 1rem;
    letter-spacing: -0.015em;
    font-weight: 550;
}
.term,
.equivalent,
.trial {
    font-size: 0.8125rem;
    color: var(--ui-ink-2);
    line-height: 1.5;
}
.equivalent {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0 0.625rem;
    margin-block-start: 0.375rem;
}
.saving {
    color: var(--ui-positive);
    font-weight: 550;
}
.trial {
    margin-block-start: 0.75rem;
}
.limit {
    font-size: 0.875rem;
    font-weight: 550;
    line-height: 1.45;
}
.offer .choose {
    inline-size: 100%;
    min-block-size: 2.75rem;
    padding-block: 0.625rem;
    block-size: auto;
    white-space: normal;
    line-height: 1.4;
}
.features {
    display: grid;
    gap: 0.625rem;
    padding-block-start: 1.25rem;
    border-block-start: 1px solid var(--ui-line);
    font-size: 0.8125rem;
    color: var(--ui-ink-2);
    line-height: 1.5;
}
.features:empty {
    display: none;
}
.features li {
    display: flex;
    gap: 0.625rem;
}
.features svg {
    margin-block-start: 0.125rem;
    inline-size: 1rem;
    block-size: 1rem;
    flex-shrink: 0;
    color: var(--ui-ink-2);
}
.included {
    inline-size: 100%;
}
.included summary {
    display: flex;
    cursor: pointer;
    align-items: center;
    gap: 0.5rem;
    color: var(--ui-ink);
    font-weight: 550;
    border-radius: 0.25rem;
    min-block-size: 1.5rem;
}
.included summary:hover {
    text-decoration: underline;
    text-underline-offset: 0.2em;
}
.included summary svg {
    margin: 0;
}
.included[open] summary svg {
    transform: rotate(180deg);
}
.included ul {
    display: grid;
    gap: 0.625rem;
    margin-block-start: 0.625rem;
}
@media (pointer: coarse) {
    .quick-renew,
    .included summary {
        min-block-size: 2.75rem;
    }
}
.safety {
    margin-block-start: 0.5rem;
    font-size: 0.8125rem;
    color: var(--ui-ink-2);
    line-height: 1.6;
}
.safety summary {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    cursor: pointer;
    padding-block: 0.75rem;
    font-weight: 500;
    border-radius: 0.375rem;
}
.safety[open] summary svg:last-child {
    transform: rotate(180deg);
}
.safety p {
    max-inline-size: 68ch;
    margin-inline-start: 1.5rem;
    margin-block-end: 1.5rem;
}
@container billing (max-width:54rem) {
    .offer {
        padding: 1.125rem;
    }
    .membership {
        gap: 1.25rem;
    }
}
@container billing (max-width:49.99rem) {
    .price-grid {
        grid-template-columns: 1fr;
    }
    .offer {
        row-gap: 0.875rem;
        padding: 1.25rem;
    }
    .offers {
        margin-block: 1.75rem 2rem;
    }
    .shop {
        inline-size: 4.125rem;
    }
    .plans-top {
        align-items: flex-start;
        flex-direction: column;
        gap: 1rem;
    }
}
@container billing (max-width:32rem) {
    .membership {
        align-items: start;
        gap: 1rem;
        padding-block: 1.25rem;
    }
    .membership > div {
        flex-basis: 100%;
    }
    .membership-dates {
        margin-block-start: 0.25rem;
        font-size: 0.875rem;
    }
    .membership-name {
        margin-block-start: 0.25rem;
    }
    .offer {
        padding: 1.125rem;
    }
    .notice {
        padding: 0.75rem;
    }
    .notice:has(.quick-renew) > div {
        flex-basis: 70%;
    }
    .quick-renew {
        margin-inline-start: 1.75rem;
    }
}
</style>
