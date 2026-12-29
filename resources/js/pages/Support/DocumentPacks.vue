<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ChevronRight,
    Files,
    LoaderCircle,
    Pencil,
    Plus,
    Trash2,
} from '@lucide/vue';
import { computed, ref, nextTick } from 'vue';
import AppButton from '@/components/AppButton.vue';
import SalesChange from '@/components/billing/SalesChange.vue';
import SalesChart from '@/components/billing/SalesChart.vue';
import SalesFilters from '@/components/billing/SalesFilters.vue';
import CountInput from '@/components/CountInput.vue';
import DataTable from '@/components/DataTable.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction, createConfirmScope } from '@/lib/confirm';
import { countValue } from '@/lib/decimal';
import {
    formatMinor,
    minorToInputText,
    parseAmount,
    packUnitPrice,
} from '@/lib/packages';
import type {
    PackComparison,
    SalesPeriod,
    SalesTrend,
    StaffDocumentPack,
} from '@/lib/packages';
import { plural } from '@/lib/plural';
import {
    destroy,
    exportSales,
    index,
    sales,
    store,
    update,
} from '@/routes/support/document-packs';

interface PackRow extends StaffDocumentPack {
    can_delete: boolean;
}

const props = defineProps<{
    maximumAmountMinor?: number;
    packs: PackRow[];
    filters: SalesPeriod;
    recentPeriod: SalesPeriod;
    comparison: PackComparison | null;
    trend: SalesTrend | null;
}>();

const totals = computed(() =>
    props.packs.reduce(
        (totals, pack) => ({
            sales_count: totals.sales_count + pack.sales_count,
            documents_count: totals.documents_count + pack.documents_count,
            revenue_minor: totals.revenue_minor + pack.revenue_minor,
        }),
        { sales_count: 0, documents_count: 0, revenue_minor: 0 },
    ),
);
const editConfirm = createConfirmScope();
const dialogOpen = ref(false);
const editing = ref<PackRow | null>(null);
const form = useForm({
    quantity: '',
    amount: '',
    is_active: true,
    revision: null as number | null,
});

const quantity = computed({
    get: () => countValue(form.quantity, 999999999),
    set: (value: string | number | null) => {
        form.quantity = value === null ? '' : String(value);
        form.clearErrors('quantity');
    },
});
const amountMinor = computed(() => parseAmount(form.amount)?.minor);
const validOffer = computed(
    () =>
        typeof quantity.value === 'number' &&
        quantity.value > 0 &&
        amountMinor.value !== undefined &&
        amountMinor.value >= 100 &&
        amountMinor.value <= (props.maximumAmountMinor ?? 3000000000),
);
const unitPrice = computed(() =>
    validOffer.value && amountMinor.value !== undefined
        ? packUnitPrice(amountMinor.value, Number(form.quantity))
        : null,
);

async function closeEditor(): Promise<void> {
    if (form.processing || editConfirm.pending.value) {
        return;
    }

    if (
        !form.isDirty ||
        (await editConfirm.confirmAction({
            title: 'Descartar alterações?',
            message:
                'A quantidade, o preço e a disponibilidade que editou serão perdidos.',
            confirmLabel: 'Descartar',
            cancelLabel: 'Continuar a editar',
            tone: 'danger',
        }))
    ) {
        dialogOpen.value = false;
    }
}

function openEditor(pack: PackRow | null): void {
    editing.value = pack;
    form.clearErrors();
    form.quantity = pack ? String(pack.quantity) : '';
    form.amount = pack ? minorToInputText(pack.amount_minor) : '';
    form.is_active = pack?.is_active ?? true;
    form.revision = pack?.revision ?? null;
    form.defaults();
    dialogOpen.value = true;
}

function save(): void {
    if (form.processing) {
        return;
    }

    form.clearErrors('amount', 'quantity');

    if (typeof quantity.value !== 'number' || quantity.value < 1) {
        form.setError('quantity', 'Indique de 1 a 999 999 999 documentos.');
    }

    if (
        amountMinor.value === undefined ||
        amountMinor.value < 100 ||
        amountMinor.value > (props.maximumAmountMinor ?? 3000000000)
    ) {
        form.setError(
            'amount',
            'Indique um preço entre 1 Kz e ' +
                formatMinor(props.maximumAmountMinor ?? 3000000000) +
                ' Kz.',
        );
    }

    function focusError(): void {
        void nextTick(() =>
            document
                .getElementById(
                    form.errors.quantity ? 'pack-quantity' : 'pack-price',
                )
                ?.focus(),
        );
    }

    if (!validOffer.value) {
        focusError();

        return;
    }

    const options = {
        preserveScroll: true,
        onError: focusError,
        onSuccess: () => {
            dialogOpen.value = false;
        },
    };
    form.transform((data) => ({
        ...data,
        amount: parseAmount(data.amount)?.decimal ?? data.amount,
    }));

    if (editing.value) {
        form.put(update.url(editing.value.public_id), options);
    } else {
        form.post(store.url(), options);
    }
}

async function remove(pack: PackRow): Promise<void> {
    const confirmed = await confirmAction({
        title: 'Apagar este pacote?',
        message:
            'O pacote de ' +
            plural(pack.quantity, 'documento', 'documentos') +
            ' por ' +
            formatMinor(pack.amount_minor) +
            ' Kz será apagado. Esta acção é irreversível.',
        confirmLabel: 'Apagar pacote',
    });

    if (confirmed) {
        router.delete(destroy.url(pack.public_id), { preserveScroll: true });
    }
}
</script>

<template>
    <AppLayout>
        <Head title="Documentos extra" />
        <div class="mx-auto max-w-[90rem] px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="@container space-y-5">
                <FlashBanner />
                <SalesFilters
                    title="Documentos extra"
                    description="Pacotes para empresas que atingiram o limite mensal."
                    :empty="packs.length === 0"
                    :filters="filters"
                    :base-url="index.url()"
                    :recent-url="index.url({ query: recentPeriod })"
                    :export-url="exportSales.url(undefined, { query: filters })"
                >
                    <template #actions>
                        <AppButton variant="ink" @click="openEditor(null)">
                            <Plus class="size-4" aria-hidden="true" />
                            <span class="max-sm:sr-only">Novo pacote</span
                            ><span class="sm:hidden" aria-hidden="true"
                                >Novo</span
                            >
                        </AppButton>
                    </template>
                </SalesFilters>
                <SalesChart
                    v-if="packs.length"
                    :trend="trend"
                    :total="totals"
                    :comparison="comparison"
                    :documents="totals.documents_count"
                />
                <div
                    v-if="packs.length === 0"
                    class="rounded-xl surface px-6 py-14 text-center"
                >
                    <Files
                        class="mx-auto size-8 text-[var(--ui-ink-3)]"
                        aria-hidden="true"
                    />
                    <p class="mt-4 font-semibold text-[var(--ui-ink)]">
                        Ainda não há pacotes de documentos.
                    </p>
                    <p class="mt-1 text-sm text-[var(--ui-ink-2)]">
                        Crie um pacote para disponibilizar a compra de
                        documentos extra.
                    </p>
                </div>
                <DataTable
                    v-else
                    caption="Pacotes de documentos extra"
                    class="mx-0!"
                    table-class="max-sm:[&_td]:px-2! max-sm:[&_th]:px-2!"
                    edge
                >
                    <template #head>
                        <th scope="col">Documentos</th>
                        <th scope="col" class="text-right max-sm:hidden">
                            Preço actual
                        </th>
                        <th scope="col">Estado</th>
                        <th scope="col" class="text-right @max-[54rem]:hidden">
                            Vendas
                        </th>
                        <th scope="col" class="text-right @max-[54rem]:hidden">
                            Receita bruta
                        </th>
                        <th scope="col" class="text-right @max-[54rem]:hidden">
                            Compradores
                        </th>
                        <th scope="col"><span class="sr-only">Acções</span></th>
                    </template>
                    <template v-for="pack in packs" :key="pack.public_id">
                        <tr class="@max-[54rem]:border-b-0!">
                            <td
                                class="numeric font-semibold text-[var(--ui-ink)]"
                            >
                                {{ pack.quantity.toLocaleString('pt-AO') }}
                                <span
                                    class="block text-xs font-normal whitespace-nowrap text-[var(--ui-ink-2)] sm:hidden"
                                    >{{
                                        formatMinor(pack.amount_minor)
                                    }}
                                    Kz</span
                                >
                            </td>
                            <td
                                class="text-right numeric whitespace-nowrap max-sm:hidden"
                            >
                                {{ formatMinor(pack.amount_minor) }} Kz
                            </td>
                            <td>
                                <StatusBadge
                                    :label="
                                        pack.is_active ? 'Activo' : 'Inactivo'
                                    "
                                    :tone="
                                        pack.is_active ? 'success' : 'neutral'
                                    "
                                />
                            </td>
                            <td class="text-right numeric @max-[54rem]:hidden">
                                {{ pack.sales_count.toLocaleString('pt-AO') }}
                                <SalesChange
                                    v-if="comparison"
                                    class="block"
                                    :percent="
                                        comparison.packs[pack.public_id]
                                            .sales_change_percent
                                    "
                                />
                            </td>
                            <td
                                class="text-right numeric font-semibold whitespace-nowrap text-[var(--ui-ink)] @max-[54rem]:hidden"
                            >
                                {{ formatMinor(pack.revenue_minor) }} Kz
                                <SalesChange
                                    v-if="comparison"
                                    class="block"
                                    :percent="
                                        comparison.packs[pack.public_id]
                                            .revenue_change_percent
                                    "
                                />
                            </td>
                            <td class="text-right @max-[54rem]:hidden">
                                <Link
                                    :href="
                                        sales.url(pack.public_id, {
                                            query: filters,
                                        })
                                    "
                                    class="inline-flex items-center gap-1 rounded numeric font-medium whitespace-nowrap text-[var(--ui-ink)] underline-offset-2 focus-ring hover:underline pointer-coarse:min-h-11"
                                >
                                    {{
                                        plural(
                                            pack.companies_count,
                                            'empresa',
                                            'empresas',
                                        )
                                    }}
                                    <span class="sr-only"
                                        >Ver vendas do pacote de
                                        {{
                                            plural(
                                                pack.quantity,
                                                'documento',
                                                'documentos',
                                            )
                                        }}</span
                                    >
                                    <ChevronRight
                                        class="size-4 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </td>
                            <td class="text-right">
                                <div
                                    class="inline-flex items-center gap-1"
                                    :class="{
                                        'pe-11 pointer-coarse:pe-12':
                                            !pack.can_delete,
                                    }"
                                >
                                    <AppButton
                                        size="sm"
                                        @click="openEditor(pack)"
                                    >
                                        <Pencil
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        <span class="max-sm:sr-only"
                                            >Editar</span
                                        >
                                        <span class="sr-only"
                                            >pacote de
                                            {{
                                                plural(
                                                    pack.quantity,
                                                    'documento',
                                                    'documentos',
                                                )
                                            }}</span
                                        >
                                    </AppButton>
                                    <button
                                        v-if="pack.can_delete"
                                        type="button"
                                        class="icon-button rounded-full text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                                        @click="remove(pack)"
                                    >
                                        <Trash2
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        <span class="sr-only"
                                            >Apagar pacote de
                                            {{
                                                plural(
                                                    pack.quantity,
                                                    'documento',
                                                    'documentos',
                                                )
                                            }}</span
                                        >
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <tr class="@min-[54rem]:hidden">
                            <td colspan="7" class="pt-0!">
                                <Link
                                    :href="
                                        sales.url(pack.public_id, {
                                            query: filters,
                                        })
                                    "
                                    class="flex flex-wrap items-center justify-between gap-1 rounded-lg bg-[var(--ui-wash)] px-2.5 py-2 numeric text-xs text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                                >
                                    <span>
                                        <span class="sr-only"
                                            >Ver vendas do pacote de
                                            {{
                                                plural(
                                                    pack.quantity,
                                                    'documento',
                                                    'documentos',
                                                )
                                            }}</span
                                        >
                                        {{
                                            plural(
                                                pack.sales_count,
                                                'venda',
                                                'vendas',
                                            )
                                        }}
                                        <SalesChange
                                            v-if="comparison"
                                            class="ms-1"
                                            :percent="
                                                comparison.packs[pack.public_id]
                                                    .sales_change_percent
                                            "
                                        />
                                        ·
                                        <span class="sr-only"
                                            >Receita bruta</span
                                        >
                                        <strong
                                            class="font-semibold text-[var(--ui-ink)]"
                                            >{{
                                                formatMinor(pack.revenue_minor)
                                            }}
                                            Kz</strong
                                        >
                                        <SalesChange
                                            v-if="comparison"
                                            class="ms-1"
                                            :percent="
                                                comparison.packs[pack.public_id]
                                                    .revenue_change_percent
                                            "
                                        />
                                    </span>
                                    <span
                                        class="inline-flex items-center gap-1 font-medium"
                                    >
                                        {{
                                            plural(
                                                pack.companies_count,
                                                'empresa',
                                                'empresas',
                                            )
                                        }}
                                        <ChevronRight
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </span>
                                </Link>
                            </td>
                        </tr>
                    </template>
                </DataTable>
                <div
                    v-if="packs.length"
                    class="space-y-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                >
                    <p>
                        As vendas e a receita bruta incluem os pagamentos
                        confirmados em produção no período seleccionado, pelo
                        valor pago em cada compra.
                    </p>
                    <p>
                        Só pode apagar pacotes sem cobranças. Para retirar os
                        restantes de venda, desactive-os em «Editar».
                    </p>
                </div>
            </div>
        </div>

        <RecordDialog
            :open="dialogOpen"
            eyebrow="Documentos extra"
            :title="editing ? 'Editar pacote' : 'Novo pacote'"
            :description="
                editing
                    ? 'Só as novas compras usam estes valores. Os pagamentos em curso mantêm o preço e a quantidade originais.'
                    : 'Defina a quantidade e o preço de uma compra única. Os documentos expiram no fim do mês da confirmação.'
            "
            :confirmation="editConfirm"
            @close="closeEditor"
        >
            <form class="space-y-5" novalidate @submit.prevent="save">
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        for="pack-quantity"
                        label="Número de documentos"
                        :error="form.errors.quantity"
                        error-id="pack-quantity-error"
                    >
                        <CountInput
                            id="pack-quantity"
                            v-model="quantity"
                            label="o número de documentos"
                            :max="999999999"
                            :min="1"
                            required
                            placeholder="50"
                            :aria-invalid="!!form.errors.quantity"
                            :aria-describedby="
                                form.errors.quantity
                                    ? 'pack-quantity-error'
                                    : undefined
                            "
                        />
                    </FormField>
                    <FormField
                        for="pack-price"
                        label="Preço do pacote (Kz)"
                        :error="form.errors.amount"
                        error-id="pack-price-error"
                    >
                        <DecimalInput
                            id="pack-price"
                            v-model="form.amount"
                            :scale="2"
                            fixed
                            required
                            placeholder="1 500,00"
                            :aria-invalid="!!form.errors.amount"
                            :aria-describedby="
                                form.errors.amount
                                    ? 'pack-price-error'
                                    : undefined
                            "
                            @update:model-value="form.clearErrors('amount')"
                        />
                    </FormField>
                </div>
                <div
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[var(--ui-wash)] p-4 text-[0.8125rem] tabular-nums"
                    aria-live="polite"
                >
                    <div class="flex min-w-0 items-center gap-3">
                        <span
                            class="grid size-9 shrink-0 place-items-center rounded-lg border border-[var(--ui-line)] bg-[var(--surface-raised)] text-[var(--ui-ink-2)]"
                            ><Files class="size-[1.125rem]" aria-hidden="true"
                        /></span>
                        <div class="min-w-0">
                            <p class="font-semibold text-[var(--ui-ink)]">
                                {{
                                    unitPrice
                                        ? plural(
                                              Number(form.quantity),
                                              'documento',
                                              'documentos',
                                          )
                                        : 'Preço por documento'
                                }}
                            </p>
                            <p class="mt-0.5 text-xs text-[var(--ui-ink-2)]">
                                {{
                                    unitPrice
                                        ? unitPrice + ' por documento'
                                        : 'Preencha a quantidade e o preço.'
                                }}
                            </p>
                        </div>
                    </div>
                    <strong
                        v-if="unitPrice && amountMinor !== undefined"
                        class="text-lg font-[650] tracking-[-0.02em] text-[var(--ui-ink)]"
                        >{{ formatMinor(amountMinor) }} Kz</strong
                    >
                </div>
                <ToggleSwitch id="pack-active" v-model="form.is_active">
                    <template #label>Pacote activo</template>
                    <template #description
                        >Um pacote activo fica disponível para compra em «Plano
                        e cobrança».</template
                    >
                </ToggleSwitch>
                <FormError
                    :message="form.errors.is_active ?? form.errors.revision"
                />
                <div
                    class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                >
                    <AppButton :disabled="form.processing" @click="closeEditor"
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
                        {{ editing ? 'Guardar alterações' : 'Criar pacote' }}
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
