<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ChartNoAxesColumn,
    ChevronRight,
    Inbox,
    LoaderCircle,
    Plus,
    ReceiptText,
    Search,
    Store,
} from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { displayDate } from '@/lib/dates';
import { focusFirstInvalid } from '@/lib/focus';
import { displayMoney } from '@/lib/purchases';
import type { Supplier } from '@/lib/purchases';
import { useRecordDialog } from '@/lib/use-record-dialog';
import { useRegisterSearch } from '@/lib/use-register-search';
import { inbox } from '@/routes/agt';
import { index as expenses } from '@/routes/expenses';
import { index, store } from '@/routes/suppliers';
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
    company: string;
    canAdd: boolean;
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
const cancelSearch = useRegisterSearch(term, searchSuppliers);
const fresh = () => ({ company: props.company, nif: '', name: '' });
const form = useForm(fresh());
const { dialogOpen, confirmation, openRecord, closeDialog, markSave } =
    useRecordDialog(form, fresh);

function addSupplier() {
    cancelSearch();
    openRecord();
}

function submit() {
    if (form.processing || !props.canAdd || form.company !== props.company) {
        return;
    }

    form.post(store.url(), {
        onBefore: markSave,
        preserveState: 'errors',
        onError: () => void focusFirstInvalid(),
        onSuccess: () => {
            dialogOpen.value = false;
        },
    });
}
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
                        :href="inbox.url({ query: { recebidas: 1 } })"
                        ><Inbox class="size-4" aria-hidden="true" />Caixa
                        AGT</AppButton
                    >
                    <AppButton
                        v-if="canAdd"
                        class="max-md:grow"
                        variant="ink"
                        @click="addSupplier"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        Adicionar fornecedor
                    </AppButton>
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
                    Cada fornecedor é registado uma só vez por NIF ou BI. Ao
                    importar uma factura, a Facturac procura esse registo.
                </p>
                <EmptyState
                    v-if="!suppliers.data.length"
                    :illustration="search ? undefined : 'book'"
                    :icon="search ? Search : Store"
                    :title="
                        search
                            ? 'Nenhum fornecedor encontrado'
                            : 'Ainda não há fornecedores'
                    "
                    :description="
                        search
                            ? 'Experimente outro nome ou NIF.'
                            : canAdd
                              ? 'Adicione o primeiro fornecedor com o nome e o NIF ou BI. As facturas importadas da Caixa AGT ficam associadas ao mesmo fornecedor.'
                              : 'Os fornecedores registados pela sua empresa aparecem aqui.'
                    "
                >
                    <AppButton v-if="search" @click="term = ''"
                        >Limpar procura</AppButton
                    >
                    <AppButton v-else-if="canAdd" @click="addSupplier">
                        <Plus class="size-4" aria-hidden="true" /> Adicionar
                        fornecedor
                    </AppButton>
                </EmptyState>
                <div
                    v-else
                    class="overflow-hidden border-b border-[var(--ui-hairline)]"
                >
                    <DataTable
                        interactive
                        class="hidden xl:block"
                        caption="Fornecedores da empresa"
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
                                <span
                                    v-if="!supplier.totals.length"
                                    class="font-normal text-[var(--ui-ink-3)]"
                                    >Sem despesas</span
                                >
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
                                        v-if="supplier.totals.length"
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
        <RecordDialog
            v-if="canAdd"
            eyebrow="Compras"
            title="Adicionar fornecedor"
            description="Ao importar facturas da Caixa AGT, a Facturac usa o NIF para encontrar este fornecedor."
            :open="dialogOpen"
            :confirmation="confirmation"
            @close="closeDialog"
        >
            <form class="space-y-5" @submit.prevent="submit">
                <FormField
                    for="supplier-nif"
                    label="NIF ou BI"
                    :error="form.errors.nif"
                    error-id="supplier-nif-error"
                    #default="{ validation }"
                >
                    <input
                        v-bind="validation"
                        id="supplier-nif"
                        v-model="form.nif"
                        class="block form-input font-mono uppercase"
                        type="text"
                        required
                        maxlength="24"
                        autocomplete="off"
                        autocapitalize="characters"
                        spellcheck="false"
                        :disabled="form.processing"
                    />
                </FormField>
                <FormField
                    for="supplier-name"
                    label="Nome do fornecedor"
                    :error="form.errors.name"
                    error-id="supplier-name-error"
                    #default="{ validation }"
                >
                    <input
                        v-bind="validation"
                        id="supplier-name"
                        v-model="form.name"
                        class="block form-input"
                        type="text"
                        required
                        maxlength="255"
                        autocomplete="off"
                        :disabled="form.processing"
                    />
                </FormField>
                <div class="flex flex-wrap justify-end gap-3 pt-1">
                    <AppButton
                        type="button"
                        variant="quiet"
                        :disabled="form.processing"
                        @click="closeDialog"
                        >Cancelar</AppButton
                    >
                    <AppButton
                        type="submit"
                        variant="ink"
                        :disabled="form.processing"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        Guardar fornecedor
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
