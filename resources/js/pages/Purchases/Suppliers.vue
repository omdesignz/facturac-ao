<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ChartNoAxesColumn,
    ChevronRight,
    Inbox,
    ReceiptText,
    Search,
    Store,
} from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { displayDate } from '@/lib/dates';
import { displayMoney } from '@/lib/purchases';
import type { Supplier } from '@/lib/purchases';
import { useRegisterSearch } from '@/lib/use-register-search';
import { inbox } from '@/routes/agt';
import { index as expenses } from '@/routes/expenses';
import { index } from '@/routes/suppliers';
import { index as prices } from '@/routes/supply';
import type { Register } from '@/types/register';

interface SupplierRow extends Supplier {
    count: number;
    lastDate: string | null;
    items?: number;
    totals: {
        currency: string;
        gross: string;
        open: string;
        unchecked: number;
    }[];
}
const props = defineProps<{
    suppliers: Register<SupplierRow>;
    search: string;
    sort?: string;
    canImport: boolean;
}>();
const term = ref(props.search);
const purchases = (supplier: Supplier) =>
    expenses.url({ query: { supplier: supplier.id } });
const order = ref(props.sort ?? 'recent');
const sorting = [
    { value: 'recent', label: 'Última factura' },
    { value: 'name', label: 'Nome de A a Z' },
    { value: 'count', label: 'Mais despesas' },
];
function applyOrder(value: string) {
    order.value = value;
    searchSuppliers();
}
function searchSuppliers() {
    router.get(
        index.url(),
        {
            search: term.value.trim().slice(0, 120) || undefined,
            sort: order.value === 'recent' ? undefined : order.value,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
useRegisterSearch(term, searchSuppliers);
</script>

<template>
    <AppLayout>
        <Head title="Fornecedores" />
        <div class="page-shell pb-14">
            <TitleBar section="Compras" title="Fornecedores">
                <template #meta>
                    <span
                        class="rounded-md bg-[var(--ui-well)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] tabular-nums"
                        >{{ suppliers.total }}</span
                    >
                </template>
                <template #actions>
                    <AppButton :href="prices.url()" class="max-md:grow"
                        ><ChartNoAxesColumn
                            class="size-4"
                            aria-hidden="true"
                        />Preços de compra</AppButton
                    >
                    <AppButton :href="expenses.url()" class="max-md:grow"
                        ><ReceiptText class="size-4" aria-hidden="true" />Ver
                        despesas</AppButton
                    >
                    <AppButton
                        class="max-md:grow"
                        v-if="canImport"
                        variant="ink"
                        :href="inbox.url({ query: { recebidas: 1 } })"
                        ><Inbox class="size-4" aria-hidden="true" />Caixa
                        AGT</AppButton
                    >
                </template>
            </TitleBar>
            <section
                class="px-4 sm:px-6 lg:px-8"
                aria-label="Lista de fornecedores"
            >
                <div
                    class="mb-5 flex flex-wrap items-center justify-between gap-3"
                >
                    <SearchField
                        v-model="term"
                        label="Procurar fornecedores"
                        placeholder="Nome ou NIF"
                    />
                    <div
                        class="flex w-full flex-wrap items-center justify-between gap-3 md:w-auto"
                    >
                        <span class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >Ordenar por</span
                        >
                        <SelectInput
                            :model-value="order"
                            :options="sorting"
                            aria-label="Ordenar fornecedores"
                            class="min-w-0 grow md:w-48"
                            @update:model-value="applyOrder"
                        />
                    </div>
                </div>
                <p v-if="suppliers.data.length && canImport" class="sr-only">
                    Cada NIF é registado uma única vez, ao importar a primeira
                    despesa.
                </p>
                <EmptyState
                    v-if="!suppliers.data.length"
                    :illustration="search ? undefined : 'book'"
                    :icon="search ? Search : Store"
                    :title="
                        search
                            ? 'Nenhum fornecedor encontrado'
                            : 'Os fornecedores aparecem aqui'
                    "
                    :description="
                        search
                            ? 'Experimente outro nome ou NIF.'
                            : 'Ao importar uma factura recebida na Caixa AGT, a Facturac regista o fornecedor pelo NIF e reúne as respectivas despesas.'
                    "
                >
                    <AppButton v-if="search" @click="term = ''"
                        >Limpar procura</AppButton
                    >
                    <AppButton
                        v-else-if="canImport"
                        variant="ink"
                        :href="inbox.url({ query: { recebidas: 1 } })"
                        >Consultar recebidas</AppButton
                    >
                </EmptyState>
                <div
                    v-else
                    class="overflow-hidden border-b border-[var(--ui-hairline)]"
                >
                    <DataTable
                        interactive
                        class="hidden xl:block"
                        caption="Fornecedores com despesas importadas"
                    >
                        <template #head>
                            <th>Fornecedor</th>
                            <th>NIF</th>
                            <th class="text-end">Despesas</th>
                            <th class="text-end">Artigos</th>
                            <th>Última factura</th>
                            <th class="text-end">Total importado</th>
                            <th class="w-10">
                                <span class="sr-only">Ver despesas</span>
                            </th>
                        </template>
                        <tr
                            v-for="supplier in suppliers.data"
                            :key="supplier.id"
                            class="group relative"
                        >
                            <td>
                                <Link
                                    data-nav-row
                                    :href="purchases(supplier)"
                                    class="flex items-center gap-3 font-semibold focus-ring"
                                >
                                    <EntityAvatar :name="supplier.name" />
                                    <span class="max-w-80 wrap-anywhere">{{
                                        supplier.name || 'Nome indisponível'
                                    }}</span>
                                </Link>
                            </td>
                            <td class="text-[var(--ui-ink-2)] tabular-nums">
                                {{ supplier.nif }}
                            </td>
                            <td class="text-end tabular-nums">
                                {{ supplier.count }}
                            </td>
                            <td class="text-end tabular-nums">
                                <Link
                                    v-if="supplier.items"
                                    :href="
                                        prices.url({
                                            query: { supplier: supplier.id },
                                        })
                                    "
                                    class="inline-flex items-center gap-1.5 rounded font-medium focus-ring hover:underline"
                                    :aria-label="
                                        'Ver artigos de ' +
                                        (supplier.name || supplier.nif)
                                    "
                                    >{{ supplier.items }}
                                    <ChevronRight
                                        class="size-3.5"
                                        aria-hidden="true"
                                /></Link>
                                <span v-else class="text-[var(--ui-ink-3)]"
                                    >—</span
                                >
                            </td>
                            <td class="text-[var(--ui-ink-2)]">
                                {{
                                    supplier.lastDate
                                        ? displayDate(supplier.lastDate)
                                        : '—'
                                }}
                            </td>
                            <td class="text-end font-semibold tabular-nums">
                                <div
                                    v-for="total in supplier.totals"
                                    :key="total.currency"
                                >
                                    {{
                                        displayMoney(
                                            total.gross,
                                            total.currency,
                                        )
                                    }}
                                    <span
                                        v-if="total.open && total.open !== '0'"
                                        class="mt-1 block text-xs font-medium text-[var(--ui-ink-2)]"
                                        >{{
                                            displayMoney(
                                                total.open,
                                                total.currency,
                                            )
                                        }}
                                        em aberto</span
                                    ><span
                                        v-if="total.unchecked"
                                        class="mt-1 block text-xs font-normal text-[var(--ui-ink-3)]"
                                        >{{ total.unchecked }} por
                                        conferir</span
                                    >
                                </div>
                            </td>
                            <td>
                                <ChevronRight
                                    class="size-4 text-[var(--ui-ink-3)] transition-transform motion-safe:group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </td>
                        </tr>
                    </DataTable>
                    <div class="divide-y divide-[var(--ui-line)] xl:hidden">
                        <div
                            v-for="supplier in suppliers.data"
                            :key="supplier.id"
                        >
                            <Link
                                data-nav-row
                                :href="purchases(supplier)"
                                class="flex items-center gap-3 p-4 text-sm focus-ring hover:bg-[var(--ui-wash)]"
                            >
                                <EntityAvatar :name="supplier.name" />
                                <div class="min-w-0 flex-1">
                                    <p class="font-semibold wrap-anywhere">
                                        {{
                                            supplier.name || 'Nome indisponível'
                                        }}
                                    </p>
                                    <p
                                        class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                    >
                                        NIF {{ supplier.nif }} ·
                                        {{ supplier.count }}
                                        {{
                                            supplier.count === 1
                                                ? 'despesa'
                                                : 'despesas'
                                        }}
                                    </p>
                                    <div
                                        class="mt-2 flex flex-wrap gap-x-3 font-semibold tabular-nums"
                                    >
                                        <span
                                            v-for="total in supplier.totals"
                                            :key="total.currency"
                                            >{{
                                                displayMoney(
                                                    total.gross,
                                                    total.currency,
                                                )
                                            }}<span
                                                v-if="
                                                    total.open &&
                                                    total.open !== '0'
                                                "
                                                class="mt-1 block text-xs font-medium text-[var(--ui-ink-2)]"
                                                >{{
                                                    displayMoney(
                                                        total.open,
                                                        total.currency,
                                                    )
                                                }}
                                                em aberto</span
                                            ><span
                                                v-if="total.unchecked"
                                                class="mt-1 block text-xs font-normal text-[var(--ui-ink-3)]"
                                                >{{ total.unchecked }} por
                                                conferir</span
                                            ></span
                                        >
                                    </div>
                                </div>
                                <ChevronRight
                                    class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />
                            </Link>
                            <Link
                                v-if="supplier.items"
                                :href="
                                    prices.url({
                                        query: { supplier: supplier.id },
                                    })
                                "
                                class="ms-14 -mt-2 mb-2 inline-flex min-h-9 items-center gap-1.5 rounded px-1 text-[0.8125rem] font-medium focus-ring hover:underline"
                                >{{ supplier.items }}
                                {{
                                    supplier.items === 1 ? 'artigo' : 'artigos'
                                }}
                                · Ver preços
                                <ChevronRight
                                    class="size-3.5"
                                    aria-hidden="true"
                            /></Link>
                        </div>
                    </div>
                </div>
                <RegisterFooter :page="suppliers" />
            </section>
        </div>
    </AppLayout>
</template>
