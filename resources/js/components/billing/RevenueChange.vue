<script setup lang="ts">
import SalesChange from '@/components/billing/SalesChange.vue';
import { formatMinor } from '@/lib/packages';
import type { SalesComparison } from '@/lib/packages';

defineProps<{ comparison: SalesComparison }>();
</script>

<template>
    <span
        class="flex flex-wrap items-baseline gap-x-1.5 numeric text-xs text-[var(--ui-ink-2)]"
    >
        <span class="[overflow-wrap:anywhere]"
            >Antes {{ formatMinor(comparison.previous_revenue_minor) }} Kz</span
        >
        <SalesChange
            v-if="comparison.revenue_change_percent !== null"
            :percent="comparison.revenue_change_percent"
            :maximum-fraction-digits="3"
        />
        <span v-else class="sr-only"
            >Sem receita no período anterior para calcular a variação.</span
        >
    </span>
</template>
