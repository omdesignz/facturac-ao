<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { FileText, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SearchField from '@/components/SearchField.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { currencyLabel } from '@/lib/pos-ui';
import { useRegisterSearch } from '@/lib/use-register-search';
import { create as createQuote, edit as editQuote } from '@/routes/quotes';
import { index as quotesIndex } from '@/routes/quotes';
import type { Register } from '@/types/register';

interface QuoteRow {
    public_id: string;
    reference: string;
    status: string;
    status_label: string;
    is_editable: boolean;
    can_convert: boolean;
    customer_name: string;
    customer_public_id: string | null;
    issue_date: string;
    valid_until: string;
    has_lapsed: boolean;
    gross_total_minor: number;
    converted_document: {
        public_id: string;
        document_no: string | null;
    } | null;
}

const props = defineProps<{
    quotes: Register<QuoteRow>;
    filters: { status: string; search: string };
    statuses: { value: string; label: string }[];
    currencyCode: string;
    counts: Record<string, number>;
}>();
const search = ref(props.filters.search);
const filterOptions = computed(() =>
    [
        { value: 'open', label: 'Em aberto' },
        { value: 'all', label: 'Todos' },
        ...props.statuses,
    ].map((option) => ({ ...option, count: props.counts[option.value] })),
);

function filterBy(status: string) {
    router.get(
        quotesIndex.url(),
        { status, search: search.value.trim().slice(0, 120) || undefined },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['quotes', 'filters', 'counts'],
        },
    );
}

useRegisterSearch(search, () => filterBy(props.filters.status));
const moneyFormatter = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function money(minor: number): string {
    return `${moneyFormatter.format(minor / 100)} ${currencyLabel(props.currencyCode)}`;
}

const dateFormatter = new Intl.DateTimeFormat('pt-PT', {
    dateStyle: 'short',
    timeZone: 'Africa/Luanda',
});

function formatDate(value: string): string {
    return dateFormatter.format(new Date(value));
}

const statusTone: Record<string, 'success' | 'warning' | 'neutral' | 'danger'> =
    {
        draft: 'neutral',
        sent: 'warning',
        accepted: 'success',
        rejected: 'danger',
        expired: 'neutral',
        converted: 'success',
    };
</script>

<template>
    <AppLayout>
        <Head title="Orçamentos" />

        <div class="flex min-h-[calc(100dvh-var(--app-bar-height))] flex-col">
            <div class="px-4 empty:hidden sm:px-6"><FlashBanner /></div>

            <TitleBar section="Vender" title="Orçamentos" register>
                <template #actions>
                    <SearchField
                        v-model="search"
                        class="register-search"
                        label="Procurar orçamentos"
                        placeholder="Cliente, NIF ou referência"
                    />
                    <AppButton variant="ink" :href="createQuote.url()">
                        <Plus
                            class="size-3.5"
                            :stroke-width="2.2"
                            aria-hidden="true"
                        />
                        Novo orçamento
                    </AppButton>
                </template>
            </TitleBar>

            <div
                class="mx-4 -mt-1 border-b border-[var(--ui-hairline)] sm:mx-6 lg:mx-8"
            >
                <FilterTabs
                    label="Filtrar por estado"
                    :model-value="filters.status"
                    :options="filterOptions"
                    @update:model-value="filterBy"
                />
            </div>

            <EmptyState
                v-if="quotes.data.length === 0"
                bare
                class="flex-1 justify-center"
                :icon="FileText"
                :illustration="
                    !counts.all && !filters.search ? 'receipt' : undefined
                "
                :title="
                    filters.search
                        ? 'Nenhum orçamento corresponde à procura'
                        : !counts.all
                          ? 'Ainda não há orçamentos'
                          : 'Nenhum orçamento neste estado'
                "
                :description="
                    filters.search || counts.all
                        ? 'Experimente outra referência, cliente ou estado.'
                        : 'Crie uma proposta para o cliente. Pode editá-la até a enviar.'
                "
            >
                <AppButton
                    v-if="filters.search || counts.all"
                    size="sm"
                    :href="quotesIndex({ query: { status: 'all' } }).url"
                    >Limpar filtros</AppButton
                >
            </EmptyState>
            <template v-else>
                <div class="overflow-x-auto">
                    <DataTable interactive edge
                        ><template #head>
                            <th>Referência</th>
                            <th class="max-sm:hidden">Cliente</th>
                            <th class="max-sm:hidden">Validade</th>
                            <th class="max-sm:hidden">Estado</th>
                            <th class="text-right">Total</th>
                        </template>
                        <tr
                            v-for="quote in quotes.data"
                            :key="quote.public_id"
                            class="hover:bg-[var(--ui-wash)]"
                        >
                            <td>
                                <Link
                                    data-nav-row
                                    :href="editQuote.url(quote.public_id)"
                                    class="rounded numeric text-[0.8125rem] font-semibold text-[var(--ui-ink)] focus-ring hover:underline hover:decoration-[var(--ui-line-strong)] hover:underline-offset-2"
                                >
                                    {{ quote.reference }}
                                </Link>
                                <p
                                    v-if="quote.converted_document"
                                    class="mt-px text-xs text-[var(--ui-positive)]"
                                >
                                    Passou a
                                    {{
                                        quote.converted_document.document_no ??
                                        'rascunho'
                                    }}
                                </p>
                                <!-- Phone: the customer, validity and state under the reference. -->
                                <p
                                    class="mt-0.5 truncate text-xs text-[var(--ui-ink-2)] sm:hidden"
                                >
                                    {{ quote.customer_name }}
                                </p>
                                <p
                                    class="mt-1 flex flex-wrap items-center gap-1.5 text-xs sm:hidden"
                                >
                                    <StatusBadge
                                        :tone="
                                            statusTone[quote.status] ??
                                            'neutral'
                                        "
                                        :label="quote.status_label"
                                    />
                                    <span
                                        class="numeric"
                                        :class="
                                            quote.has_lapsed
                                                ? 'text-[var(--ui-warning)]'
                                                : 'text-[var(--ui-ink-3)]'
                                        "
                                        >até
                                        {{
                                            formatDate(quote.valid_until)
                                        }}</span
                                    >
                                </p>
                            </td>
                            <td
                                class="text-sm text-[var(--ui-ink)] max-sm:hidden"
                            >
                                <div class="flex items-center gap-2.5">
                                    <EntityAvatar
                                        :name="quote.customer_name"
                                        class="max-lg:hidden"
                                    /><span
                                        class="max-w-[25vw] truncate font-medium"
                                        >{{ quote.customer_name }}</span
                                    >
                                </div>
                            </td>
                            <td
                                class="numeric text-[0.8125rem] whitespace-nowrap max-sm:hidden"
                                :class="
                                    quote.has_lapsed
                                        ? 'text-[var(--ui-warning)]'
                                        : 'text-[var(--ui-ink-2)]'
                                "
                            >
                                {{ formatDate(quote.valid_until) }}
                            </td>
                            <td class="max-sm:hidden">
                                <StatusBadge
                                    :tone="
                                        statusTone[quote.status] ?? 'neutral'
                                    "
                                    :label="quote.status_label"
                                />
                            </td>
                            <td
                                class="text-right numeric text-[0.8125rem] font-semibold whitespace-nowrap text-[var(--ui-ink)]"
                            >
                                {{ money(quote.gross_total_minor) }}
                            </td>
                        </tr>
                    </DataTable>
                </div>

                <RegisterFooter :page="quotes" class="mx-4 sm:mx-6 lg:mx-8" />
            </template>
        </div>
    </AppLayout>
</template>
