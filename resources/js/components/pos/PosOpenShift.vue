<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    Clock3,
    FilePlus2,
    LoaderCircle,
    LockKeyhole,
    Plus,
    ReceiptText,
    Store,
    Wallet,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { focusFirstInvalid } from '@/lib/focus';
import { minorToDecimalString, parseMoneyToMinor } from '@/lib/pos';
import { currencyLabel, formatClock, wellSection } from '@/lib/pos-ui';
import { show as agtConnection } from '@/routes/agt/connection';
import { create as createInvoice } from '@/routes/invoices';
import { index as registersIndex } from '@/routes/pos/registers';
import {
    index as sessionsIndex,
    store as storeSession,
} from '@/routes/pos/sessions';
import type { PosRegisterChoice } from '@/types/pos';

const props = defineProps<{
    registers: PosRegisterChoice[];
    canSell: boolean;
    canManageRegisters: boolean;
    currencyCode: string;
}>();

type RegisterState = 'free' | 'busy' | 'no-series';

/** A switched-off till is not offered at all. */
const visibleRegisters = computed(() =>
    props.registers.filter((register) => register.is_active),
);

function stateOf(register: PosRegisterChoice): RegisterState {
    if (register.open_session !== null) {
        return 'busy';
    }

    return register.has_series ? 'free' : 'no-series';
}

const freeRegisters = computed(() =>
    visibleRegisters.value.filter((register) => stateOf(register) === 'free'),
);

const form = useForm({
    pos_register_public_id:
        freeRegisters.value.length === 1
            ? (freeRegisters.value[0]?.public_id ?? '')
            : '',
    opening_float: '0',
});

const formElement = ref<HTMLFormElement | null>(null);

const floatMinor = computed(() => parseMoneyToMinor(form.opening_float));
const floatProblem = computed(() =>
    floatMinor.value === null
        ? 'Indique o fundo de caixa em kwanzas, por exemplo 5 000 ou 2 500,50.'
        : undefined,
);
const floatError = computed(
    () =>
        form.errors.opening_float ??
        (touchedFloat.value ? floatProblem.value : undefined),
);
const touchedFloat = ref(false);

const selectedRegister = computed(() =>
    freeRegisters.value.find(
        (register) => register.public_id === form.pos_register_public_id,
    ),
);
const seriesMissing = computed(() =>
    visibleRegisters.value.some(
        (register) => stateOf(register) === 'no-series',
    ),
);

const missingOffice = computed(() => {
    const offices = new Set(
        visibleRegisters.value
            .filter((register) => stateOf(register) === 'no-series')
            .map((register) => register.establishment.public_id),
    );

    return offices.size === 1 ? [...offices][0] : undefined;
});

const canSubmit = computed(
    () =>
        props.canSell &&
        selectedRegister.value !== undefined &&
        floatMinor.value !== null &&
        !form.processing,
);

function submit(): void {
    touchedFloat.value = true;

    if (floatMinor.value === null) {
        void focusFirstInvalid(formElement.value);

        return;
    }

    if (!canSubmit.value) {
        return;
    }

    const amount = minorToDecimalString(floatMinor.value);

    form.transform((data) => ({ ...data, opening_float: amount })).post(
        storeSession.url(),
        {
            onError: () => void focusFirstInvalid(formElement.value),
        },
    );
}
</script>

<template>
    <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
        <div class="@container/till mx-auto max-w-[82rem] space-y-6">
            <FlashBanner />

            <PageHeader
                eyebrow="Vendas"
                title="Ponto de venda"
                :description="
                    canSell && freeRegisters.length
                        ? 'Abra um turno para emitir facturas-recibo ou talões de venda.'
                        : undefined
                "
            >
                <template #actions>
                    <AppButton variant="outline" :href="sessionsIndex.url()">
                        <Clock3 class="size-4" aria-hidden="true" />Turnos
                    </AppButton>
                    <AppButton
                        variant="outline"
                        v-if="canManageRegisters"
                        :href="registersIndex.url()"
                    >
                        <Store class="size-4" aria-hidden="true" />Caixas
                    </AppButton>
                </template>
            </PageHeader>

            <div v-if="!canSell" :class="[wellSection, 'flex gap-3 p-5']">
                <LockKeyhole
                    class="mt-0.5 size-5 shrink-0 text-zinc-500 dark:text-zinc-400"
                    aria-hidden="true"
                />
                <p class="text-sm/6 text-zinc-700 dark:text-zinc-300">
                    O seu perfil permite consultar, não vender.
                </p>
            </div>

            <EmptyState
                v-else-if="visibleRegisters.length === 0"
                :icon="Store"
                title="Ainda não há caixas"
                :description="
                    canManageRegisters
                        ? 'Uma caixa é o balcão onde se vende. Crie a primeira para abrir um turno.'
                        : 'Peça a um administrador para criar a primeira caixa.'
                "
            >
                <AppButton
                    variant="gold"
                    v-if="canManageRegisters"
                    :href="registersIndex.url()"
                >
                    <Plus class="size-4" aria-hidden="true" />
                    Criar caixa
                </AppButton>
            </EmptyState>

            <form
                v-else
                ref="formElement"
                class="grid items-start gap-5 @min-[49rem]/till:grid-cols-[minmax(0,1.35fr)_minmax(20rem,1fr)] @min-[60rem]/till:gap-6"
                novalidate
                @submit.prevent="submit"
            >
                <fieldset
                    class="min-w-0"
                    :aria-describedby="
                        form.errors.pos_register_public_id
                            ? 'register-error'
                            : undefined
                    "
                >
                    <legend
                        class="mb-4 flex w-full flex-wrap items-center justify-between gap-2"
                    >
                        <span
                            class="text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                            >{{
                                freeRegisters.length
                                    ? 'Escolha a caixa'
                                    : 'Caixas da empresa'
                            }}</span
                        >
                        <span
                            class="text-[0.8125rem] text-[var(--ui-ink-3)] tabular-nums"
                            >{{ freeRegisters.length }} de
                            {{ visibleRegisters.length }}
                            {{
                                freeRegisters.length === 1 ? 'livre' : 'livres'
                            }}</span
                        >
                    </legend>
                    <ul class="grid gap-3" aria-label="Caixas da empresa">
                        <li
                            v-for="register in visibleRegisters"
                            :key="register.public_id"
                        >
                            <label
                                :class="[
                                    'flex min-h-[5rem] items-center gap-3 rounded-2xl bg-[var(--surface-raised)] p-4 shadow-[var(--ui-card-shadow)] transition sm:gap-4 sm:p-5',
                                    stateOf(register) === 'free'
                                        ? 'cursor-pointer hover:bg-[var(--ui-wash)] has-checked:bg-[var(--ui-select)] has-checked:ring-1 has-checked:ring-accent-400 has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-accent-500'
                                        : 'cursor-default',
                                ]"
                            >
                                <input
                                    v-if="stateOf(register) === 'free'"
                                    v-model="form.pos_register_public_id"
                                    type="radio"
                                    name="pos_register_public_id"
                                    :value="register.public_id"
                                    :aria-invalid="
                                        form.errors.pos_register_public_id
                                            ? 'true'
                                            : undefined
                                    "
                                    class="form-radio shrink-0"
                                />
                                <span
                                    v-else
                                    class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-well)] text-[var(--ui-ink-3)]"
                                >
                                    <Store
                                        class="size-[1.125rem]"
                                        aria-hidden="true"
                                    />
                                </span>
                                <span
                                    class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-3 gap-y-2"
                                >
                                    <span class="min-w-[7rem] flex-1">
                                        <span
                                            class="block text-[0.90625rem] font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                                            >{{ register.name }}</span
                                        >
                                        <span
                                            class="mt-1 block text-[0.8125rem] [overflow-wrap:anywhere] text-[var(--ui-ink-3)]"
                                            >{{ register.establishment.name
                                            }}<template
                                                v-if="
                                                    register.series_codes
                                                        ?.length
                                                "
                                            >
                                                ·
                                                {{
                                                    register.series_codes.join(
                                                        ' · ',
                                                    )
                                                }}</template
                                            ></span
                                        >
                                        <span
                                            v-if="register.open_session"
                                            class="mt-1 block text-[0.8125rem] [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                                            >{{
                                                register.open_session
                                                    .opened_by_name
                                            }}
                                            · Desde as
                                            {{
                                                formatClock(
                                                    register.open_session
                                                        .opened_at,
                                                )
                                            }}</span
                                        >
                                    </span>
                                    <StatusBadge
                                        v-if="stateOf(register) === 'free'"
                                        label="Livre"
                                        tone="success"
                                    />
                                    <StatusBadge
                                        v-else-if="register.open_session"
                                        label="Em uso"
                                        tone="info"
                                    />
                                    <StatusBadge
                                        v-else
                                        :label="
                                            register.series_codes?.length
                                                ? 'Requer representante'
                                                : 'Sem série de venda'
                                        "
                                        tone="warning"
                                    />
                                </span>
                            </label>
                        </li>
                    </ul>
                    <FormError
                        id="register-error"
                        :message="form.errors.pos_register_public_id"
                    />
                </fieldset>
                <div
                    v-if="freeRegisters.length"
                    :class="[
                        wellSection,
                        'min-w-0 space-y-5 p-5 sm:p-6 @min-[49rem]/till:sticky @min-[49rem]/till:top-20',
                    ]"
                >
                    <div class="flex items-center gap-3">
                        <span
                            class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]"
                            ><Wallet class="size-5" aria-hidden="true"
                        /></span>
                        <div class="min-w-0">
                            <h2
                                class="text-[1.0625rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]"
                            >
                                Abrir turno
                            </h2>
                            <p
                                aria-live="polite"
                                class="mt-0.5 truncate text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                {{
                                    selectedRegister?.name ??
                                    'Escolha uma caixa livre.'
                                }}
                            </p>
                        </div>
                    </div>
                    <FormField
                        for="pos-opening-float"
                        label="Fundo de caixa"
                        :error="floatError"
                        error-id="pos-opening-float-error"
                        ><div class="relative">
                            <input
                                id="pos-opening-float"
                                v-model="form.opening_float"
                                type="text"
                                inputmode="decimal"
                                autocomplete="off"
                                spellcheck="false"
                                class="block form-input h-12 pe-12 text-end numeric text-lg"
                                :aria-invalid="floatError ? 'true' : undefined"
                                :aria-describedby="
                                    floatError
                                        ? 'pos-opening-float-hint pos-opening-float-error'
                                        : 'pos-opening-float-hint'
                                "
                                @blur="touchedFloat = true"
                                @focus="
                                    ($event.target as HTMLInputElement).select()
                                "
                            />
                            <span
                                class="pointer-events-none absolute inset-y-0 inset-e-4 grid place-items-center text-sm text-zinc-500 dark:text-zinc-400"
                                aria-hidden="true"
                                >{{ currencyLabel(currencyCode) }}</span
                            >
                        </div>
                        <p
                            id="pos-opening-float-hint"
                            class="mt-2 text-[0.8125rem] leading-5 text-[var(--ui-ink-3)]"
                        >
                            O dinheiro que já está na gaveta ao abrir.
                        </p></FormField
                    >

                    <AppButton
                        type="submit"
                        variant="ink"
                        class="w-full"
                        :disabled="!canSubmit"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin-delayed"
                            aria-hidden="true"
                        />
                        {{ form.processing ? 'A abrir caixa…' : 'Abrir caixa' }}
                    </AppButton>
                </div>
                <aside v-else-if="!seriesMissing" class="min-w-0">
                    <EmptyState
                        :icon="Clock3"
                        heading="h2"
                        title="Todas as caixas estão em uso"
                        description="Aguarde o fecho de um turno para abrir uma caixa."
                        ><AppButton :href="sessionsIndex.url()"
                            >Ver turnos</AppButton
                        ></EmptyState
                    >
                </aside>
                <aside
                    v-if="seriesMissing"
                    class="min-w-0"
                    :class="
                        freeRegisters.length
                            ? '@min-[49rem]/till:col-start-1'
                            : ''
                    "
                >
                    <EmptyState
                        :icon="ReceiptText"
                        heading="h2"
                        title="Série para o ponto de venda"
                    >
                        <template #description
                            >A caixa usa a série de factura-recibo (FR) ou de
                            talão de venda (TV) do estabelecimento para o ano em
                            curso. Para assinar no dispositivo, o representante
                            abre o seu turno e aprova cada venda. Também pode
                            guardar uma factura-recibo em rascunho para o
                            representante rever.</template
                        >
                        <AppButton
                            variant="ink"
                            :href="
                                createInvoice.url({
                                    query: {
                                        type: 'FR',
                                        estabelecimento: missingOffice,
                                    },
                                })
                            "
                            class="max-sm:w-full"
                            ><FilePlus2
                                class="size-4"
                                aria-hidden="true"
                            />Preparar factura-recibo</AppButton
                        >
                        <AppButton
                            v-if="canManageRegisters"
                            :href="
                                agtConnection.url({
                                    query: { estabelecimento: missingOffice },
                                })
                            "
                            variant="quiet"
                            class="max-sm:w-full"
                            >Ver ligação AGT</AppButton
                        >
                    </EmptyState>
                </aside>
            </form>
        </div>
    </div>
</template>
