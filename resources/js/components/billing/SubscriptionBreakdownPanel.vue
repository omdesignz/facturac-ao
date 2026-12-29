<script setup lang="ts">
import { computed } from 'vue';
import RevenueChange from '@/components/billing/RevenueChange.vue';
import { formatMinor } from '@/lib/packages';
import type { SubscriptionBreakdown } from '@/lib/packages';
import { plural } from '@/lib/plural';

const props = defineProps<{ breakdown: SubscriptionBreakdown }>();
const types = {
    new: { label: 'Novas subscrições', color: 'bg-[var(--viz-series-1)]' },
    renewals: { label: 'Renovações', color: 'bg-[var(--viz-series-2)]' },
};
const total = computed(
    () =>
        props.breakdown.new.revenue_minor +
        props.breakdown.renewals.revenue_minor,
);

function share(amount: number): string {
    return (amount / total.value).toLocaleString('pt-AO', {
        style: 'percent',
        maximumFractionDigits: 2,
    });
}
</script>

<template>
    <div class="@container mt-1 border-t border-[var(--ui-hairline)] pt-4">
        <dl
            aria-label="Receita de subscrições por tipo de compra"
            class="grid gap-3 @min-[17rem]:grid-cols-2 @min-[34rem]:gap-5"
        >
            <div
                v-for="(type, key) in types"
                :key="key"
                class="min-w-0 last:border-[var(--ui-hairline)] @min-[17rem]:last:border-s @min-[17rem]:last:ps-3 @min-[34rem]:last:ps-5"
            >
                <dt
                    class="flex items-center gap-2 text-xs font-medium text-[var(--ui-ink-2)] @min-[24rem]:text-[0.8125rem]"
                >
                    <span
                        aria-hidden="true"
                        class="size-2.5 shrink-0 rounded-[3px]"
                        :class="type.color"
                    />
                    {{ type.label }}
                </dt>
                <dd
                    class="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1 numeric"
                >
                    <strong
                        class="text-base font-[650] tracking-[-0.025em] [overflow-wrap:anywhere] text-[var(--ui-ink)] @min-[26rem]:text-xl"
                    >
                        {{ formatMinor(breakdown[key].revenue_minor) }} Kz
                    </strong>
                    <span class="text-xs text-[var(--ui-ink-2)]">
                        <template v-if="total"
                            >{{ share(breakdown[key].revenue_minor) }} da
                            receita de subscrições
                        </template>
                        <span class="inline-block">
                            <span v-if="total">·</span>
                            {{
                                plural(
                                    breakdown[key].sales_count,
                                    'compra',
                                    'compras',
                                )
                            }}
                        </span>
                    </span>
                </dd>
                <dd v-if="breakdown.comparison" class="mt-1">
                    <RevenueChange :comparison="breakdown.comparison[key]" />
                </dd>
            </div>
        </dl>
        <div
            v-if="total"
            class="mt-4 flex h-1.5 gap-0.5 overflow-hidden rounded-full"
            aria-hidden="true"
        >
            <div
                v-for="(type, key) in types"
                :key="key"
                :class="type.color"
                :style="{ flexGrow: breakdown[key].revenue_minor }"
            />
        </div>
    </div>
</template>
