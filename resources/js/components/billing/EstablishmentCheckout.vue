<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowUpRight,
    Building2,
    LoaderCircle,
    LockKeyhole,
    Phone,
    RefreshCw,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CheckoutPassword from '@/components/billing/CheckoutPassword.vue';
import FormField from '@/components/FormField.vue';
import { billingDate, paymentPhone } from '@/lib/billing';
import { useCheckoutIdentity } from '@/lib/checkout-identity';
import { formatPrice, monthlyDocumentLabel } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { establishments as activate } from '@/routes/billing';
import { index as establishments } from '@/routes/establishments';
import { security } from '@/routes/settings';
import type { SiteActivation } from '@/types/billing';

const props = defineProps<{
    offer: SiteActivation;
    gatewayAvailable: boolean;
}>();
const page = usePage();
const { required, verified, finish, options, review } = useCheckoutIdentity();
const phone = ref<HTMLInputElement | null>(null);
const refreshing = ref(false);
const expired = ref(false);
const form = useForm({
    workspace_public_id: page.props.currentWorkspace?.public_id ?? '',
    customer_phone: '',
    establishment_public_id: props.offer.establishment_public_id,
    establishment_revision: props.offer.revision,
});
const offerError = computed(
    () =>
        form.errors.workspace_public_id ??
        form.errors.establishment_public_id ??
        form.errors.establishment_revision,
);
const changed = computed(
    () => form.establishment_revision !== props.offer.revision,
);
let timer: ReturnType<typeof setTimeout> | undefined;
function setExpiry(): void {
    clearTimeout(timer);
    const remaining = Date.parse(props.offer.expires_at) - Date.now();
    expired.value = remaining <= 0;

    if (remaining > 0) {
        timer = setTimeout(
            () => {
                expired.value = true;
            },
            Math.min(remaining, 900_000),
        );
    }
}
onMounted(setExpiry);
watch(() => props.offer.revision, setExpiry);
onBeforeUnmount(() => clearTimeout(timer));

function recalculate(): void {
    if (refreshing.value || form.processing) {
        return;
    }

    refreshing.value = true;
    router.reload({
        only: [
            'siteBilling',
            'siteActivation',
            'siteNotice',
            'activePayment',
            'gateway',
            'charges',
            'subscription',
            'subscriptionAccess',
            'plans',
            'packages',
        ],
        onSuccess: () => {
            form.establishment_revision = props.offer.revision;
            form.clearErrors();
            setExpiry();
            review.value?.focus();
        },
        onFinish: () => {
            refreshing.value = false;
        },
    });
}
function pay(): void {
    if (
        required.value ||
        form.processing ||
        expired.value ||
        refreshing.value ||
        changed.value ||
        offerError.value ||
        !props.gatewayAvailable ||
        !page.props.auth.user?.two_factor_enabled
    ) {
        return;
    }

    const number = paymentPhone(form.customer_phone);

    if (!number) {
        form.setError(
            'customer_phone',
            'Indique os 9 algarismos do telemóvel, a começar por 9.',
        );
        phone.value?.focus();

        return;
    }

    form.customer_phone = number;
    form.post(activate.url(), { ...options, preserveScroll: 'errors' });
}
</script>

<template>
    <section
        class="mx-auto w-full max-w-[50rem] text-[0.875rem]/6 text-[var(--ui-ink-2)]"
        aria-labelledby="activate-title"
    >
        <Link
            :href="establishments.url()"
            class="mb-3 inline-flex min-h-10 items-center gap-1.5 rounded text-[0.8125rem] font-medium focus-ring hover:text-[var(--ui-ink)]"
        >
            <ArrowLeft class="size-4" aria-hidden="true" /> Estabelecimentos
        </Link>
        <div
            class="overflow-hidden rounded-2xl border border-[var(--ui-line-strong)]"
        >
            <header class="flex items-start gap-3 p-5 sm:p-7">
                <span
                    class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)] max-sm:hidden"
                >
                    <Building2 class="size-5" aria-hidden="true" />
                </span>
                <div class="min-w-0">
                    <p
                        class="text-[0.8125rem]/5 font-medium wrap-anywhere text-[var(--ui-ink-3)]"
                    >
                        {{ page.props.currentWorkspace?.name }} ·
                        {{ offer.code }}
                    </p>
                    <h2
                        id="activate-title"
                        class="mt-1 text-[1.25rem]/7 font-[650] tracking-[-0.025em] wrap-anywhere text-[var(--ui-ink)]"
                    >
                        Activar {{ offer.name }}
                    </h2>
                    <p class="mt-1">
                        O local fica disponível após confirmação do pagamento. A
                        data de renovação mantém-se.
                    </p>
                </div>
            </header>

            <div class="mx-5 border-y border-[var(--ui-hairline)] py-5 sm:mx-7">
                <div
                    class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1"
                >
                    <h3 class="font-semibold text-[var(--ui-ink)]">
                        Valor a pagar agora
                    </h3>
                    <strong
                        class="text-[1.5rem]/8 font-[650] tracking-[-0.035em] text-[var(--ui-ink)] tabular-nums"
                        aria-live="polite"
                        >{{ formatPrice(offer.amount_minor, 'Kz') }}</strong
                    >
                </div>
                <p class="mt-1 wrap-anywhere">
                    {{ offer.plan }} · {{ offer.interval }} · 1 estabelecimento
                    adicional
                </p>
                <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                    De
                    {{
                        billingDate(
                            offer.breakdown[0]?.starts_at ?? offer.starts_at,
                            true,
                        )
                    }}
                    a {{ billingDate(offer.ends_at, true) }} (Luanda).
                </p>
                <p class="mt-1 text-[0.8125rem] font-medium">
                    {{ monthlyDocumentLabel(offer.monthly_document_limit) }}
                    para a empresa neste período.
                </p>
                <details v-if="offer.breakdown.length > 1" class="mt-2">
                    <summary
                        class="w-fit cursor-pointer rounded font-medium text-[var(--ui-ink)] focus-ring"
                    >
                        Ver cálculo por período
                    </summary>
                    <dl class="mt-2 space-y-1 text-[0.8125rem]">
                        <div
                            v-for="part in offer.breakdown"
                            :key="part.starts_at"
                            class="flex flex-wrap justify-between gap-x-4"
                        >
                            <dt>
                                {{ billingDate(part.starts_at, true) }} a
                                {{ billingDate(part.ends_at, true) }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                {{ formatPrice(part.amount_minor, 'Kz') }}
                            </dd>
                        </div>
                    </dl>
                </details>
                <div
                    class="mt-5 flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1"
                >
                    <h3 class="font-semibold text-[var(--ui-ink)]">
                        Próxima renovação
                    </h3>
                    <strong
                        class="font-semibold text-[var(--ui-ink)] tabular-nums"
                        >{{
                            formatPrice(offer.renewal_amount_minor, 'Kz')
                        }}</strong
                    >
                </div>
                <p class="mt-1">
                    {{
                        plural(
                            offer.establishment_count,
                            'estabelecimento',
                            'estabelecimentos',
                        )
                    }}
                    × {{ formatPrice(offer.renewal_unit_amount_minor, 'Kz') }}
                </p>
                <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                    Estimativa ao preço actual, se mantiver estes locais
                    activos.
                </p>
            </div>

            <div class="p-5 sm:p-7">
                <Link
                    v-if="!page.props.auth.user?.two_factor_enabled"
                    :href="security.url()"
                    class="inline-flex items-center gap-2 rounded font-semibold text-[var(--ui-ink)] focus-ring hover:underline"
                >
                    <LockKeyhole class="size-4 shrink-0" aria-hidden="true" />
                    Activar a verificação em dois passos para pagar
                </Link>
                <p v-else-if="!gatewayAvailable" role="status">
                    Pagamento temporariamente indisponível. O estabelecimento
                    continua inactivo.
                </p>
                <CheckoutPassword
                    v-else-if="required"
                    class="max-w-sm"
                    @finish="finish"
                />
                <div
                    v-else-if="changed || offerError || expired"
                    class="flex flex-wrap items-center justify-between gap-3"
                    role="status"
                >
                    <p>
                        {{
                            offerError ??
                            (expired
                                ? 'A proposta expirou.'
                                : 'A proposta mudou.')
                        }}
                        Reveja o valor antes de pagar.
                    </p>
                    <AppButton :disabled="refreshing" @click="recalculate">
                        <RefreshCw
                            class="size-4"
                            :class="{ 'motion-safe:animate-spin': refreshing }"
                            aria-hidden="true"
                        />
                        Actualizar proposta
                    </AppButton>
                </div>
                <div v-else ref="review" tabindex="-1">
                    <p
                        v-if="verified"
                        class="mb-3 font-medium text-[var(--ui-ink)]"
                        role="status"
                    >
                        Identidade confirmada. Reveja o valor e o telemóvel
                        antes de continuar.
                    </p>
                    <form
                        class="grid min-w-0 gap-4 sm:grid-cols-[minmax(12rem,1fr)_auto] sm:items-start"
                        novalidate
                        @submit.prevent="pay"
                    >
                        <FormField
                            for="activation-phone"
                            label="Telemóvel do pagador"
                            :error="form.errors.customer_phone"
                            error-id="activation-phone-error"
                        >
                            <div class="field-adorned">
                                <Phone
                                    class="field-adornment-start size-4"
                                    aria-hidden="true"
                                />
                                <input
                                    id="activation-phone"
                                    ref="phone"
                                    v-model="form.customer_phone"
                                    class="form-input numeric"
                                    type="tel"
                                    inputmode="numeric"
                                    autocomplete="tel-national"
                                    maxlength="18"
                                    placeholder="9xx xxx xxx"
                                    required
                                    :aria-invalid="!!form.errors.customer_phone"
                                    :aria-describedby="
                                        form.errors.customer_phone
                                            ? 'activation-phone-error'
                                            : undefined
                                    "
                                    :disabled="form.processing"
                                    @input="form.clearErrors('customer_phone')"
                                />
                            </div>
                        </FormField>
                        <AppButton
                            type="submit"
                            variant="ink"
                            size="lg"
                            class="sm:mt-7"
                            :disabled="form.processing || refreshing"
                        >
                            <LoaderCircle
                                v-if="form.processing"
                                class="size-4 motion-safe:animate-spin"
                                aria-hidden="true"
                            />
                            {{
                                form.processing
                                    ? 'A preparar…'
                                    : 'Continuar para a WiPay'
                            }}
                            <ArrowUpRight
                                v-if="!form.processing"
                                class="size-4"
                                aria-hidden="true"
                            />
                        </AppButton>
                    </form>
                    <p class="mt-3 text-xs/5 text-[var(--ui-ink-3)]">
                        Proposta válida até
                        {{ billingDate(offer.expires_at, true) }} (Luanda). O
                        pagamento é único.
                    </p>
                </div>
            </div>
        </div>
    </section>
</template>
