<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight, ChevronRight, Tag } from '@lucide/vue';
import { plural } from '@/lib/plural';
import { displayMoney } from '@/lib/purchases';
import { index } from '@/routes/expenses';

export interface PurchaseSummary {
    from: string;
    to: string;
    pending: number;
    totals: {
        currency: string;
        amount: string;
        count: number;
        suppliers: number;
    }[];
}

const props = defineProps<{
    summary?: PurchaseSummary | null;
    period: string;
}>();

function register(uncategorised = false): string {
    return index.url({
        query: {
            from: props.summary?.from,
            to: props.summary?.to,
            category: uncategorised ? 'uncategorised' : undefined,
        },
    });
}
</script>

<template>
    <section
        v-if="summary !== null"
        class="min-w-0 overflow-clip rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
        aria-label="Despesas importadas este mês"
    >
        <div
            v-if="!summary"
            class="space-y-3 p-5 motion-safe:animate-pulse"
            role="status"
            aria-label="A carregar despesas"
        >
            <div class="h-4 w-44 max-w-full rounded bg-[var(--ui-wash)]" />
            <div class="h-7 w-32 max-w-full rounded bg-[var(--ui-head)]" />
            <div class="h-3.5 w-56 max-w-full rounded bg-[var(--ui-head)]" />
        </div>
        <template v-else>
            <Link
                :href="register()"
                class="group block rounded-2xl px-5 pt-4 pb-5 focus-ring transition-colors hover:bg-[var(--ui-head)] focus-visible:-outline-offset-2"
            >
                <div class="flex items-center justify-between gap-2">
                    <h2
                        class="text-[0.9375rem] font-semibold tracking-[-0.02em]"
                    >
                        Despesas de {{ period }}
                    </h2>
                    <ArrowUpRight
                        aria-hidden="true"
                        class="size-4 shrink-0 text-[var(--ui-ink-3)] group-hover:text-[var(--ui-ink)]"
                    />
                </div>
                <div class="mt-4 grid gap-3 divide-y divide-[var(--ui-line)]">
                    <div
                        v-for="item in summary.totals"
                        :key="item.currency"
                        class="pb-3 last:pb-0"
                    >
                        <p
                            class="text-[1.5rem]/7 font-semibold tracking-[-0.04em] wrap-anywhere tabular-nums"
                        >
                            {{ displayMoney(item.amount, item.currency) }}
                        </p>
                        <p
                            class="mt-1.5 text-[0.8125rem] text-[var(--ui-ink-2)]"
                        >
                            {{ plural(item.count, 'despesa', 'despesas') }} ·
                            {{
                                plural(
                                    item.suppliers,
                                    'fornecedor',
                                    'fornecedores',
                                )
                            }}
                        </p>
                    </div>
                </div>
            </Link>
            <Link
                v-if="summary.pending"
                :href="register(true)"
                class="flex min-h-11 items-center gap-2.5 border-t border-[var(--ui-hairline)] px-5 py-3 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-head)] focus-visible:-outline-offset-2"
            >
                <Tag
                    class="size-4 shrink-0 text-[var(--ui-gold-ink)]"
                    aria-hidden="true"
                />
                {{ plural(summary.pending, 'despesa', 'despesas') }} por
                classificar
                <ChevronRight
                    class="ms-auto size-4 shrink-0 text-[var(--ui-ink-3)]"
                    aria-hidden="true"
                />
            </Link>
        </template>
    </section>
</template>
