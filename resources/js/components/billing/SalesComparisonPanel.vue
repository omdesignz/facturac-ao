<script setup lang="ts">
import SalesChange from '@/components/billing/SalesChange.vue';
import { formatMinor, formatSalesPeriod } from '@/lib/packages';
import type { PeriodComparison, SalesFigures } from '@/lib/packages';

defineProps<{
    total: SalesFigures;
    comparison?: PeriodComparison | null;
    documents?: number;
    buyers?: number;
    embedded?: boolean;
}>();
</script>
<template>
    <div
        class="@container/stats"
        :class="{ 'rounded-2xl surface p-4 sm:px-5': !embedded }"
    >
        <dl
            class="grid grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] items-start gap-y-4"
            :class="{
                '@min-[37rem]/stats:grid-cols-[1.4fr_1fr_1fr_1fr]':
                    buyers !== undefined && documents !== undefined,
                '@min-[30rem]/stats:grid-cols-[1.4fr_1fr_1fr]':
                    (buyers === undefined) !== (documents === undefined),
            }"
        >
            <div class="min-w-0 pe-3">
                <dt
                    class="flex items-center gap-2 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                >
                    <span
                        v-if="embedded"
                        class="inline-flex h-0.5 w-4 shrink-0 items-center justify-center bg-[var(--sales-line)]"
                        aria-hidden="true"
                        ><span
                            class="size-1.5 rounded-full bg-[var(--sales-line)]"
                    /></span>
                    Receita bruta
                </dt>
                <dd
                    class="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1 @max-[26rem]/stats:flex-col"
                >
                    <strong
                        class="text-xl font-[650] tracking-[-0.035em] wrap-anywhere text-[var(--ui-ink)] tabular-nums @min-[26rem]/stats:text-[1.65rem]"
                    >
                        {{ formatMinor(total.revenue_minor) }}
                        <span
                            class="text-sm font-medium tracking-normal text-[var(--ui-ink-2)]"
                            >Kz</span
                        >
                    </strong>
                    <SalesChange
                        v-if="comparison"
                        :percent="comparison.total.revenue_change_percent"
                        badge
                    />
                </dd>
                <dd
                    v-if="comparison"
                    class="mt-1 text-xs wrap-anywhere text-[var(--ui-ink-3)] tabular-nums"
                >
                    Antes
                    {{ formatMinor(comparison.total.previous_revenue_minor) }}
                    Kz
                </dd>
            </div>
            <div
                class="min-w-0 border-s border-[var(--ui-hairline)] ps-3 @min-[26rem]/stats:ps-5"
            >
                <dt
                    class="flex items-center gap-2 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                >
                    <span
                        v-if="embedded"
                        class="size-2.5 shrink-0 rounded-[3px] bg-[var(--sales-bars)]"
                        aria-hidden="true"
                    />
                    Vendas
                </dt>
                <dd
                    class="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1 @max-[26rem]/stats:flex-col"
                >
                    <strong
                        class="text-xl font-[650] tracking-[-0.035em] wrap-anywhere text-[var(--ui-ink)] tabular-nums @min-[26rem]/stats:text-[1.65rem]"
                        >{{ total.sales_count.toLocaleString('pt-AO') }}</strong
                    >
                    <SalesChange
                        v-if="comparison"
                        :percent="comparison.total.sales_change_percent"
                        badge
                    />
                </dd>
                <dd
                    v-if="comparison"
                    class="mt-1 text-xs wrap-anywhere text-[var(--ui-ink-3)] tabular-nums"
                >
                    Antes
                    {{
                        comparison.total.previous_sales_count.toLocaleString(
                            'pt-AO',
                        )
                    }}
                </dd>
            </div>
            <div
                v-if="documents !== undefined"
                class="min-w-0 border-[var(--ui-hairline)] pe-2 @min-[37rem]/stats:border-s @min-[37rem]/stats:ps-5"
                :class="{
                    '@max-[30rem]/stats:col-span-2 @max-[30rem]/stats:flex @max-[30rem]/stats:items-center @max-[30rem]/stats:justify-between @max-[30rem]/stats:border-t @max-[30rem]/stats:pt-2 @min-[30rem]/stats:border-s @min-[30rem]/stats:ps-5':
                        buyers === undefined,
                }"
            >
                <dt class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]">
                    Documentos
                </dt>
                <dd
                    class="mt-1 text-xl font-[650] tracking-[-0.035em] wrap-anywhere text-[var(--ui-ink)] tabular-nums @min-[26rem]/stats:text-[1.65rem]"
                >
                    {{ documents.toLocaleString('pt-AO') }}
                </dd>
            </div>
            <div
                v-if="buyers !== undefined"
                class="min-w-0 border-[var(--ui-hairline)] @min-[30rem]/stats:border-s @min-[30rem]/stats:ps-5"
                :class="
                    documents !== undefined
                        ? 'border-s ps-3'
                        : '@max-[30rem]/stats:col-span-2 @max-[30rem]/stats:flex @max-[30rem]/stats:items-center @max-[30rem]/stats:justify-between @max-[30rem]/stats:border-t @max-[30rem]/stats:pt-2'
                "
            >
                <dt class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]">
                    Empresas
                </dt>
                <dd
                    class="mt-1 text-xl font-[650] tracking-[-0.035em] wrap-anywhere text-[var(--ui-ink)] tabular-nums @min-[26rem]/stats:text-[1.65rem]"
                >
                    {{ buyers.toLocaleString('pt-AO') }}
                </dd>
            </div>
        </dl>
        <p
            v-if="comparison"
            class="mt-3 text-xs/5 text-[var(--ui-ink-3)] tabular-nums"
        >
            <span class="sr-only">Comparação com o período anterior</span
            >Período anterior · {{ formatSalesPeriod(comparison) }}
        </p>
    </div>
</template>
