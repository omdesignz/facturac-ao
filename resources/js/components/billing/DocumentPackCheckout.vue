<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    Check,
    CreditCard,
    Files,
    LoaderCircle,
    LockKeyhole,
    Phone,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CheckoutPassword from '@/components/billing/CheckoutPassword.vue';
import FormField from '@/components/FormField.vue';
import { paymentPhone } from '@/lib/billing';
import { useCheckoutIdentity } from '@/lib/checkout-identity';
import { formatMinor, packUnitPrice } from '@/lib/packages';
import type { DocumentPack } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { documents as buyDocuments } from '@/routes/billing';
import { security } from '@/routes/settings';

const props = defineProps<{
    packs: DocumentPack[];
    canManage: boolean;
    gatewayAvailable: boolean;
}>();

const page = usePage();
const { required, verified, finish, options, review } = useCheckoutIdentity();
const phone = ref<HTMLInputElement | null>(null);
const form = useForm({
    workspace_public_id: page.props.currentWorkspace?.public_id ?? '',
    customer_phone: '',
    pack_public_id: props.packs[0].public_id,
    pack_revision: props.packs[0].revision,
});
const selected = computed(
    () =>
        props.packs.find((pack) => pack.public_id === form.pack_public_id) ??
        props.packs[0],
);
const changed = computed(
    () =>
        selected.value.public_id !== form.pack_public_id ||
        selected.value.revision !== form.pack_revision,
);
const phoneError = computed(
    () =>
        form.errors.customer_phone ??
        form.errors.workspace_public_id ??
        form.errors.pack_public_id ??
        form.errors.pack_revision,
);

function selectOffer(pack: DocumentPack): void {
    if (form.processing || required.value) {
        return;
    }

    form.pack_public_id = pack.public_id;
    form.pack_revision = pack.revision;
    form.clearErrors('pack_public_id', 'pack_revision');
}

function checkout(): void {
    if (
        required.value ||
        form.processing ||
        changed.value ||
        !props.canManage ||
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
    form.post(buyDocuments.url(), { ...options, preserveScroll: 'errors' });
}
</script>

<template>
    <section
        id="documentos-extra"
        aria-labelledby="document-pack-heading"
        class="@container/offer col-span-full mt-5 scroll-mt-6 rounded-2xl border border-[var(--ui-line-strong)] p-5 sm:p-6"
    >
        <header class="flex items-start gap-3">
            <span
                class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)] max-sm:hidden"
            >
                <Files class="size-5" aria-hidden="true" />
            </span>
            <div class="min-w-0">
                <h2
                    id="document-pack-heading"
                    class="text-base font-[650] tracking-[-0.015em] text-[var(--ui-ink)]"
                >
                    <template v-if="packs.length === 1"
                        >{{
                            plural(
                                selected.quantity,
                                'documento extra',
                                'documentos extra',
                            )
                        }}
                        por
                        <span class="whitespace-nowrap tabular-nums"
                            >{{ formatMinor(selected.amount_minor) }} Kz</span
                        ></template
                    >
                    <template v-else>Comprar documentos extra</template>
                </h2>
                <p
                    class="mt-1 max-w-[46rem] text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                >
                    Pagamento único, sem mudar de plano. Pode usar os documentos
                    até ao fim do mês em que a WiPay confirmar o pagamento, à
                    hora de Luanda.
                </p>
            </div>
        </header>
        <fieldset
            v-if="packs.length > 1"
            :disabled="form.processing || required"
            class="mt-5 grid min-w-0 gap-3 @min-[29rem]/offer:grid-cols-[repeat(auto-fit,minmax(13.5rem,1fr))]"
        >
            <legend class="sr-only">Pacote de documentos</legend>
            <label
                v-for="pack in packs"
                :key="pack.public_id"
                class="group relative min-w-0"
                :class="{ 'cursor-pointer': canManage && !form.processing }"
            >
                <input
                    v-if="canManage"
                    type="radio"
                    name="document-pack"
                    class="peer sr-only"
                    :value="pack.public_id"
                    :checked="selected.public_id === pack.public_id && !changed"
                    @change="selectOffer(pack)"
                />
                <span
                    class="flex h-full flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--ui-line)] p-3.5 text-[var(--ui-ink)] transition-colors peer-checked:border-[var(--ui-gold-ink)] peer-checked:bg-[var(--ui-gold-wash)] peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-[var(--ui-gold-ink)] peer-disabled:opacity-70 @min-[29rem]/offer:flex-col @min-[29rem]/offer:items-start @min-[29rem]/offer:gap-3 @min-[29rem]/offer:p-4"
                    :class="
                        canManage && 'group-hover:border-[var(--ui-gold-ink)]'
                    "
                >
                    <span
                        class="inline-flex items-center gap-2 text-[0.8125rem] font-semibold"
                    >
                        <span
                            v-if="canManage"
                            aria-hidden="true"
                            class="grid size-4 shrink-0 place-items-center rounded-full border"
                            :class="
                                selected.public_id === pack.public_id &&
                                !changed
                                    ? 'border-[var(--ui-ink)] bg-[var(--ui-ink)] text-[var(--surface-raised)]'
                                    : 'border-[var(--ui-ink-3)]'
                            "
                        >
                            <Check
                                v-if="
                                    selected.public_id === pack.public_id &&
                                    !changed
                                "
                                class="size-3"
                                :stroke-width="3"
                            />
                        </span>
                        {{ plural(pack.quantity, 'documento', 'documentos') }}
                    </span>
                    <span
                        class="flex min-w-0 flex-col gap-0.5 text-right tabular-nums @min-[29rem]/offer:text-left"
                    >
                        <strong
                            class="text-base font-[650] tracking-[-0.02em] wrap-anywhere @min-[29rem]/offer:text-xl"
                            >{{ formatMinor(pack.amount_minor) }} Kz</strong
                        >
                        <span class="text-xs/5 text-[var(--ui-ink-2)]"
                            >{{
                                packUnitPrice(pack.amount_minor, pack.quantity)
                            }}
                            por documento</span
                        >
                    </span>
                </span>
            </label>
        </fieldset>
        <div
            class="mt-5 border-t border-[var(--ui-hairline)] pt-4 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
        >
            <p v-if="!canManage">
                Peça ao proprietário ou a um administrador da empresa para
                comprar.
            </p>
            <Link
                v-else-if="!page.props.auth.user?.two_factor_enabled"
                :href="security.url()"
                class="inline-flex items-center gap-2 rounded-md font-semibold text-[var(--ui-ink)] focus-ring hover:underline pointer-coarse:min-h-11"
            >
                <LockKeyhole class="size-4 shrink-0" aria-hidden="true" />
                Activar a verificação em dois passos para comprar
                <ArrowRight class="size-4 shrink-0" aria-hidden="true" />
            </Link>
            <p v-else-if="!gatewayAvailable">
                A compra de documentos está temporariamente indisponível.
            </p>
            <CheckoutPassword
                v-else-if="required"
                class="max-w-sm"
                @finish="finish"
            />
            <div
                v-else-if="changed"
                class="flex flex-wrap items-center justify-between gap-3"
                role="status"
            >
                <p>
                    A oferta mudou. Reveja a quantidade e o preço antes de
                    continuar.
                </p>
                <AppButton @click="selectOffer(selected)"
                    >Confirmar oferta de
                    {{ formatMinor(selected.amount_minor) }} Kz</AppButton
                >
            </div>
            <div v-else ref="review" tabindex="-1">
                <p v-if="verified" class="mb-3" role="status">
                    Identidade confirmada. Reveja o pacote e o telemóvel antes
                    de continuar.
                </p>
                <form
                    class="flex flex-col gap-4 @min-[32rem]/offer:flex-row @min-[32rem]/offer:items-start"
                    novalidate
                    @submit.prevent="checkout"
                >
                    <FormField
                        for="pack-phone"
                        label="Telemóvel do pagador"
                        class="min-w-0 @min-[32rem]/offer:w-64"
                        :error="phoneError"
                        error-id="pack-phone-error"
                    >
                        <div class="field-adorned">
                            <Phone
                                class="field-adornment-start size-4"
                                aria-hidden="true"
                            />
                            <input
                                id="pack-phone"
                                ref="phone"
                                v-model="form.customer_phone"
                                type="tel"
                                inputmode="numeric"
                                autocomplete="tel-national"
                                maxlength="18"
                                required
                                class="form-input numeric"
                                placeholder="9xx xxx xxx"
                                :disabled="form.processing"
                                :aria-invalid="!!phoneError"
                                :aria-describedby="
                                    phoneError ? 'pack-phone-error' : undefined
                                "
                                @input="form.clearErrors('customer_phone')"
                            />
                        </div>
                    </FormField>
                    <AppButton
                        type="submit"
                        variant="ink"
                        size="lg"
                        :disabled="form.processing"
                        class="@min-[32rem]/offer:mt-7"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        <CreditCard v-else class="size-4" aria-hidden="true" />
                        {{
                            form.processing
                                ? 'A preparar…'
                                : packs.length === 1
                                  ? 'Pagar na WiPay'
                                  : 'Pagar ' +
                                    formatMinor(selected.amount_minor) +
                                    ' Kz'
                        }}
                    </AppButton>
                </form>
            </div>
        </div>
    </section>
</template>
