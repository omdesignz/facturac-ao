<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowUpRight,
    Check,
    Copy,
    Link2,
    Warehouse,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SelectInput from '@/components/SelectInput.vue';
import SupplyPicker from '@/components/SupplyPicker.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { displayDate } from '@/lib/dates';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import {
    compareSources,
    price,
    quantity,
    toPurchase,
    variation,
} from '@/lib/supply';
import type { ItemOption, Kind, Level, Source } from '@/lib/supply';
import { index as catalogue } from '@/routes/catalogue';
import { index as stock } from '@/routes/stock';
import { index, items, link } from '@/routes/supply';
import type { Register } from '@/types/register';

interface Purchase {
    id: string;
    date: string;
    supplier: string;
    expense: string;
    type: string;
    number: string;
    currency: string;
    base: number;
    pack: number;
    quantity: number;
    net: number;
    received: string | null;
}
const props = defineProps<{
    company: string;
    today: string;
    recentFrom: string;
    item: {
        id: string;
        name: string;
        unit: string;
        type: Kind;
        catalogue: {
            code: string;
            active: boolean;
            tracked: boolean;
            hasThreshold: boolean;
        } | null;
    };
    levels: Level[];
    place: string | null;
    currency: string;
    offers: Source[];
    options: ItemOption[] | null;
    history: Register<Purchase>;
}>();
const currencies = computed(() =>
    Array.from(new Set(props.offers.map((row) => row.currency))),
);
const active = ref(
    currencies.value.includes(props.currency)
        ? props.currency
        : (currencies.value[0] ?? props.currency),
);
const place = ref(
    props.levels.find((l) => l.id === props.place)?.id ??
        props.levels[0]?.id ??
        '',
);
const level = computed(() => props.levels.find((l) => l.id === place.value));
const target = ref('');
const normalized = computed(() =>
    level.value?.threshold !== null && level.value?.threshold !== undefined
        ? BigInt(level.value.threshold)
        : null,
);
const exampleTarget = computed(() => {
    if (!level.value?.low || !normalized.value) {
        return '';
    }

    const n = 2n * normalized.value;

    if (n > 100000000n * 10n ** BigInt(level.value.scale)) {
        return '';
    }

    return quantity(n, level.value.scale, false).replace('.', ',');
});
watch(
    level,
    () => {
        target.value = exampleTarget.value;
    },
    { immediate: true },
);
const needed = computed(() => toPurchase(target.value, level.value));
const rows = computed(() =>
    compareSources(
        props.offers,
        active.value,
        needed.value,
        props.recentFrom,
        props.today,
    ),
);
const recent = computed(() => rows.value.filter((row) => row.recent));
const best = computed(() => {
    if (!needed.value || recent.value.length < 2) {
        return null;
    }

    const c = recent.value[0].budget?.total;

    return c && c !== recent.value[1].budget?.total ? c : null;
});
const gain = computed(() => {
    if (!best.value || !recent.value[1]?.budget) {
        return null;
    }

    return recent.value[1].budget.total - best.value;
});
const supplierCount = computed(
    () => new Set(rows.value.map((row) => row.source.id)).size,
);
const money = (n: number | bigint) => displayMoney(n, active.value);
const linkOpen = ref(false);
const chosen = ref<ItemOption | null>(null);
const assign = useForm({
    company: props.company,
    catalogue: '',
    confirmed: false,
});
function openLink() {
    chosen.value = null;
    assign.reset();
    assign.clearErrors();
    linkOpen.value = true;
}
function attach() {
    if (!chosen.value || !assign.confirmed || assign.processing) {
        return;
    }

    assign.catalogue = chosen.value.id;
    assign.put(link.url(props.item.id), {
        preserveScroll: true,
        onSuccess: () => {
            linkOpen.value = false;
        },
    });
}
const message = ref('');
const recipient = ref('');
const copied = ref('');
const field = ref<HTMLTextAreaElement>();
function requestQuote(row: (typeof rows.value)[number]) {
    recipient.value = row.source.name || 'NIF ' + row.source.nif;
    const count = row.budget?.packages;
    const pack = quantity(row.source.pack) + ' ' + props.item.unit;
    const wanted = count
        ? String(count) +
          (count === 1n ? ' embalagem de ' : ' embalagens de ') +
          pack
        : row.budget
          ? quantity(row.budget.base) + ' ' + props.item.unit
          : row.source.pack !== 1000
            ? 'embalagem de ' + pack
            : '';
    copied.value = '';
    message.value =
        'Bom dia. Podem confirmar o preço e a disponibilidade de ' +
        props.item.name +
        (wanted ? ' (' + wanted + ')' : '') +
        '? Agradeço que indiquem o prazo de entrega, os impostos e outros custos aplicáveis. Obrigado.';
}
async function copy() {
    try {
        await navigator.clipboard.writeText(message.value);
        copied.value = 'Copiado';
    } catch {
        field.value?.focus();
        field.value?.select();
        copied.value = 'Seleccione o texto e copie-o.';
    }
}
</script>
<template>
    <AppLayout>
        <Head :title="item.name + ' · Preços de compra'" />
        <div
            class="page-shell space-y-7 px-4 pt-5 pb-14 sm:px-6 lg:px-8 lg:pt-7"
        >
            <header>
                <Link
                    :href="index.url()"
                    class="inline-flex items-center gap-1.5 rounded text-[0.8125rem] font-medium text-[var(--ui-ink-3)] focus-ring hover:text-[var(--ui-ink)]"
                    ><ArrowLeft class="size-3.5" aria-hidden="true" />Preços de
                    compra</Link
                >
                <div
                    class="mt-4 flex flex-wrap items-center justify-between gap-4"
                >
                    <div class="min-w-0">
                        <h1 class="wrap-anywhere">{{ item.name }}</h1>
                        <p
                            class="mt-1.5 text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-3)]"
                        >
                            {{
                                item.type === 'service' ? 'Serviço' : 'Produto'
                            }}
                            · {{ item.unit
                            }}<template v-if="item.catalogue">
                                · {{ item.catalogue.code }}</template
                            >
                            · {{ supplierCount }}
                            {{
                                supplierCount === 1
                                    ? 'fornecedor'
                                    : 'fornecedores'
                            }}
                            em {{ active }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <SelectInput
                            v-if="currencies.length > 1"
                            v-model="active"
                            aria-label="Moeda"
                            :options="
                                currencies.map((code) => ({
                                    value: code,
                                    label: code,
                                }))
                            "
                        />
                        <AppButton v-if="options !== null" @click="openLink"
                            ><Link2 class="size-4" aria-hidden="true" />Ligar ao
                            catálogo</AppButton
                        >
                        <AppButton
                            v-else-if="item.catalogue?.tracked"
                            :href="
                                stock.url({
                                    query: {
                                        search: item.catalogue.code,
                                        establishment: place || undefined,
                                    },
                                })
                            "
                            ><Warehouse class="size-4" aria-hidden="true" />Ver
                            stock</AppButton
                        >
                    </div>
                </div>
                <p
                    v-if="item.catalogue && !item.catalogue.active"
                    class="mt-2 text-[0.8125rem] text-[var(--ui-warning)]"
                >
                    O registo do catálogo mudou ou foi desactivado. Confirme a
                    unidade antes de usar este histórico.
                </p>
            </header>
            <section
                class="space-y-4 rounded-xl border border-[var(--ui-hairline)] px-4 py-4 sm:px-5 sm:py-5"
                aria-label="Simular compra"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-baseline gap-2">
                        <h2 class="text-[0.9375rem] font-semibold">
                            {{
                                level
                                    ? 'Planear reposição'
                                    : 'Calcular uma compra'
                            }}
                        </h2>
                        <span
                            v-if="level?.low"
                            class="text-xs font-medium text-[var(--ui-warning)]"
                            >{{
                                normalized !== null &&
                                BigInt(level.units) < normalized
                                    ? 'Abaixo do mínimo'
                                    : 'Stock no mínimo'
                            }}</span
                        >
                    </div>
                    <SelectInput
                        v-if="levels.length > 1"
                        v-model="place"
                        class="w-56 max-sm:w-full"
                        aria-label="Estabelecimento"
                        size="sm"
                        :options="
                            levels.map((l) => ({ label: l.name, value: l.id }))
                        "
                    />
                    <p
                        v-else-if="level"
                        class="text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-2)]"
                    >
                        {{ level.name }}
                    </p>
                </div>
                <div
                    class="grid items-end gap-x-4 gap-y-4"
                    :class="
                        level
                            ? 'grid-cols-2 lg:grid-cols-4'
                            : 'sm:grid-cols-[minmax(12rem,16rem)_auto]'
                    "
                >
                    <template v-if="level">
                        <div>
                            <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                                Disponível
                            </p>
                            <p
                                class="mt-2 text-xl font-semibold tracking-tight wrap-anywhere tabular-nums"
                            >
                                {{ quantity(level.units, level.scale) }}
                                <span
                                    class="text-sm font-normal text-[var(--ui-ink-3)]"
                                    >{{ item.unit }}</span
                                >
                            </p>
                        </div>
                        <div>
                            <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                                Mínimo
                            </p>
                            <p
                                class="mt-2 text-xl font-semibold tracking-tight wrap-anywhere tabular-nums"
                            >
                                {{
                                    level.threshold !== null
                                        ? quantity(level.threshold, level.scale)
                                        : '—'
                                }}
                                <span
                                    class="text-sm font-normal text-[var(--ui-ink-3)]"
                                    >{{ item.unit }}</span
                                >
                            </p>
                        </div>
                    </template>
                    <FormField
                        for="target"
                        :label="level ? 'Repor até' : 'Quantidade a comparar'"
                    >
                        <div class="relative">
                            <DecimalInput
                                :scale="3"
                                id="target"
                                v-model="target"
                                class="pe-14! tabular-nums"
                                placeholder="0"
                                maxlength="13"
                            />
                            <span
                                class="pointer-events-none absolute inset-y-0 end-3 flex max-w-12 items-center overflow-hidden text-xs text-[var(--ui-ink-3)]"
                                >{{ item.unit }}</span
                            >
                        </div>
                    </FormField>
                    <div v-if="level" role="status" class="pb-0.5">
                        <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            A comprar
                        </p>
                        <p
                            class="mt-2 text-xl font-semibold tracking-tight wrap-anywhere tabular-nums"
                        >
                            {{ needed !== null ? quantity(needed) : '—' }}
                            <span
                                class="text-sm font-normal text-[var(--ui-ink-3)]"
                                >{{ item.unit }}</span
                            >
                        </p>
                    </div>
                    <p
                        v-else
                        class="max-w-lg pb-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        Indique a quantidade para comparar os custos com base
                        nos últimos preços pagos.
                    </p>
                </div>
                <p
                    v-if="target && needed === null"
                    role="alert"
                    class="text-[0.8125rem] text-[var(--ui-warning)]"
                >
                    Indique uma quantidade positiva com até três casas decimais.
                </p>
                <p
                    v-else-if="needed === 0n"
                    role="status"
                    class="text-[0.8125rem] text-[var(--ui-ink-2)]"
                >
                    Já tem esta quantidade disponível.
                </p>
                <p
                    v-else-if="exampleTarget && target === exampleTarget"
                    class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                >
                    Usámos o dobro do mínimo como exemplo. Ajuste o objectivo
                    sem alterar o stock.
                </p>
                <p
                    v-else-if="
                        item.catalogue?.tracked && !item.catalogue.hasThreshold
                    "
                    class="text-[0.8125rem] text-[var(--ui-ink-2)]"
                >
                    Para receber alertas, defina o mínimo deste produto no
                    <Link
                        class="font-medium underline"
                        :href="
                            catalogue.url({
                                query: { search: item.catalogue.code },
                            })
                        "
                        >catálogo</Link
                    >.
                </p>
            </section>
            <section aria-labelledby="alternatives">
                <div
                    class="flex flex-wrap items-baseline justify-between gap-2"
                >
                    <h2 id="alternatives" class="text-base font-semibold">
                        Comparar fornecedores
                    </h2>
                    <p
                        v-if="gain"
                        role="status"
                        class="text-[0.8125rem] font-medium text-[var(--ui-positive)]"
                    >
                        Menos {{ money(gain) }} face à segunda opção
                    </p>
                </div>
                <p class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                    Últimos preços sem impostos, após descontos. A estimativa
                    considera embalagens inteiras. A recomendação usa apenas
                    compras dos últimos 90 dias.
                </p>
                <div
                    aria-hidden="true"
                    class="mt-4 hidden grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)_minmax(0,1fr)_7rem] gap-4 border-y border-[var(--ui-hairline)] py-2.5 text-xs font-medium text-[var(--ui-ink-3)] lg:grid"
                >
                    <span>Fornecedor e embalagem</span
                    ><span class="text-right">Preço por {{ item.unit }}</span
                    ><span class="text-right">{{
                        needed ? 'Custo estimado' : 'Média ponderada'
                    }}</span>
                </div>
                <ul
                    class="divide-y divide-[var(--ui-hairline)] border-b border-[var(--ui-hairline)] max-lg:mt-3 max-lg:border-t"
                >
                    <li
                        v-for="{ source, budget, recent: isRecent } in rows"
                        :key="
                            source.id +
                            '-' +
                            source.pack +
                            '-' +
                            source.currency
                        "
                        class="grid grid-cols-2 items-start gap-x-4 gap-y-3 py-5 text-sm lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)_minmax(0,1fr)_7rem]"
                    >
                        <div
                            class="flex min-w-0 items-start gap-3 max-lg:col-span-2"
                        >
                            <EntityAvatar :name="source.name" />
                            <div class="min-w-0 wrap-anywhere">
                                <p class="font-semibold">
                                    {{ source.name || 'NIF ' + source.nif }}
                                </p>
                                <p
                                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)]"
                                >
                                    {{
                                        source.pack === 1000
                                            ? 'Por ' + item.unit
                                            : 'Embalagem de ' +
                                              quantity(source.pack) +
                                              ' ' +
                                              item.unit
                                    }}
                                    · {{ source.count }}
                                    {{
                                        source.count === 1
                                            ? 'compra'
                                            : 'compras'
                                    }}
                                </p>
                                <Link
                                    :href="items.url(source.last.expense)"
                                    class="mt-1 inline-flex items-center gap-1 text-xs text-[var(--ui-ink-3)] hover:underline"
                                    >{{ displayDate(source.last.date)
                                    }}<ArrowUpRight
                                        class="size-3"
                                        aria-hidden="true"
                                /></Link>
                            </div>
                        </div>
                        <div
                            class="min-w-0 space-y-1 tabular-nums lg:text-right"
                        >
                            <p class="text-xs text-[var(--ui-ink-3)] lg:hidden">
                                Preço por {{ item.unit }}
                            </p>
                            <p class="font-medium wrap-anywhere">
                                {{ price(source.last, active) }}
                            </p>
                            <p
                                v-if="source.previous"
                                class="text-xs/5 text-[var(--ui-ink-2)]"
                            >
                                {{ variation(source.last, source.previous) }}
                                face à anterior
                            </p>
                            <p
                                v-if="budget"
                                class="text-xs wrap-anywhere text-[var(--ui-ink-3)]"
                            >
                                Média de {{ price(source, active) }}
                            </p>
                        </div>
                        <div class="min-w-0 space-y-1 text-right tabular-nums">
                            <p class="text-xs text-[var(--ui-ink-3)] lg:hidden">
                                {{
                                    budget
                                        ? 'Custo estimado'
                                        : 'Média ponderada'
                                }}
                            </p>
                            <p class="font-semibold wrap-anywhere">
                                {{
                                    budget
                                        ? budget.total === 0n
                                            ? '< ' + money(1)
                                            : money(budget.total)
                                        : price(source, active)
                                }}
                            </p>
                            <p
                                v-if="budget"
                                class="text-xs/5 wrap-anywhere text-[var(--ui-ink-2)]"
                            >
                                <template v-if="budget.packages"
                                    >{{ budget.packages }} ×
                                    {{ quantity(source.pack) }} · </template
                                >{{ quantity(budget.base) }} {{ item.unit }}
                            </p>
                            <p
                                v-if="!isRecent"
                                class="text-xs font-medium text-[var(--ui-warning)]"
                            >
                                Confirmar preço
                            </p>
                            <p
                                v-else-if="best && budget?.total === best"
                                class="inline-flex items-center gap-1 text-xs font-medium text-[var(--ui-positive)]"
                            >
                                <Check
                                    class="size-3.5"
                                    aria-hidden="true"
                                />Menor custo
                            </p>
                        </div>
                        <AppButton
                            class="max-lg:col-span-2 lg:justify-self-end"
                            size="sm"
                            :aria-label="
                                'Pedir preço a ' + (source.name || source.nif)
                            "
                            @click="
                                requestQuote({
                                    source,
                                    budget,
                                    recent: isRecent,
                                })
                            "
                            >Pedir preço</AppButton
                        >
                    </li>
                </ul>
                <p class="mt-3 text-xs/5 text-[var(--ui-ink-3)]">
                    Os valores vêm do histórico de compras. Confirme a
                    disponibilidade, o preço actual e a entrega com o
                    fornecedor.
                </p>
            </section>
            <section aria-labelledby="history">
                <h2 id="history" class="mb-3 text-base font-semibold">
                    Histórico de compras
                    <span
                        v-if="currencies.length > 1"
                        class="ml-1 text-[0.8125rem] font-normal text-[var(--ui-ink-3)]"
                        >Todas as moedas</span
                    >
                </h2>
                <ul
                    class="divide-y divide-[var(--ui-hairline)] border-y border-[var(--ui-hairline)]"
                >
                    <li v-for="line in history.data" :key="line.id">
                        <Link
                            :href="items.url(line.expense)"
                            class="grid items-center gap-3 py-3.5 text-sm focus-ring hover:bg-[var(--ui-wash)] sm:grid-cols-[minmax(0,1fr)_auto]"
                        >
                            <div class="min-w-0 wrap-anywhere">
                                <p class="font-medium">{{ line.supplier }}</p>
                                <p
                                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    {{ displayDate(line.date) }} ·
                                    {{ purchaseReference(line)
                                    }}<template v-if="line.received">
                                        · {{ line.received }}</template
                                    >
                                </p>
                            </div>
                            <div
                                class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 tabular-nums sm:block sm:text-right"
                            >
                                <p class="font-medium">
                                    {{ displayMoney(line.net, line.currency) }}
                                </p>
                                <p
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)] sm:mt-1"
                                >
                                    {{ quantity(line.base) }} {{ item.unit }} ·
                                    {{ price(line, line.currency) }} /
                                    {{ item.unit }}
                                </p>
                            </div>
                        </Link>
                    </li>
                </ul>
                <RegisterFooter :page="history" />
            </section>
            <RecordDialog
                :open="linkOpen"
                title="Ligar ao catálogo"
                :description="
                    'Escolha o registo de ' +
                    item.name +
                    ' em ' +
                    item.unit +
                    '. A ligação não altera preços de venda nem dá entrada no stock.'
                "
                @close="!assign.processing && (linkOpen = false)"
            >
                <form
                    v-if="options && linkOpen"
                    class="space-y-5 text-sm"
                    @submit.prevent="attach"
                >
                    <SupplyPicker
                        v-model="chosen"
                        :choices="options"
                        :company="company"
                        :supply="item.id"
                        :disabled="assign.processing"
                        @update:model-value="assign.confirmed = false"
                    />
                    <label v-if="chosen" class="flex items-start gap-2.5"
                        ><input
                            type="checkbox"
                            class="form-checkbox mt-0.5 shrink-0"
                            v-model="assign.confirmed"
                            :disabled="assign.processing"
                        />Confirmei que se trata do mesmo artigo e da mesma
                        unidade. A ligação aplica-se ao histórico deste
                        artigo.</label
                    >
                    <p
                        v-if="Object.keys(assign.errors).length"
                        role="alert"
                        class="text-[var(--ui-critical)]"
                    >
                        {{ Object.values(assign.errors)[0] }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <AppButton
                            variant="quiet"
                            :disabled="assign.processing"
                            @click="linkOpen = false"
                            >Cancelar</AppButton
                        >
                        <AppButton
                            type="submit"
                            variant="ink"
                            :disabled="
                                !chosen ||
                                !assign.confirmed ||
                                assign.processing
                            "
                            >Confirmar ligação</AppButton
                        >
                    </div>
                </form>
            </RecordDialog>
            <RecordDialog
                :open="!!message"
                title="Pedido de cotação"
                description="Copie o texto para enviar pelo canal que preferir. A Facturac não contacta o fornecedor."
                @close="message = ''"
            >
                <FormField for="quote-request" :label="recipient">
                    <textarea
                        ref="field"
                        id="quote-request"
                        :value="message"
                        readonly
                        rows="5"
                        class="form-input min-h-32 resize-y text-sm/6"
                    />
                </FormField>
                <div class="mt-5 flex flex-wrap items-center justify-end gap-2">
                    <p v-if="copied" role="status" class="me-auto text-sm">
                        {{ copied }}
                    </p>
                    <AppButton variant="quiet" @click="message = ''"
                        >Fechar</AppButton
                    >
                    <AppButton variant="ink" @click="copy"
                        ><Copy class="size-4" aria-hidden="true" />Copiar
                        texto</AppButton
                    >
                </div>
            </RecordDialog>
        </div>
    </AppLayout>
</template>
