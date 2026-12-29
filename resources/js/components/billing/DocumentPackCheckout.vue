<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { CreditCard, LoaderCircle } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import WiPaySandboxPhone from '@/components/billing/WiPaySandboxPhone.vue';
import FormField from '@/components/FormField.vue';
import { formatMinor } from '@/lib/packages';
import type { DocumentPack } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { documents as buyDocuments } from '@/routes/billing';
import { security } from '@/routes/settings';

const props = defineProps<{
    packs: DocumentPack[];
    canManage: boolean;
    gatewayAvailable: boolean;
    sandboxScenarios: { phone: string; label: string }[];
}>();

const page = usePage();
const form = useForm({
    workspace_public_id: page.props.currentWorkspace?.public_id ?? '',
    customer_phone: props.sandboxScenarios[0]?.phone ?? '',
    pack_public_id: props.packs[0].public_id,
    pack_revision: props.packs[0].revision,
});
const selected = computed(
    () =>
        props.packs.find((pack) => pack.public_id === form.pack_public_id) ??
        props.packs[0],
);

function checkout(): void {
    if (!form.processing) {
        form.pack_public_id = selected.value.public_id;
        form.pack_revision = selected.value.revision;
        form.post(buyDocuments.url());
    }
}
</script>

<template>
    <section
        id="documentos-extra"
        aria-labelledby="document-pack-heading"
        class="col-span-full flex scroll-mt-24 flex-wrap items-center justify-between gap-5 rounded-xl bg-[var(--ui-gold-wash)] p-4 sm:p-5"
    >
        <div class="min-w-0 flex-1 basis-80">
            <h3
                id="document-pack-heading"
                class="text-base font-semibold text-[var(--ui-ink)]"
            >
                <template v-if="packs.length === 1">
                    {{
                        plural(
                            selected.quantity,
                            'documento extra',
                            'documentos extra',
                        )
                    }}
                    por
                    <span class="numeric whitespace-nowrap"
                        >{{ formatMinor(selected.amount_minor) }} Kz</span
                    >
                </template>
                <template v-else>Comprar documentos extra</template>
            </h3>
            <p class="mt-1 max-w-prose text-sm/5 text-[var(--ui-ink-2)]">
                Pagamento único, sem mudar de plano. Os documentos extra são
                válidos até ao fim do mês em que a WiPay confirmar o pagamento,
                à hora de Luanda.
            </p>
            <fieldset
                v-if="packs.length > 1"
                class="mt-4 flex flex-wrap gap-2"
                :disabled="form.processing || !canManage"
            >
                <legend class="sr-only">Escolha um pacote de documentos</legend>
                <label
                    v-for="pack in packs"
                    :key="pack.public_id"
                    class="flex min-w-0 items-center gap-2.5 rounded-lg border px-3 py-2 text-sm text-[var(--ui-ink)] max-sm:flex-auto"
                    :class="[
                        canManage && 'cursor-pointer',
                        selected.public_id === pack.public_id && canManage
                            ? 'border-[var(--ui-ink)] bg-[var(--surface-raised)]'
                            : 'border-[var(--ui-line)]',
                    ]"
                >
                    <input
                        v-if="canManage"
                        v-model="form.pack_public_id"
                        type="radio"
                        name="document-pack"
                        :value="pack.public_id"
                        class="size-4 shrink-0 accent-[var(--ui-ink)] focus-ring"
                    />
                    <span class="numeric">
                        <span class="block font-semibold">{{
                            plural(pack.quantity, 'documento', 'documentos')
                        }}</span>
                        {{ formatMinor(pack.amount_minor) }} Kz
                    </span>
                </label>
            </fieldset>
        </div>
        <p v-if="!canManage" class="max-w-xs text-sm text-[var(--ui-ink-2)]">
            Peça ao proprietário ou a um administrador da empresa para comprar.
        </p>
        <Link
            v-else-if="!page.props.auth.user?.two_factor_enabled"
            :href="security.url()"
            class="rounded text-sm font-semibold text-[var(--ui-ink)] underline underline-offset-2 focus-ring"
            >Activar a verificação em dois passos para comprar</Link
        >
        <p
            v-else-if="!gatewayAvailable"
            class="max-w-xs text-sm text-[var(--ui-ink-2)]"
        >
            A compra de documentos está temporariamente indisponível.
        </p>
        <form
            v-else
            class="flex w-full flex-col gap-3 sm:w-auto"
            :class="
                sandboxScenarios.length
                    ? 'sm:max-w-sm'
                    : 'sm:flex-row sm:items-start'
            "
            @submit.prevent="checkout"
        >
            <WiPaySandboxPhone
                v-if="sandboxScenarios.length"
                v-model="form.customer_phone"
                :scenarios="sandboxScenarios"
                :disabled="form.processing"
                :error="
                    form.errors.customer_phone ??
                    form.errors.workspace_public_id ??
                    form.errors.pack_public_id ??
                    form.errors.pack_revision
                "
            />
            <FormField
                v-else
                for="pack-phone"
                label="Telemóvel do pagador"
                class="sm:w-48"
                :error="
                    form.errors.customer_phone ??
                    form.errors.workspace_public_id ??
                    form.errors.pack_public_id ??
                    form.errors.pack_revision
                "
                error-id="pack-phone-error"
            >
                <input
                    id="pack-phone"
                    v-model="form.customer_phone"
                    type="tel"
                    inputmode="numeric"
                    autocomplete="tel-national"
                    maxlength="9"
                    pattern="9[0-9]{8}"
                    required
                    class="form-input numeric"
                    placeholder="9xxxxxxxx"
                    :disabled="form.processing"
                    :aria-invalid="!!form.errors.customer_phone"
                    aria-describedby="pack-phone-error"
                />
            </FormField>
            <AppButton
                type="submit"
                variant="ink"
                size="lg"
                :disabled="form.processing"
                :class="!sandboxScenarios.length && 'sm:mt-7'"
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
    </section>
</template>
