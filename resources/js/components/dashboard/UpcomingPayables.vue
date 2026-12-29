<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight, ChevronRight } from '@lucide/vue';
import { displayDate } from '@/lib/dates';
import { displayMoney } from '@/lib/purchases';
import { index } from '@/routes/expenses';
import { show } from '@/routes/payables';

export interface PayableSummary {
    from: string;
    to: string;
    count: number;
    totals: { currency: string; open: string }[];
    items: {
        id: string;
        supplier: string;
        number: string;
        due: string;
        open: number;
        currency: string;
    }[];
}
defineProps<{ summary: PayableSummary }>();
</script>
<template>
    <section
        aria-labelledby="due-purchases"
        class="grid min-w-0 items-start gap-5 border-t border-[var(--ui-line)] pt-6 lg:grid-cols-[minmax(14rem,1fr)_minmax(0,2fr)]"
    >
        <div>
            <h2
                id="due-purchases"
                class="text-base font-semibold tracking-tight"
            >
                A pagar a fornecedores
            </h2>
            <p class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)]">
                Em atraso e nos próximos 30 dias
            </p>
            <p
                v-for="total in summary.totals"
                :key="total.currency"
                class="mt-3 text-2xl font-[650] tracking-tight wrap-anywhere tabular-nums"
            >
                {{ displayMoney(total.open, total.currency) }}
            </p>
            <Link
                :href="
                    index.url({
                        query: { payment: 'open', due_by: summary.to },
                    })
                "
                class="mt-3 inline-flex items-center gap-1 text-sm font-medium focus-ring hover:underline"
                >Ver despesas ({{ summary.count }})<ArrowUpRight
                    aria-hidden="true"
                    class="size-4"
            /></Link>
        </div>
        <div class="min-w-0 divide-y divide-[var(--ui-hairline)]">
            <Link
                v-for="item in summary.items"
                :key="item.id"
                :href="show.url(item.id)"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 py-3 text-sm focus-ring first:pt-0 hover:bg-[var(--ui-wash)]"
            >
                <span class="min-w-32 flex-1 wrap-anywhere"
                    ><span class="block font-medium">{{ item.supplier }}</span
                    ><span class="text-xs text-[var(--ui-ink-2)]"
                        >{{ item.number }} ·
                        <span
                            :class="
                                item.due < summary.from
                                    ? 'text-[var(--ui-critical)]'
                                    : ''
                            "
                            >{{
                                item.due < summary.from
                                    ? 'Venceu'
                                    : item.due === summary.from
                                      ? 'Hoje'
                                      : 'Vence'
                            }}
                            {{ displayDate(item.due) }}</span
                        ></span
                    ></span
                >
                <span class="font-semibold tabular-nums">{{
                    displayMoney(item.open, item.currency)
                }}</span
                ><ChevronRight
                    class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                    aria-hidden="true"
                />
            </Link>
        </div>
    </section>
</template>
