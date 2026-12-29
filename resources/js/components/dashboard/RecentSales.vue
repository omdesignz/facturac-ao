<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import { displayDate } from '@/lib/dates';
import { displayMoney } from '@/lib/purchases';
import { index } from '@/routes/documents';

export interface Sale {
    id: string;
    number: string | null;
    customer: string;
    date: string;
    gross: number;
    balance: 'cleared' | 'overdue' | 'current' | 'review';
}
defineProps<{ sales?: Sale[]; currency: string }>();
const labels = {
    cleared: 'Sem saldo',
    overdue: 'Em atraso',
    current: 'Por vencer',
    review: 'A rever',
};
</script>
<template>
    <section
        v-if="!sales || sales.length"
        aria-labelledby="recent-sales"
        class="recent-sales"
    >
        <header
            class="flex flex-wrap items-center justify-between gap-2 pb-3.5"
        >
            <h2
                id="recent-sales"
                class="text-[0.9375rem] font-semibold tracking-[-0.02em]"
            >
                Vendas recentes
            </h2>
            <Link
                :href="index.url()"
                class="inline-flex items-center gap-1 rounded-md py-1 text-[0.8125rem] font-medium text-[var(--ui-ink-2)] underline-offset-4 focus-ring hover:text-[var(--ui-ink)] hover:underline"
            >
                Ver todas<ArrowUpRight class="size-3.5" aria-hidden="true" />
            </Link>
        </header>
        <div
            v-if="!sales"
            role="status"
            aria-label="A carregar vendas"
            class="space-y-3 motion-safe:animate-pulse"
        >
            <div
                v-for="n in 4"
                :key="n"
                class="h-10 rounded bg-[var(--ui-head)]"
            />
        </div>
        <div v-else>
            <div class="sale-row sale-labels" aria-hidden="true">
                <span>Cliente</span><span>Data</span><span>Cobrança</span
                ><span class="text-end">Total</span>
            </div>
            <Link
                v-for="sale in sales"
                :key="sale.id"
                :href="index.url({ query: { documento: sale.id } })"
                class="sale-row focus-ring"
            >
                <span class="sale-customer">
                    <span
                        class="block truncate font-medium"
                        :title="sale.customer"
                        >{{ sale.customer }}</span
                    >
                    <span
                        class="block truncate text-xs text-[var(--ui-ink-3)]"
                        :title="sale.number ?? undefined"
                        >{{ sale.number }}</span
                    >
                </span>
                <time :datetime="sale.date">{{ displayDate(sale.date) }}</time>
                <span class="sale-status"
                    ><span aria-hidden="true" :data-balance="sale.balance" />{{
                        labels[sale.balance]
                    }}</span
                >
                <span class="sale-amount">{{
                    displayMoney(sale.gross, currency)
                }}</span>
            </Link>
        </div>
    </section>
</template>
<style scoped>
.recent-sales {
    container-type: inline-size;
}
.sale-row {
    display: grid;
    grid-template-columns:
        minmax(0, 1.8fr) minmax(5rem, 0.75fr) minmax(6rem, 0.8fr)
        minmax(6.75rem, 1fr);
    gap: 1rem;
    align-items: center;
    padding-block: 0.875rem;
    border-block-start: 1px solid var(--ui-line);
    font-size: 0.84375rem;
    line-height: 1.55;
}
.sale-labels {
    border-block-start: 0;
    color: var(--ui-ink-3);
    font-size: 0.78125rem;
    font-weight: 500;
    padding-block: 0.375rem 0.625rem;
}
.sale-customer {
    min-inline-size: 0;
}
.sale-amount {
    text-align: end;
    font-variant-numeric: tabular-nums;
    font-weight: 550;
    overflow-wrap: anywhere;
}
.sale-status,
time {
    color: var(--ui-ink-2);
    font-size: 0.8125rem;
}
.sale-status {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.sale-status span {
    display: block;
    inline-size: 0.4375rem;
    block-size: 0.4375rem;
    border-radius: 50%;
    flex: none;
}
@media (hover: hover) {
    a.sale-row:hover {
        background: var(--ui-head);
        box-shadow:
            -0.5rem 0 var(--ui-head),
            0.5rem 0 var(--ui-head);
    }
}
@container (inline-size < 34rem) {
    .sale-row {
        grid-template-columns: minmax(0, 1fr) minmax(0, auto);
        gap: 0.125rem 0.625rem;
    }
    .sale-labels {
        display: none;
    }
    .sale-amount {
        grid-area: 1/2;
        align-self: start;
    }
    .sale-status {
        grid-area: 2/2;
        justify-self: end;
    }
    time {
        grid-area: 2/1;
    }
    .sale-status,
    time {
        font-size: 0.75rem;
    }
}
</style>
