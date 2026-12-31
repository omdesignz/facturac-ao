<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CheckCircle2,
    CircleAlert,
    Inbox,
    RefreshCw,
    Search,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import WiPayReconciliationDialog from '@/components/billing/WiPayReconciliationDialog.vue';
import type { ReviewPayment } from '@/components/billing/WiPayReconciliationDialog.vue';
import CopyButton from '@/components/CopyButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import PageHeader from '@/components/PageHeader.vue';
import SearchField from '@/components/SearchField.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { billingDate } from '@/lib/billing';
import { formatPrice } from '@/lib/packages';
import { edit } from '@/routes/support/wipay';
import { index } from '@/routes/support/wipay/reconciliations';

type View = 'pending' | 'history' | 'conflicts';
interface Payment extends ReviewPayment {
    reconciliation: {
        order: string;
        transactionId: string;
        reviewer: string | null;
        reviewedAt: string;
        processedAt: string;
        confirmed: boolean;
        conflict: boolean;
    } | null;
}
const props = defineProps<{
    view: View;
    search: string;
    canReconcile: boolean;
    counts: Record<View, number>;
    payments: {
        data: Payment[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
const tabs = computed<
    { value: View; label: string; count: number; attention?: boolean }[]
>(() => [
    { value: 'pending', label: 'Pendentes', count: props.counts.pending },
    { value: 'history', label: 'Histórico', count: props.counts.history },
    {
        value: 'conflicts',
        label: 'Divergências',
        count: props.counts.conflicts,
        attention: true,
    },
]);
const empty = {
    pending: [
        'Sem pagamentos por reconciliar',
        'Os pedidos WiPay que aguardam confirmação aparecem aqui.',
    ],
    history: [
        'Sem reconciliações manuais',
        'Cada verificação fica registada com a ordem e o responsável.',
    ],
    conflicts: [
        'Sem divergências',
        'Aqui aparecem divergências de pagamento e activações de estabelecimentos por resolver.',
    ],
};
const selected = ref<Payment | null>(null);
const query = ref(props.search);
const message = ref('');
const refreshing = ref(false);
const appliedReference = ref('');
watch(
    () => props.search,
    (value) => {
        query.value = value;
    },
);
watch(query, (value) => {
    if (!value && props.search) {
        navigate(props.view);
    }
});

function navigate(view: View, afterSuccess = false) {
    selected.value = null;

    if (!afterSuccess) {
        message.value = '';
    }

    refreshing.value = true;
    router.get(
        index.url(),
        { view, search: query.value.trim().slice(0, 120) },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => {
                refreshing.value = false;
            },
        },
    );
}

function applied() {
    const item = selected.value;

    if (!item) {
        return;
    }

    appliedReference.value = item.reference;
    message.value =
        'Pagamento de ' +
        formatPrice(item.amountMinor, 'Kz') +
        ' aplicado a ' +
        item.company +
        '. A reconciliação ficou registada no histórico.';
    navigate('pending', true);
}
</script>

<template>
    <AppLayout>
        <Head title="Reconciliação de pagamentos" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div
                class="page-shell space-y-6 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
            >
                <PageHeader
                    eyebrow="Plataforma · WiPay"
                    title="Reconciliação de pagamentos"
                    description="Confirme o crédito no é-Kwanza antes de aplicar a compra. As horas são de Luanda."
                >
                    <template #actions>
                        <AppButton :href="edit.url()"
                            ><ArrowLeft
                                class="size-4"
                                aria-hidden="true"
                            />WiPay</AppButton
                        >
                        <AppButton
                            :disabled="refreshing"
                            @click="navigate(view)"
                        >
                            <RefreshCw
                                class="size-4"
                                :class="{
                                    'motion-safe:animate-spin': refreshing,
                                }"
                                aria-hidden="true"
                            />Actualizar
                        </AppButton>
                    </template>
                </PageHeader>
                <div
                    v-if="message"
                    role="status"
                    class="flex flex-wrap items-center gap-2 rounded-lg bg-[var(--ui-positive-wash)] px-4 py-3 text-[var(--ui-positive)]"
                >
                    <CheckCircle2
                        class="size-4 shrink-0"
                        aria-hidden="true"
                    /><span class="min-w-0 flex-1 wrap-anywhere">{{
                        message
                    }}</span>
                    <AppButton
                        variant="quiet"
                        size="sm"
                        @click="navigate('history')"
                        >Ver histórico</AppButton
                    >
                </div>
                <p
                    v-if="!canReconcile && view === 'pending'"
                    class="flex items-start gap-2"
                >
                    <CircleAlert
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />A reconciliação manual está desactivada. Pode consultar o
                    histórico.
                </p>
                <div
                    class="flex flex-col-reverse gap-3 border-b border-[var(--ui-line)] lg:flex-row lg:items-end lg:justify-between"
                >
                    <FilterTabs
                        label="Estado da reconciliação"
                        :model-value="view"
                        :options="tabs"
                        @update:model-value="navigate($event)"
                    />
                    <form
                        class="flex items-center gap-2 lg:pb-2"
                        role="search"
                        @submit.prevent="navigate(view)"
                    >
                        <SearchField
                            v-model="query"
                            label="Pesquisar por empresa ou referência"
                            placeholder="Empresa ou referência"
                        />
                        <AppButton
                            type="submit"
                            :disabled="refreshing"
                            aria-label="Pesquisar"
                            ><Search class="size-4" aria-hidden="true"
                        /></AppButton>
                    </form>
                </div>
                <p
                    v-if="view === 'conflicts' && counts.conflicts"
                    class="max-w-3xl text-sm text-[var(--ui-critical)]"
                >
                    Compare a referência, a transacção, a ordem e o valor nos
                    dois portais. Não repita uma compra já aplicada. Verifique
                    com o apoio os pagamentos de estabelecimentos cujo período
                    terminou ou mudou.
                </p>
                <section :aria-busy="refreshing" aria-label="Pagamentos WiPay">
                    <EmptyState
                        v-if="!payments.data.length"
                        :icon="search ? Search : Inbox"
                        :title="
                            search
                                ? 'Nenhum pagamento encontrado'
                                : empty[view][0]
                        "
                        :description="
                            search
                                ? 'Experimente outro nome ou a referência completa da Facturac.'
                                : empty[view][1]
                        "
                        size="panel"
                    />
                    <ul
                        v-else
                        class="divide-y divide-[var(--ui-line)] border-b border-[var(--ui-line)]"
                    >
                        <li
                            v-for="item in payments.data"
                            :key="item.reference"
                            class="grid min-w-0 gap-x-6 gap-y-3 py-5 first:pt-0 md:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_auto] md:items-center"
                        >
                            <div class="min-w-0">
                                <h2
                                    class="text-sm font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                >
                                    {{ item.company }}
                                </h2>
                                <p class="mt-0.5 wrap-anywhere">
                                    {{ item.description }}
                                </p>
                                <div
                                    class="mt-1 flex min-w-0 items-center gap-1"
                                >
                                    <code
                                        class="min-w-0 text-[0.75rem] wrap-anywhere text-[var(--ui-ink-3)]"
                                        >{{ item.reference }}</code
                                    >
                                    <CopyButton
                                        :value="item.reference"
                                        label="Copiar referência"
                                        icon-only
                                        size="xs"
                                    />
                                </div>
                            </div>
                            <div v-if="!item.reconciliation">
                                <p>{{ billingDate(item.requestedAt, true) }}</p>
                                <p class="mt-0.5 text-[var(--ui-ink-3)]">
                                    Telemóvel •••• {{ item.phoneEnding }}
                                </p>
                            </div>
                            <div v-else class="min-w-0">
                                <p
                                    class="font-medium wrap-anywhere text-[var(--ui-ink)]"
                                >
                                    Ordem {{ item.reconciliation.order }}
                                </p>
                                <p class="mt-0.5 text-[var(--ui-ink-3)]">
                                    Crédito em
                                    {{
                                        billingDate(
                                            item.reconciliation.processedAt,
                                            true,
                                        )
                                    }}
                                </p>
                                <details class="mt-1">
                                    <summary
                                        class="w-fit cursor-pointer rounded font-medium text-blue-700 focus-ring dark:text-blue-400"
                                    >
                                        Ver registo
                                    </summary>
                                    <p class="mt-2 wrap-anywhere">
                                        {{
                                            item.reconciliation.reviewer ??
                                            'Equipa Facturac'
                                        }}
                                        ·
                                        {{
                                            billingDate(
                                                item.reconciliation.reviewedAt,
                                                true,
                                            )
                                        }}
                                    </p>
                                    <p
                                        class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                    >
                                        ID da transacção WiPay
                                    </p>
                                    <code
                                        class="text-xs wrap-anywhere select-all"
                                        >{{
                                            item.reconciliation.transactionId
                                        }}</code
                                    >
                                </details>
                            </div>
                            <div
                                class="flex items-center justify-between gap-3 sm:flex-wrap md:flex-col md:items-end md:gap-2"
                            >
                                <span
                                    class="numeric text-[0.9375rem] font-semibold text-[var(--ui-ink)]"
                                    >{{
                                        formatPrice(item.amountMinor, 'Kz')
                                    }}</span
                                >
                                <template v-if="item.reconciliation">
                                    <StatusBadge
                                        v-if="item.reconciliation.conflict"
                                        tone="danger"
                                        label="Divergência WiPay"
                                    />
                                    <StatusBadge
                                        v-else-if="
                                            item.reconciliation.confirmed
                                        "
                                        tone="success"
                                        label="Confirmado pela WiPay"
                                    />
                                    <StatusBadge
                                        v-else
                                        tone="active"
                                        label="Aplicado manualmente"
                                    />
                                </template>
                                <StatusBadge
                                    v-else-if="view === 'conflicts'"
                                    tone="danger"
                                    :label="
                                        item.needsReview
                                            ? 'Pago · activação por resolver'
                                            : 'Período terminado · verificar pagamento'
                                    "
                                />
                                <AppButton
                                    v-else-if="
                                        canReconcile && view === 'pending'
                                    "
                                    size="sm"
                                    :disabled="
                                        refreshing ||
                                        appliedReference === item.reference
                                    "
                                    :aria-label="
                                        'Rever pagamento de ' + item.company
                                    "
                                    @click="selected = item"
                                >
                                    Rever pagamento
                                </AppButton>
                            </div>
                        </li>
                    </ul>
                    <nav
                        v-if="payments.last_page > 1"
                        aria-label="Páginas de pagamentos"
                        class="mt-5 flex flex-wrap items-center justify-between gap-3"
                    >
                        <span
                            >Página {{ payments.current_page }} de
                            {{ payments.last_page }}</span
                        >
                        <div class="flex gap-2">
                            <AppButton
                                v-if="payments.prev_page_url"
                                :href="payments.prev_page_url"
                                size="sm"
                                >Anterior</AppButton
                            >
                            <AppButton
                                v-if="payments.next_page_url"
                                :href="payments.next_page_url"
                                size="sm"
                                >Seguinte</AppButton
                            >
                        </div>
                    </nav>
                </section>
                <WiPayReconciliationDialog
                    v-if="selected"
                    :key="selected.reference"
                    :payment="selected"
                    @close="selected = null"
                    @applied="applied"
                    @refresh="navigate(view)"
                />
            </div>
        </div>
    </AppLayout>
</template>
