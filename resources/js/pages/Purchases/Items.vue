<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowDownToLine,
    ArrowLeft,
    ChartNoAxesColumn,
    ChevronRight,
    PackageOpen,
    Plus,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ExpenseItemForm from '@/components/ExpenseItemForm.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { displayDate } from '@/lib/dates';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import type { Supplier } from '@/lib/purchases';
import { price, quantity } from '@/lib/supply';
import type { Line, ItemOption, Suggestion } from '@/lib/supply';
import { show as payable } from '@/routes/payables';
import { index, receive, remove, show } from '@/routes/supply';

const props = defineProps<{
    company: string;
    expense: {
        id: string;
        number: string;
        type: string;
        currency: string;
        date: string;
        net: number;
        remaining: number;
        revision: number;
        supplier: Supplier;
    };
    lines: Line[];
    places: { id: string; name: string }[];
    suggestions: Suggestion[];
    options: ItemOption[];
}>();
const editor = ref<InstanceType<typeof ExpenseItemForm>>();
const receiving = ref<Line | null>(null);
const stock = useForm({
    company: props.company,
    revision: 0,
    confirmed: false,
    catalogue: '',
    establishment: '',
});
const deletion = useForm({
    company: props.company,
    revision: 0,
    confirmed: false,
});
const nextPosition = computed(() => {
    const unavailable = new Set(
        [...props.lines, ...props.suggestions].map((row) => row.position),
    );
    let n = 1;

    while (unavailable.has(n)) {
        n++;
    }

    return n;
});
const money = (value: number) => displayMoney(value, props.expense.currency);
const reference = computed(() => purchaseReference(props.expense));
function openEntry(line: Line) {
    if (!line.receive || line.received) {
        return;
    }

    stock.clearErrors();
    stock.reset();
    stock.revision = props.expense.revision;
    stock.company = props.company;
    stock.catalogue = line.receive;
    receiving.value = line;
}
function confirmEntry() {
    if (
        !receiving.value ||
        !stock.establishment ||
        !stock.confirmed ||
        stock.processing ||
        props.expense.revision !== stock.revision
    ) {
        return;
    }

    stock.post(receive.url([props.expense.id, receiving.value.id]), {
        preserveScroll: true,
        onSuccess: () => {
            receiving.value = null;
        },
    });
}
async function removeLine(line: Line) {
    if (deletion.processing || line.received) {
        return;
    }

    const revision = props.expense.revision;

    if (
        !(await confirmAction({
            title: 'Remover a associação?',
            message:
                line.name +
                ' deixará de contar para o histórico de preços desta compra. O total da despesa não muda.',
            confirmLabel: 'Remover associação',
            tone: 'danger',
        }))
    ) {
        return;
    }

    deletion.company = props.company;
    deletion.revision = revision;
    deletion.confirmed = true;
    deletion.delete(remove.url([props.expense.id, line.id]), {
        preserveScroll: true,
    });
}
watch([() => props.company, () => props.expense.id], () => {
    receiving.value = null;
    stock.cancel();
    deletion.cancel();
});
</script>
<template>
    <AppLayout>
        <Head title="Artigos da despesa" />
        <div class="page-shell pb-14">
            <TitleBar section="Compras" title="Artigos da despesa">
                <template #actions>
                    <AppButton
                        :href="payable.url(expense.id)"
                        class="max-md:grow"
                        ><ArrowLeft
                            class="size-4"
                            aria-hidden="true"
                        />Conta</AppButton
                    >
                    <AppButton
                        :href="
                            index.url({
                                query: { supplier: expense.supplier.id },
                            })
                        "
                        class="max-md:grow"
                        ><ChartNoAxesColumn
                            class="size-4"
                            aria-hidden="true"
                        />Preços</AppButton
                    >
                </template>
            </TitleBar>
            <div class="space-y-7 px-4 sm:px-6 lg:px-8">
                <section
                    class="flex flex-wrap justify-between gap-5 border-y border-[var(--ui-hairline)] py-5"
                >
                    <div class="min-w-0">
                        <p
                            class="text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-3)]"
                        >
                            {{ reference }} · {{ displayDate(expense.date) }}
                        </p>
                        <h2
                            class="mt-1 text-[1.125rem] font-semibold tracking-tight wrap-anywhere"
                        >
                            {{ expense.supplier.name || expense.supplier.nif }}
                        </h2>
                    </div>
                    <dl class="flex flex-wrap gap-x-9 gap-y-3">
                        <div>
                            <dt class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                                Total sem impostos
                            </dt>
                            <dd
                                class="mt-1 text-lg font-semibold tracking-tight tabular-nums"
                            >
                                {{ money(expense.net) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                                Por associar
                            </dt>
                            <dd
                                class="mt-1 text-lg font-semibold tracking-tight tabular-nums"
                            >
                                {{ money(expense.remaining) }}
                            </dd>
                        </div>
                    </dl>
                </section>
                <section v-if="suggestions.length">
                    <h2 class="text-base font-semibold">Linhas da Caixa AGT</h2>
                    <p class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]">
                        Confirme o artigo e as unidades. As sugestões só entram
                        no histórico depois de as associar.
                    </p>
                    <ul
                        class="mt-4 divide-y divide-[var(--ui-hairline)] rounded-lg border border-[var(--ui-hairline)] px-4"
                    >
                        <li
                            v-for="suggestion in suggestions"
                            :key="suggestion.position"
                            class="flex flex-wrap items-center gap-3 py-4"
                        >
                            <div
                                class="min-w-0 basis-full text-sm wrap-anywhere sm:flex-1"
                            >
                                <p class="font-medium">
                                    {{ suggestion.position }} ·
                                    {{
                                        suggestion.description ||
                                        suggestion.code
                                    }}
                                </p>
                                <p
                                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    {{ quantity(suggestion.quantity) }}
                                    {{ suggestion.unit
                                    }}<template v-if="suggestion.match">
                                        · Compra anterior de
                                        {{ suggestion.match.name }}</template
                                    >
                                </p>
                            </div>
                            <span class="text-sm font-medium tabular-nums">{{
                                money(suggestion.net)
                            }}</span>
                            <AppButton
                                size="sm"
                                class="ms-auto"
                                @click="editor?.begin(suggestion)"
                                >Rever linha<ChevronRight
                                    class="size-3.5"
                                    aria-hidden="true"
                            /></AppButton>
                        </li>
                    </ul>
                </section>
                <section>
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <h2 class="text-base font-semibold">
                            Artigos associados
                            <span
                                class="ms-1 text-[var(--ui-ink-3)] tabular-nums"
                                >{{ lines.length }}</span
                            >
                        </h2>
                        <AppButton
                            v-if="expense.remaining > 0 && lines.length < 250"
                            :variant="suggestions.length ? 'outline' : 'ink'"
                            @click="editor?.begin()"
                            ><Plus class="size-4" aria-hidden="true" />Adicionar
                            linha</AppButton
                        >
                    </div>
                    <p
                        v-if="Object.keys(deletion.errors).length"
                        role="alert"
                        class="my-3 text-sm text-[var(--ui-critical)]"
                    >
                        {{ Object.values(deletion.errors)[0] }}
                    </p>
                    <EmptyState
                        class="mt-4"
                        v-if="!lines.length && !suggestions.length"
                        :icon="PackageOpen"
                        title="O que comprou a este fornecedor?"
                        description="Use a factura original para indicar a quantidade, o tamanho da embalagem e o valor sem impostos. Pode também registar serviços. Associar uma linha não altera o stock."
                    />
                    <ul
                        v-else-if="lines.length"
                        class="mt-4 divide-y divide-[var(--ui-hairline)] border-y border-[var(--ui-hairline)]"
                    >
                        <li
                            v-for="line in lines"
                            :key="line.id"
                            class="grid items-center gap-x-6 gap-y-3 py-4 text-sm lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)_auto]"
                        >
                            <div class="min-w-0">
                                <Link
                                    :href="show.url(line.item)"
                                    class="font-semibold wrap-anywhere hover:underline"
                                    >{{ line.name }}</Link
                                >
                                <p
                                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    Linha {{ line.position }} ·
                                    {{
                                        line.source === 'manual'
                                            ? 'Registo manual'
                                            : 'Caixa AGT'
                                    }}
                                    · {{ money(line.net) }}
                                </p>
                            </div>
                            <div
                                class="flex flex-wrap items-baseline justify-between gap-2 tabular-nums lg:block"
                            >
                                <p class="font-medium">
                                    {{ price(line, expense.currency) }} /
                                    {{ line.unit }}
                                </p>
                                <p
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)] lg:mt-1"
                                >
                                    <template v-if="line.pack !== 1000"
                                        >{{ quantity(line.quantity) }} ×
                                        {{ quantity(line.pack) }} = </template
                                    >{{ quantity(line.base) }} {{ line.unit }}
                                </p>
                            </div>
                            <div
                                class="flex max-w-full flex-wrap items-center gap-2 lg:justify-end"
                            >
                                <AppButton size="sm" :href="show.url(line.item)"
                                    >Comparar</AppButton
                                >
                                <span
                                    v-if="line.received"
                                    class="text-[0.8125rem] text-[var(--ui-positive)]"
                                    >Recebido · {{ line.place }} ·
                                    {{ displayDate(line.received) }}</span
                                >
                                <template v-else>
                                    <AppButton
                                        v-if="line.receive"
                                        size="sm"
                                        @click="openEntry(line)"
                                        ><ArrowDownToLine
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />Dar entrada</AppButton
                                    >
                                    <span
                                        v-else-if="line.blocked"
                                        class="max-w-56 text-xs text-[var(--ui-ink-3)]"
                                        >{{ line.blocked }}</span
                                    >
                                    <AppButton
                                        size="xs"
                                        variant="quiet"
                                        :disabled="deletion.processing"
                                        :aria-label="
                                            'Remover associação de ' + line.name
                                        "
                                        @click="removeLine(line)"
                                        ><Trash2
                                            class="size-3.5"
                                            aria-hidden="true"
                                    /></AppButton>
                                </template>
                            </div>
                        </li>
                    </ul>
                </section>
                <ExpenseItemForm
                    ref="editor"
                    :company="company"
                    :expense="expense.id"
                    :currency="expense.currency"
                    :revision="expense.revision"
                    :remaining="expense.remaining"
                    :choices="options"
                    :next-position="nextPosition"
                />
                <RecordDialog
                    :open="!!receiving"
                    eyebrow="Inventário · Entrada por compra"
                    title="Confirmar recepção"
                    description="Esta entrada altera a quantidade e o custo médio no local seleccionado."
                    @close="!stock.processing && (receiving = null)"
                >
                    <form
                        v-if="receiving"
                        class="space-y-5 text-sm"
                        @submit.prevent="confirmEntry"
                    >
                        <div
                            class="space-y-1 rounded-lg bg-[var(--ui-wash)] px-4 py-3"
                        >
                            <h3 class="font-semibold wrap-anywhere">
                                {{ receiving.name }}
                            </h3>
                            <p class="tabular-nums">
                                {{ quantity(receiving.base) }}
                                {{ receiving.unit }} ·
                                {{ price(receiving, expense.currency) }} /
                                {{ receiving.unit }}
                            </p>
                            <p class="wrap-anywhere text-[var(--ui-ink-2)]">
                                {{ reference }} · {{ money(receiving.net) }} sem
                                impostos
                            </p>
                        </div>
                        <FormField
                            v-if="places.length"
                            for="stock-place"
                            label="Local de entrada"
                        >
                            <SelectInput
                                id="stock-place"
                                v-model="stock.establishment"
                                :options="
                                    places.map((p) => ({
                                        value: p.id,
                                        label: p.name,
                                    }))
                                "
                                placeholder="Escolha o estabelecimento"
                                :disabled="stock.processing"
                            />
                        </FormField>
                        <p v-else role="alert">
                            Active um estabelecimento antes de receber o artigo.
                        </p>
                        <label
                            class="flex cursor-pointer items-start gap-3 text-sm/5"
                            ><input
                                type="checkbox"
                                class="form-checkbox mt-0.5 shrink-0"
                                v-model="stock.confirmed"
                                :disabled="stock.processing"
                            /><span
                                >Recebi esta quantidade e confirmei que ainda
                                não foi registada no stock.</span
                            ></label
                        >
                        <p
                            v-if="stock.revision !== expense.revision"
                            role="alert"
                            class="text-[var(--ui-warning)]"
                        >
                            A despesa mudou. Feche e volte a conferir.
                        </p>
                        <p
                            v-else-if="Object.keys(stock.errors).length"
                            role="alert"
                            class="text-[var(--ui-critical)]"
                        >
                            {{ Object.values(stock.errors)[0] }}
                        </p>
                        <div class="flex flex-wrap justify-end gap-2">
                            <AppButton
                                variant="quiet"
                                :disabled="stock.processing"
                                @click="receiving = null"
                                >Cancelar</AppButton
                            >
                            <AppButton
                                type="submit"
                                variant="ink"
                                :disabled="
                                    !stock.confirmed ||
                                    !stock.establishment ||
                                    stock.processing ||
                                    stock.revision !== expense.revision
                                "
                                >{{
                                    stock.processing
                                        ? 'A registar…'
                                        : 'Registar entrada'
                                }}</AppButton
                            >
                        </div>
                    </form>
                </RecordDialog>
            </div>
        </div>
    </AppLayout>
</template>
