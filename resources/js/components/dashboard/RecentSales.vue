<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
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
const styles = {
    cleared: {
        label: 'Sem saldo',
        classes: 'text-[var(--ui-positive)] bg-[var(--ui-positive-wash)]',
    },
    overdue: {
        label: 'Em atraso',
        classes: 'text-[var(--ui-critical)] bg-[var(--ui-critical-wash)]',
    },
    current: {
        label: 'Por vencer',
        classes: 'text-[var(--ui-gold-ink)] bg-[var(--ui-gold-wash)]',
    },
    review: {
        label: 'A rever',
        classes: 'text-[var(--ui-critical)] bg-[var(--ui-critical-wash)]',
    },
};
</script>
<template>
    <section
        v-if="!sales || sales.length"
        aria-labelledby="recent-sales"
        class="min-w-0 overflow-clip rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
    >
        <header
            class="flex flex-wrap items-center justify-between gap-2 px-5 pt-4 pb-3.5"
        >
            <h2
                id="recent-sales"
                class="text-[0.9375rem] font-semibold tracking-[-0.02em]"
            >
                Vendas recentes
            </h2>
            <Link
                :href="index.url()"
                class="inline-flex items-center gap-1 rounded-md py-1 text-[0.78125rem] font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                >Ver todas<ArrowUpRight class="size-3.5" aria-hidden="true"
            /></Link>
        </header>
        <div
            v-if="!sales"
            role="status"
            aria-label="A carregar vendas"
            class="space-y-3 p-5 motion-safe:animate-pulse"
        >
            <div
                v-for="n in 4"
                :key="n"
                class="h-10 rounded-lg bg-[var(--ui-head)]"
            />
        </div>
        <div v-else>
            <div
                class="hidden grid-cols-[minmax(0,1.8fr)_0.9fr_1fr_minmax(7rem,1fr)] items-center gap-3 border-y border-[var(--ui-line)] bg-[var(--ui-head)] px-5 py-2.5 text-xs font-medium text-[var(--ui-ink-3)] md:grid"
                aria-hidden="true"
            >
                <span>Cliente</span><span>Data</span><span>Cobrança</span
                ><span class="text-end">Total</span>
            </div>
            <Link
                v-for="sale in sales"
                :key="sale.id"
                :href="index.url({ query: { documento: sale.id } })"
                class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 border-b border-[var(--ui-line)] px-5 py-3.5 text-[0.8125rem] focus-ring transition-colors last:border-b-0 hover:bg-[var(--ui-head)] focus-visible:-outline-offset-2 md:grid-cols-[minmax(0,1.8fr)_0.9fr_1fr_minmax(7rem,1fr)] md:gap-3"
            >
                <div class="flex min-w-0 items-center gap-2.5">
                    <EntityAvatar :name="sale.customer" size="sm" />
                    <span class="min-w-0">
                        <span
                            class="block truncate font-semibold"
                            :title="sale.customer"
                            >{{ sale.customer }}</span
                        >
                        <span
                            class="mt-0.5 block truncate text-xs text-[var(--ui-ink-3)]"
                            >{{ sale.number }}</span
                        >
                    </span>
                </div>
                <span
                    class="row-start-2 text-xs text-[var(--ui-ink-3)] max-md:ps-[2.625rem] md:row-auto md:text-[0.8125rem]"
                    >{{ displayDate(sale.date) }}</span
                >
                <span class="max-md:justify-self-end">
                    <span
                        class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs leading-4 font-medium whitespace-nowrap"
                        :class="styles[sale.balance].classes"
                        ><span
                            class="size-1.5 rounded-full bg-current"
                            aria-hidden="true"
                        />{{ styles[sale.balance].label }}</span
                    >
                </span>
                <span
                    class="col-start-2 row-start-1 text-right text-sm font-semibold tabular-nums md:col-auto md:row-auto"
                    >{{ displayMoney(sale.gross, currency) }}</span
                >
            </Link>
        </div>
    </section>
</template>
