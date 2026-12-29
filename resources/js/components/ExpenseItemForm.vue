<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import SupplyPicker from '@/components/SupplyPicker.vue';
import { createConfirmScope } from '@/lib/confirm';
import { minorToInputString, parseMoneyToMinor } from '@/lib/pos';
import { displayMoney } from '@/lib/purchases';
import { baseQuantity, price, quantity, toMilli } from '@/lib/supply';
import type { ItemOption, Suggestion } from '@/lib/supply';
import { record } from '@/routes/supply';

const props = defineProps<{
    company: string;
    expense: string;
    currency: string;
    revision: number;
    choices: ItemOption[];
    remaining: number;
    nextPosition: number;
}>();
const opened = ref(false);
const hint = ref<Suggestion | null>(null);
const selection = ref<ItemOption | null>(null);
const creating = ref(false);
const count = ref('1');
const multiplier = ref('1');
const amount = ref('');
const confirmation = createConfirmScope();
const form = useForm({
    company: props.company,
    revision: props.revision,
    position: '',
    source: 'manual',
    target: '',
    name: '',
    type: 'product',
    unit: 'UN',
    item: '',
    net_minor: 0,
    quantity: '',
    pack: '',
    confirmed: false,
});
const amountMinor = computed(
    () => hint.value?.net ?? parseMoneyToMinor(amount.value),
);
const size = computed(() => toMilli(multiplier.value));
const units = computed(() =>
    hint.value ? BigInt(hint.value.quantity) : toMilli(count.value),
);
const base = computed(() => baseQuantity(units.value, size.value));
const unit = computed(() =>
    creating.value ? form.unit.trim().toUpperCase() : selection.value?.unit,
);
const manual = computed(() => !hint.value);
const label = computed(() =>
    creating.value ? form.name.trim() : selection.value?.name,
);
const ready = computed(
    () =>
        label.value &&
        unit.value &&
        amountMinor.value &&
        amountMinor.value > 0 &&
        amountMinor.value <= props.remaining &&
        base.value &&
        /^[1-9]\d{0,3}$/.test(form.position) &&
        !form.processing &&
        form.revision === props.revision,
);
const estimated = computed(() =>
    amountMinor.value && amountMinor.value > 0 && base.value
        ? price({ net: amountMinor.value, base: base.value }, props.currency)
        : null,
);
const previous = computed(
    () => !!hint.value?.match && selection.value?.id === hint.value.match.id,
);
const error = computed(() => Object.values(form.errors)[0]);
function begin(suggestion: Suggestion | null = null) {
    form.reset();
    form.clearErrors();
    hint.value = suggestion;
    selection.value = suggestion?.match ?? null;
    creating.value = false;
    form.revision = props.revision;
    form.position = String(suggestion?.position ?? props.nextPosition);
    count.value = '1';
    multiplier.value = quantity(
        suggestion?.match?.pack ?? 1000,
        3,
        false,
    ).replace('.', ',');
    amount.value = '';
    opened.value = true;
}
defineExpose({ begin });
function create() {
    selection.value = null;
    creating.value = true;
    form.name = (hint.value?.description ?? '').slice(0, 255);
    form.unit = 'UN';
}
function submit() {
    if (!ready.value || !size.value || !units.value) {
        return;
    }

    form.transform((data) => ({
        company: props.company,
        revision: data.revision,
        position: Number(data.position),
        confirmed: true,
        pack: quantity(size.value!, 3, false),
        ...(creating.value
            ? {
                  target: 'new',
                  type: data.type,
                  name: data.name.trim(),
                  unit: data.unit.trim().toUpperCase(),
              }
            : { target: selection.value?.target, item: selection.value?.id }),
        ...(hint.value
            ? { source: 'invoice' }
            : {
                  source: 'manual',
                  net_minor: amountMinor.value,
                  quantity: quantity(units.value!, 3, false),
              }),
    })).post(record.url(props.expense), {
        preserveScroll: true,
        onSuccess: () => {
            opened.value = false;
        },
    });
}
async function close() {
    if (form.processing) {
        return;
    }

    const dirty =
        selection.value ||
        creating.value ||
        amount.value ||
        count.value !== '1' ||
        multiplier.value !== '1';

    if (
        dirty &&
        !(await confirmation.confirmAction({
            title: 'Sair sem associar?',
            message: 'Os valores desta linha não serão guardados.',
            confirmLabel: 'Sair sem guardar',
            tone: 'neutral',
        }))
    ) {
        return;
    }

    opened.value = false;
}
watch([() => props.company, () => props.expense], () => {
    form.cancel();
    opened.value = false;
});
watch(selection, (item, old) => {
    if (!item && old) {
        multiplier.value = '1';
    }
});
</script>
<template>
    <RecordDialog
        :confirmation="confirmation"
        :open="opened"
        :eyebrow="
            hint
                ? 'Linha ' + hint.position + ' · Caixa AGT'
                : 'Despesa · Registo manual'
        "
        title="Associar artigo"
        @close="close"
    >
        <form class="space-y-5 text-sm" @submit.prevent="submit">
            <div v-if="hint" class="rounded-lg bg-[var(--ui-wash)] px-4 py-3">
                <p class="font-semibold wrap-anywhere">
                    {{ hint.description || hint.code }}
                </p>
                <p class="mt-1 wrap-anywhere text-[var(--ui-ink-2)]">
                    {{ quantity(hint.quantity) }} {{ hint.unit }} ·
                    {{ displayMoney(hint.net, currency) }} sem impostos
                </p>
            </div>
            <div v-if="!creating">
                <h3 class="mb-2 field-label">
                    {{
                        previous
                            ? 'Associação sugerida pela última compra'
                            : 'Artigo ou serviço'
                    }}
                </h3>
                <SupplyPicker
                    v-model="selection"
                    :company="company"
                    :choices="choices"
                    :disabled="form.processing"
                    @create="create"
                />
            </div>
            <div v-else class="space-y-4">
                <FormField
                    for="purchase-name"
                    label="Artigo só para compras"
                    :error="form.errors.name"
                >
                    <template #action
                        ><AppButton
                            size="xs"
                            variant="quiet"
                            @click="creating = false"
                            >Usar existente</AppButton
                        ></template
                    >
                    <input
                        id="purchase-name"
                        v-model="form.name"
                        maxlength="255"
                        class="form-input"
                        placeholder="Nome a comparar entre fornecedores"
                        autocomplete="off"
                    />
                </FormField>
                <div class="grid grid-cols-[1.4fr_1fr] gap-3">
                    <FormField for="purchase-type" label="Tipo">
                        <SelectInput
                            id="purchase-type"
                            v-model="form.type"
                            :options="[
                                { value: 'product', label: 'Produto' },
                                { value: 'service', label: 'Serviço' },
                            ]"
                        />
                    </FormField>
                    <FormField
                        for="purchase-unit"
                        label="Unidade base"
                        :error="form.errors.unit"
                    >
                        <input
                            id="purchase-unit"
                            v-model="form.unit"
                            class="form-input uppercase"
                            maxlength="20"
                            placeholder="UN, KG, H"
                            autocomplete="off"
                        />
                    </FormField>
                </div>
                <p class="text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                    Use o mesmo nome e unidade nas próximas compras. Este artigo
                    fica fora do catálogo de vendas.
                </p>
            </div>
            <template v-if="creating || selection">
                <div v-if="manual" class="grid grid-cols-2 gap-3">
                    <FormField
                        for="purchase-position"
                        label="N.º da linha"
                        :error="form.errors.position"
                        ><input
                            id="purchase-position"
                            class="form-input tabular-nums"
                            v-model="form.position"
                            inputmode="numeric"
                            maxlength="4"
                            autocomplete="off"
                    /></FormField>
                    <FormField
                        for="purchase-quantity"
                        label="Quantidade"
                        :error="form.errors.quantity"
                        ><DecimalInput
                            :scale="3"
                            id="purchase-quantity"
                            v-model="count"
                            class="tabular-nums"
                            maxlength="13"
                    /></FormField>
                </div>
                <FormField
                    for="purchase-pack"
                    :label="(unit || 'Unidades') + ' por unidade facturada'"
                    :error="form.errors.pack"
                >
                    <DecimalInput
                        :scale="3"
                        id="purchase-pack"
                        v-model="multiplier"
                        class="tabular-nums"
                        maxlength="13"
                        aria-describedby="hint-pack"
                    />
                    <p
                        id="hint-pack"
                        class="mt-1.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        Deixe 1 se a unidade for a mesma. Para uma caixa de 12
                        unidades, indique 12.
                    </p>
                </FormField>
                <FormField
                    v-if="manual"
                    for="purchase-amount"
                    :label="'Valor da linha sem impostos (' + currency + ')'"
                    :error="form.errors.net_minor"
                >
                    <input
                        id="purchase-amount"
                        v-model="amount"
                        inputmode="decimal"
                        class="form-input tabular-nums"
                        autocomplete="off"
                        maxlength="24"
                        placeholder="0,00"
                    />
                    <AppButton
                        size="xs"
                        variant="quiet"
                        class="mt-1"
                        @click="amount = minorToInputString(remaining)"
                        >Usar
                        {{ displayMoney(remaining, currency) }}
                        disponíveis</AppButton
                    >
                </FormField>
                <p
                    v-if="amountMinor !== null && amountMinor > remaining"
                    role="alert"
                    class="text-[var(--ui-critical)]"
                >
                    O valor ultrapassa o saldo da despesa.
                </p>
                <p
                    v-else-if="!base"
                    role="alert"
                    class="text-[var(--ui-warning)]"
                >
                    A quantidade final deve ser positiva, até 100 000 000, com
                    um máximo de três casas decimais.
                </p>
                <div
                    v-else
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--ui-wash)] px-4 py-3 tabular-nums"
                    role="status"
                >
                    <span>{{ quantity(base) }} {{ unit }} no total</span>
                    <strong v-if="estimated"
                        >{{ estimated }} / {{ unit }}</strong
                    >
                </div>
            </template>
            <p
                v-if="form.revision !== revision"
                role="alert"
                class="text-[var(--ui-warning)]"
            >
                A despesa mudou. Feche e volte a abrir a linha.
            </p>
            <p v-else-if="error" role="alert" class="text-[var(--ui-critical)]">
                {{ error }}
            </p>
            <div
                class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-hairline)] pt-4"
            >
                <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                    O stock não será alterado.
                </p>
                <div
                    class="ml-auto flex flex-wrap items-center justify-end gap-2"
                >
                    <AppButton
                        variant="quiet"
                        :disabled="form.processing"
                        @click="close"
                        >Cancelar</AppButton
                    >
                    <AppButton type="submit" variant="ink" :disabled="!ready">{{
                        form.processing ? 'A guardar…' : 'Associar preço'
                    }}</AppButton>
                </div>
            </div>
        </form>
    </RecordDialog>
</template>
