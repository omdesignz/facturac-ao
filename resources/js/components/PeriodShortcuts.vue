<script setup lang="ts">
import { computed } from 'vue';
import { addDaysToIsoDate } from '@/lib/dates';

const props = defineProps<{
    today: string;
    start: string | null;
    end: string | null;
    fiscalYear?: boolean;
}>();
defineEmits<{ select: [start: string, end: string] }>();

const periods = computed(() => {
    const currentMonth = props.today.slice(0, 7) + '-01';
    const previousEnd = addDaysToIsoDate(currentMonth, -1) ?? currentMonth;

    return [
        { label: 'Este mês', start: currentMonth, end: props.today },
        {
            label: 'Mês anterior',
            start: previousEnd.slice(0, 7) + '-01',
            end: previousEnd,
        },
        props.fiscalYear
            ? {
                  label: 'Este ano',
                  start: props.today.slice(0, 4) + '-01-01',
                  end: props.today,
              }
            : {
                  label: 'Últimos 7 dias',
                  start: addDaysToIsoDate(props.today, -6) ?? props.today,
                  end: props.today,
              },
    ].filter(
        (period, index, all) =>
            all.findIndex(
                (other) =>
                    other.start === period.start && other.end === period.end,
            ) === index,
    );
});
</script>

<template>
    <div
        role="group"
        aria-label="Períodos rápidos"
        class="flex flex-wrap items-center gap-1.5"
    >
        <button
            v-for="period in periods"
            :key="period.label"
            type="button"
            class="rounded-lg bg-[var(--ui-head)] px-3 py-2 text-[0.8125rem] font-medium text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)] aria-pressed:bg-[var(--ui-gold-wash)] aria-pressed:text-[var(--ui-gold-ink)] aria-pressed:shadow-none pointer-coarse:min-h-11"
            :aria-pressed="start === period.start && end === period.end"
            @click="$emit('select', period.start, period.end)"
        >
            {{ period.label }}
        </button>
    </div>
</template>
