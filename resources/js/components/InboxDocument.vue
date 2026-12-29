<script setup lang="ts">
import {
    ArrowDownToLine,
    ArrowUpRight,
    Check,
    ChevronDown,
    CircleMinus,
    FileText,
    Plus,
} from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import InboxDecision from '@/components/InboxDecision.vue';
import InboxItems from '@/components/InboxItems.vue';
import InboxLines from '@/components/InboxLines.vue';
import InboxSave from '@/components/InboxSave.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { correctionReasons } from '@/lib/agt-inbox';
import type { compare, DocumentRow, HistoryState } from '@/lib/agt-inbox';
import { displayDate } from '@/lib/dates';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import { index as expenses } from '@/routes/expenses';

const props = defineProps<{
    item: ReturnType<typeof compare>[number];
    issued: boolean;
    comparing: boolean;
    canSelect: boolean;
    limitReached: boolean;
    failed: boolean;
    company?: string;
}>();
const selected = defineModel<string[]>('selected', { required: true });
const emit = defineEmits<{
    review: [row: DocumentRow];
    lookup: [row: DocumentRow];
    saved: [row: DocumentRow, state: HistoryState];
}>();
const reasons = computed(() => correctionReasons(props.item.agt));
const expanded = ref(false);
const detailsId = useId();
const acceptance = { N: 'Por confirmar', V: 'Confirmada', R: 'Rejeitada' };
const expense = computed(() => (props.issued ? null : props.item.agt?.expense));
const supplier = computed(
    () => props.item.row.supplierName || expense.value?.supplierLabel,
);
const reference = computed(() =>
    props.issued ? props.item.row.number : purchaseReference(props.item.row),
);
const canImport = computed(
    () =>
        !props.failed &&
        props.item.external.length === 1 &&
        expense.value?.state === 'ready',
);
const inSelection = computed(() => selected.value.includes(props.item.key));
const action = computed(() => {
    if (!selected.value.length) {
        return {
            icon: ArrowDownToLine,
            label: 'Importar',
            description: 'Importar despesa ' + reference.value,
        };
    }

    return inSelection.value
        ? {
              icon: CircleMinus,
              label: 'Retirar',
              description: 'Retirar ' + reference.value + ' da selecção',
          }
        : {
              icon: Plus,
              label: 'Juntar',
              description: 'Juntar ' + reference.value + ' à selecção',
          };
});

/** Once a batch has started, there is only one entry to review, for the entire batch. */
function actOnInvoice(): void {
    if (!canImport.value || !props.item.agt) {
        return;
    }

    if (!selected.value.length) {
        emit('review', props.item.agt);
    } else if (inSelection.value) {
        selected.value = selected.value.filter((key) => key !== props.item.key);
    } else if (!props.limitReached) {
        selected.value = [...selected.value, props.item.key];
    }
}

const money = (value: number | undefined | null, currency: string) =>
    value == null ? '—' : displayMoney(value, currency);
const labels = computed(() => {
    const row = props.item.row;

    if (props.issued) {
        return [row.number, displayDate(row.date)];
    }

    return [
        supplier.value ||
            (row.supplier
                ? 'NIF ' + row.supplier
                : 'Fornecedor por identificar'),
        supplier.value ? 'NIF ' + row.supplier : 'Nome indisponível',
    ];
});
</script>

<template>
    <article
        :class="[
            'transition-colors',
            inSelection ? 'bg-[var(--ui-select)]' : 'hover:bg-[var(--ui-head)]',
        ]"
    >
        <div
            class="grid grid-cols-[minmax(0,1fr)_2.375rem_4rem_2rem] items-center gap-x-2 gap-y-2 px-1 py-3 @3xl:grid-cols-[minmax(0,1.35fr)_minmax(0,0.82fr)_minmax(7rem,0.76fr)_8.75rem_2rem] @3xl:gap-x-4 @3xl:px-2 @3xl:py-3.5"
        >
            <div
                class="flex min-w-0 items-center gap-2 @max-3xl:col-span-2 @3xl:gap-3"
            >
                <div
                    v-if="canSelect && !issued"
                    class="w-[1.125rem] shrink-0"
                    :class="{ '@max-3xl:hidden': !canImport }"
                >
                    <label
                        v-if="canImport"
                        class="-m-2.5 flex size-[2.375rem] cursor-pointer items-center justify-center"
                    >
                        <input
                            v-model="selected"
                            type="checkbox"
                            class="form-checkbox"
                            :aria-label="'Seleccionar ' + reference"
                            :value="item.key"
                            :disabled="limitReached && !inSelection"
                        />
                    </label>
                </div>
                <span
                    v-if="issued"
                    class="hidden size-9 shrink-0 place-items-center rounded-[10px] bg-[var(--ui-wash)] text-[var(--ui-ink-2)] @xl:grid"
                >
                    <FileText class="size-[1.125rem]" aria-hidden="true" />
                </span>
                <span v-else class="hidden @lg:inline-flex"
                    ><EntityAvatar :name="supplier"
                /></span>
                <button
                    type="button"
                    class="min-w-0 rounded-lg text-start focus-ring"
                    :aria-controls="detailsId"
                    :aria-expanded="expanded"
                    @click="expanded = !expanded"
                >
                    <span
                        class="block text-[0.875rem] font-semibold tracking-[-0.012em] wrap-anywhere text-[var(--ui-ink)] @3xl:truncate"
                        :title="labels[0]"
                        >{{ labels[0] }}</span
                    >
                    <span
                        class="mt-1 block text-xs wrap-anywhere text-[var(--ui-ink-3)] tabular-nums @3xl:text-[0.78125rem]"
                        >{{ labels[1] }}</span
                    >
                </button>
            </div>
            <div class="min-w-0 @max-3xl:row-start-2">
                <template v-if="!issued">
                    <p
                        class="text-[0.8125rem] font-medium wrap-anywhere @3xl:truncate"
                        :title="reference"
                    >
                        {{ reference }}
                    </p>
                    <p class="mt-0.5 text-[0.78125rem] text-[var(--ui-ink-3)]">
                        {{ displayDate(item.row.date) }}
                    </p>
                </template>
                <template v-else>
                    <p class="text-[0.8125rem] text-[var(--ui-ink-2)]">
                        {{
                            item.agt?.acceptance
                                ? acceptance[item.agt.acceptance]
                                : '—'
                        }}
                    </p>
                    <p class="mt-0.5 text-xs text-[var(--ui-ink-3)]">
                        Comprador
                    </p>
                </template>
            </div>
            <div
                class="min-w-0 text-end wrap-anywhere @max-3xl:col-span-2 @max-3xl:col-start-3 @max-3xl:row-start-1"
            >
                <p class="text-sm font-semibold tabular-nums">
                    {{ money(item.row.gross, item.row.currency) }}
                </p>
                <p
                    v-if="!issued && item.agt?.acceptance"
                    class="mt-1 text-[0.75rem] text-[var(--ui-ink-3)]"
                >
                    {{ acceptance[item.agt.acceptance] }}
                </p>
            </div>
            <div
                class="flex items-center justify-end gap-1 @max-3xl:col-span-2 @max-3xl:col-start-2 @max-3xl:row-start-2"
            >
                <div class="flex min-w-0 flex-col items-end gap-1.5">
                    <StatusBadge
                        v-if="
                            issued ||
                            comparing ||
                            !expense ||
                            item.external.length > 1
                        "
                        :label="item.label"
                        :tone="
                            item.label === 'Confere'
                                ? 'success'
                                : item.label === 'Por comparar'
                                  ? 'neutral'
                                  : 'warning'
                        "
                    />
                    <template
                        v-if="expense && item.agt && item.external.length === 1"
                    >
                        <AppButton
                            v-if="canImport"
                            size="sm"
                            :aria-label="action.description"
                            :variant="inSelection ? 'quiet' : 'outline'"
                            :disabled="limitReached && !inSelection"
                            @click="actOnInvoice"
                        >
                            <component
                                :is="action.icon"
                                class="size-4"
                                aria-hidden="true"
                            />
                            {{ action.label }}
                        </AppButton>
                        <AppButton
                            v-else-if="expense.state === 'imported'"
                            variant="quiet"
                            size="sm"
                            :href="
                                expenses.url({ query: { expense: expense.id } })
                            "
                        >
                            <Check
                                class="size-4 text-[var(--ui-positive)]"
                                aria-hidden="true"
                            />Importada
                            <ArrowUpRight
                                class="size-3.5 max-[400px]:hidden"
                                aria-hidden="true"
                            />
                        </AppButton>
                        <AppButton
                            v-else-if="expense.state === 'conflict'"
                            size="sm"
                            :href="
                                expenses.url({ query: { expense: expense.id } })
                            "
                            >Rever despesa</AppButton
                        >
                        <StatusBadge v-else tone="warning" label="A rever" />
                    </template>
                </div>
            </div>
            <button
                type="button"
                class="grid size-8 place-items-center rounded-lg text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-well)] @max-3xl:col-start-4 @max-3xl:row-start-2"
                :aria-label="'Detalhes de ' + reference"
                :aria-expanded="expanded"
                :aria-controls="detailsId"
                @click="expanded = !expanded"
            >
                <ChevronDown
                    class="size-4 motion-safe:transition-transform"
                    :class="{ 'rotate-180': expanded }"
                    aria-hidden="true"
                />
            </button>
        </div>
        <p
            v-if="reasons.length"
            class="px-1 pb-3 text-[0.8125rem] font-medium wrap-anywhere text-[var(--ui-warning)] @3xl:px-2"
        >
            {{ reasons.join(' · ') }}
        </p>
        <p
            v-if="expense && 'reason' in expense"
            class="px-4 pb-4 text-[0.8125rem] text-[var(--ui-warning)] @3xl:px-2"
        >
            {{ expense.reason }}
        </p>
        <div
            v-show="expanded"
            :id="detailsId"
            class="mx-1 mb-4 space-y-3 rounded-lg bg-[var(--ui-head)] p-4 text-[0.8125rem]/5 text-[var(--ui-ink-2)] @3xl:mx-2"
        >
            <p
                v-if="item.differences.length"
                class="font-semibold text-[var(--ui-warning)]"
            >
                Reveja {{ item.differences.join(' · ') }}
            </p>
            <div
                v-for="(row, i) in item.external"
                :key="'agt' + i"
                class="grid grid-cols-2 gap-3 @2xl:grid-cols-4"
            >
                <div>
                    <p class="mb-1 text-xs text-[var(--ui-ink-3)]">
                        AGT · {{ displayDate(row.date) }}
                    </p>
                    <strong>{{
                        row.status === 'C'
                            ? 'Correcção'
                            : row.status === 'A'
                              ? 'Anulado'
                              : row.status === 'N'
                                ? 'Normal'
                                : 'Estado não disponível'
                    }}</strong>
                </div>
                <div>
                    <p class="mb-1 text-xs text-[var(--ui-ink-3)]">Líquido</p>
                    <strong class="tabular-nums">{{
                        money(row.net, row.currency)
                    }}</strong>
                </div>
                <div>
                    <p class="mb-1 text-xs text-[var(--ui-ink-3)]">
                        {{ issued ? 'IVA' : 'Impostos' }}
                    </p>
                    <strong class="tabular-nums">{{
                        money(row.tax, row.currency)
                    }}</strong>
                </div>
                <div>
                    <p class="mb-1 text-xs text-[var(--ui-ink-3)]">Total</p>
                    <strong class="tabular-nums">{{
                        money(row.gross, row.currency)
                    }}</strong>
                </div>
            </div>
            <p v-for="(row, i) in item.internal" :key="'local' + i">
                {{ issued ? 'Facturac' : 'Compras' }} ·
                {{ displayDate(row.date) }} ·
                <template v-if="issued"
                    >Líquido {{ money(row.net, row.currency) }} · IVA
                    {{ money(row.tax, row.currency) }} ·
                </template>
                Total {{ money(row.gross, row.currency) }}
            </p>
            <InboxLines
                v-if="
                    expanded &&
                    !failed &&
                    item.external.length === 1 &&
                    item.agt?.lines?.length
                "
                :row="item.agt"
                class="my-4"
            />
            <p v-if="!issued && item.agt?.supplier">
                {{
                    item.agt.supplierName
                        ? 'Nome do fornecedor consultado no cadastro da AGT.'
                        : expense?.supplierLabel
                          ? 'Nome guardado na lista de fornecedores. A consulta do NIF na AGT não devolveu o nome.'
                          : 'Nome indisponível no cadastro da AGT. Confira o NIF do fornecedor.'
                }}
            </p>
            <p v-if="item.candidate">
                O número, o tipo, a data, o total e a moeda coincidem com uma
                compra. Confira o NIF {{ item.candidate.supplier }} da sua lista
                com o emitente no Portal do Contribuinte. A sugestão ainda está
                por conferir.
            </p>
            <p v-if="item.agt?.references?.length">
                Notas associadas · {{ item.agt.references.join(', ') }}
            </p>
            <p v-if="item.agt?.payments?.length">
                Recibos associados · {{ item.agt.payments.join(', ') }}
            </p>
            <p v-if="item.label === 'Só na AGT' && issued">
                Pode ser uma venda de outro programa. Confirme a origem antes de
                tomar qualquer medida.
            </p>
            <template
                v-if="
                    item.agt && !failed && item.external.length === 1 && company
                "
            >
                <p
                    v-if="item.agt.history?.changes.length"
                    class="text-[var(--ui-warning)]"
                >
                    Mudou · {{ item.agt.history.changes.join(' · ') }}
                </p>
                <div class="flex flex-wrap items-center gap-2 pt-1.5">
                    <AppButton size="sm" @click="emit('lookup', item.agt)"
                        ><FileText class="size-4" aria-hidden="true" />Consultar
                        detalhe</AppButton
                    >
                    <InboxItems
                        v-if="!issued && expense?.state === 'imported'"
                        :row="item.agt"
                        :company="company"
                    />
                    <InboxDecision
                        v-if="!issued"
                        :company="company"
                        :row="item.agt"
                    />
                    <InboxSave
                        v-if="item.agt.history"
                        :company="company"
                        :history="item.agt.history"
                        @saved="emit('saved', item.row, $event)"
                    />
                </div>
            </template>
            <p v-if="!item.agt">
                Confira o período e o estado do pedido antes de repetir qualquer
                operação.
            </p>
        </div>
    </article>
</template>
