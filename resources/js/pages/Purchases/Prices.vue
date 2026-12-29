<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ChevronRight,
    PackageOpen,
    ReceiptText,
    Search,
    Store,
} from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { displayDate } from '@/lib/dates';
import type { Supplier } from '@/lib/purchases';
import { price } from '@/lib/supply';
import type { Cost, Kind } from '@/lib/supply';
import { useRegisterSearch } from '@/lib/use-register-search';
import { index as expenses } from '@/routes/expenses';
import { index as suppliers } from '@/routes/suppliers';
import { index, show } from '@/routes/supply';
import type { Register } from '@/types/register';

interface Group {
    id: string;
    name: string;
    unit: string;
    type: Kind;
    low: number;
    suppliers: number;
    invoices: number;
    last: (Cost & { date: string; supplier: string; currency: string })[];
}
const props = defineProps<{
    search: string;
    filter: string;
    place: string | null;
    supplier: Supplier | null;
    places: { id: string; name: string }[];
    rows: Register<Group>;
}>();
const term = ref(props.search);
const mode = ref(props.filter);
const place = ref(props.place ?? '');
const views = [
    { value: 'all', label: 'Todos' },
    { value: 'product', label: 'Produtos' },
    { value: 'service', label: 'Serviços' },
    { value: 'low', label: 'A repor' },
];
function apply() {
    router.get(
        index.url(),
        {
            search: term.value.trim().slice(0, 90) || undefined,
            filter: mode.value === 'all' ? undefined : mode.value,
            supplier: props.supplier?.id,
            place: mode.value === 'low' ? place.value || undefined : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
useRegisterSearch(term, apply);
</script>
<template>
    <AppLayout>
        <Head title="Preços de compra" />
        <div class="page-shell pb-14">
            <TitleBar section="Compras" title="Preços de compra">
                <template #actions>
                    <AppButton :href="suppliers.url()" class="max-md:grow"
                        ><Store
                            class="size-4"
                            aria-hidden="true"
                        />Fornecedores</AppButton
                    >
                    <AppButton
                        variant="ink"
                        :href="
                            expenses.url({ query: { supplier: supplier?.id } })
                        "
                        class="max-md:grow"
                        ><ReceiptText
                            class="size-4"
                            aria-hidden="true"
                        />Despesas</AppButton
                    >
                </template>
            </TitleBar>
            <section
                class="px-4 sm:px-6 lg:px-8"
                aria-label="Histórico de compras"
            >
                <div
                    v-if="supplier"
                    class="mb-4 flex flex-wrap items-center gap-2 text-sm"
                >
                    <AppButton size="sm" :href="index.url()"
                        ><ArrowLeft class="size-3.5" aria-hidden="true" />Todos
                        os fornecedores</AppButton
                    >
                    <span class="font-medium wrap-anywhere">{{
                        supplier.name || supplier.nif
                    }}</span>
                    <span class="text-[var(--ui-ink-3)]"
                        >NIF {{ supplier.nif }}</span
                    >
                </div>
                <div
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 border-b border-[var(--ui-hairline)]"
                >
                    <FilterTabs
                        v-model="mode"
                        class="max-w-full min-w-0"
                        label="Artigos de compra"
                        :options="views"
                        @update:model-value="apply"
                    />
                    <div
                        class="mb-3 flex min-w-0 flex-wrap items-center gap-2 max-md:w-full"
                    >
                        <SelectInput
                            v-if="mode === 'low'"
                            v-model="place"
                            class="w-48 max-md:w-full"
                            aria-label="Estabelecimento"
                            :options="[
                                { value: '', label: 'Todos os locais' },
                                ...places.map((item) => ({
                                    value: item.id,
                                    label: item.name,
                                })),
                            ]"
                            @change="apply"
                        />
                        <SearchField
                            v-model="term"
                            label="Procurar artigo ou fornecedor"
                            placeholder="Artigo, código ou fornecedor"
                        />
                    </div>
                </div>
                <EmptyState
                    v-if="!rows.data.length"
                    class="mt-5"
                    :icon="search ? Search : PackageOpen"
                    :title="
                        mode === 'low'
                            ? 'Sem artigos a repor'
                            : search
                              ? 'Nenhum artigo encontrado'
                              : 'Os preços começam nas despesas'
                    "
                    :description="
                        mode === 'low'
                            ? 'Os artigos ligados ao stock aparecem aqui ao atingir o mínimo do estabelecimento.'
                            : search
                              ? 'Experimente outro nome, código ou NIF.'
                              : 'Abra uma despesa e escolha Artigos. Associe cada linha a um produto ou serviço para comparar os fornecedores.'
                    "
                >
                    <AppButton
                        v-if="mode !== 'all' || search || supplier"
                        :href="index.url()"
                        >Limpar filtros</AppButton
                    >
                    <AppButton v-else :href="expenses.url()" variant="ink"
                        >Abrir despesas</AppButton
                    >
                </EmptyState>
                <template v-else>
                    <div
                        aria-hidden="true"
                        class="hidden grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,0.8fr)_1rem] gap-4 border-b border-[var(--ui-hairline)] py-3 text-xs font-medium text-[var(--ui-ink-3)] lg:grid"
                    >
                        <span>Artigo</span><span>Última compra</span
                        ><span class="text-right">Preço por unidade</span>
                    </div>
                    <ul
                        class="divide-y divide-[var(--ui-hairline)] border-b border-[var(--ui-hairline)]"
                    >
                        <li v-for="group in rows.data" :key="group.id">
                            <Link
                                :href="
                                    show.url(group.id, {
                                        query: {
                                            place:
                                                mode === 'low'
                                                    ? place || undefined
                                                    : undefined,
                                        },
                                    })
                                "
                                class="group grid min-w-0 items-center gap-x-4 gap-y-2 py-4 focus-ring hover:bg-[var(--ui-wash)] lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1.8fr)_1rem]"
                            >
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-x-2 gap-y-1"
                                    >
                                        <h2
                                            class="text-sm font-semibold wrap-anywhere group-hover:underline"
                                        >
                                            {{ group.name }}
                                        </h2>
                                        <span
                                            v-if="group.low"
                                            class="text-xs font-medium text-[var(--ui-warning)]"
                                            >A repor
                                            {{
                                                group.low === 1
                                                    ? ''
                                                    : '· ' +
                                                      group.low +
                                                      ' locais'
                                            }}</span
                                        >
                                    </div>
                                    <p
                                        class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                    >
                                        {{
                                            group.type === 'service'
                                                ? 'Serviço'
                                                : 'Produto'
                                        }}
                                        · {{ group.invoices }}
                                        {{
                                            group.invoices === 1
                                                ? 'compra'
                                                : 'compras'
                                        }}<template v-if="!supplier">
                                            · {{ group.suppliers }}
                                            {{
                                                group.suppliers === 1
                                                    ? 'fornecedor'
                                                    : 'fornecedores'
                                            }}</template
                                        >
                                    </p>
                                </div>
                                <div class="min-w-0 space-y-3">
                                    <div
                                        v-for="cost in group.last"
                                        :key="cost.currency"
                                        class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1"
                                    >
                                        <div class="min-w-0 text-[0.8125rem]">
                                            <p class="wrap-anywhere">
                                                {{ cost.supplier }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-[var(--ui-ink-3)]"
                                            >
                                                {{ displayDate(cost.date) }}
                                            </p>
                                        </div>
                                        <p
                                            class="text-right text-sm font-medium tabular-nums"
                                        >
                                            {{ price(cost, cost.currency) }}
                                            <span
                                                class="text-xs font-normal text-[var(--ui-ink-3)]"
                                                >/ {{ group.unit }}</span
                                            >
                                        </p>
                                    </div>
                                </div>
                                <ChevronRight
                                    class="hidden size-4 text-[var(--ui-ink-3)] lg:block"
                                    aria-hidden="true"
                                />
                            </Link>
                        </li>
                    </ul>
                    <p class="mt-3 text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                        Valores sem impostos, após descontos. Abra um artigo
                        para comparar os fornecedores e calcular uma reposição.
                    </p>
                    <RegisterFooter :page="rows" />
                </template>
            </section>
        </div>
    </AppLayout>
</template>
