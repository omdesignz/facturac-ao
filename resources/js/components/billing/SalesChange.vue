<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
    percent: number | null;
    badge?: boolean;
    noPreviousSalesLabel?: string;
    maximumFractionDigits?: 2 | 3;
}>();
const label = computed(() => {
    const change = props.percent;

    if (change === null) {
        return props.noPreviousSalesLabel ?? 'Novo';
    }

    if (change === 0) {
        return '0%';
    }

    const magnitude = Math.abs(change);
    const digits = props.maximumFractionDigits ?? 2;
    const minimum = 10 ** -digits;

    if (magnitude < minimum) {
        return (
            (change > 0 ? '↑ <' : '↓ <') + minimum.toLocaleString('pt-AO') + '%'
        );
    }

    const number = magnitude.toLocaleString('pt-AO', {
        maximumFractionDigits: digits,
    });

    return (change > 0 ? '+' : '−') + number + '%';
});
</script>

<template>
    <span
        class="numeric text-xs font-semibold whitespace-nowrap"
        :class="[
            badge && [
                'rounded-md px-1.5 py-0.5',
                percent === null || percent === 0
                    ? 'bg-[var(--ui-wash)]'
                    : percent > 0
                      ? 'bg-[var(--ui-positive-wash)]'
                      : 'bg-[var(--ui-critical-wash)]',
            ],
            percent === null || percent === 0
                ? 'text-[var(--ui-ink-2)]'
                : percent > 0
                  ? 'text-[var(--ui-positive)]'
                  : 'text-[var(--ui-critical)]',
        ]"
        :title="percent === null ? 'Sem vendas no período anterior' : undefined"
    >
        {{ label }}
        <span v-if="percent === null" class="sr-only"
            >Sem vendas no período anterior</span
        >
    </span>
</template>
