<script setup lang="ts">
import { computed } from 'vue';
import type { Component } from 'vue';

const props = withDefaults(
    defineProps<{
        label: string;
        value: string;
        previousValue?: string;
        unit?: string;
        icon?: Component;
        accent?: 'gold' | 'teal' | 'blue' | 'purple';
        row?: boolean;
        detail?: string;
        /** Previous-period value, in the same unit, to derive the change from. */
        previous?: number;
        current?: number;
        /** For costs and debts, a rise is not good news. */
        higherIsBetter?: boolean;
        comparisonLabel?: string;
        tone?: 'neutral' | 'good' | 'warning' | 'critical';
    }>(),
    { higherIsBetter: true, tone: 'neutral' },
);

const change = computed(() => {
    if (props.previous === undefined || props.current === undefined) {
        return null;
    }

    if (props.previous === 0) {
        // A jump from nothing is not "infinity percent"; say it in words.
        return props.current === 0
            ? { percent: 0, direction: 'flat' as const }
            : null;
    }

    const percent =
        ((props.current - props.previous) / Math.abs(props.previous)) * 100;

    return {
        percent,
        direction:
            percent === 0
                ? ('flat' as const)
                : percent > 0
                  ? ('up' as const)
                  : ('down' as const),
    };
});

const changeIsGood = computed(() => {
    if (change.value === null || change.value.direction === 'flat') {
        return null;
    }

    return (change.value.direction === 'up') === props.higherIsBetter;
});

/** "+12 %", "−100 %": signed, so the figure reads without its arrow. */
const changeText = computed(() => {
    if (change.value === null || change.value.direction === 'flat') {
        return 'sem variação';
    }

    const magnitude = Math.abs(change.value.percent);
    const figure =
        magnitude < 0.1
            ? '<0,1'
            : magnitude.toLocaleString('pt-PT', { maximumFractionDigits: 1 });

    return `${change.value.direction === 'up' ? '+' : '−'}${figure}%`;
});

const valueTone = computed(
    () =>
        ({
            neutral: 'text-[var(--ui-ink)]',
            good: 'text-[var(--ui-positive)]',
            warning: 'text-[var(--ui-warning)]',
            critical: 'text-[var(--ui-critical)]',
        })[props.tone],
);
</script>

<template>
    <div
        :class="[
            'min-w-0',
            row
                ? 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 py-3.5'
                : '@container rounded-2xl bg-[var(--surface-raised)] p-3.5 shadow-[var(--ui-card-shadow)] sm:p-5',
        ]"
    >
        <p
            :class="[
                'flex min-w-0 items-center gap-2.5 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]',
                row && 'col-start-1 row-start-1',
            ]"
        >
            <span
                v-if="icon"
                class="hidden size-8 shrink-0 place-items-center rounded-[10px] sm:grid"
                :class="[
                    {
                        gold: 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]',
                        teal: 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]',
                        blue: 'bg-blue-50 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300',
                        purple: 'bg-violet-50 text-violet-700 dark:bg-violet-500/15 dark:text-violet-300',
                    }[accent ?? 'gold'],
                ]"
                ><component :is="icon" class="size-4" aria-hidden="true"
            /></span>
            {{ label }}
        </p>
        <p
            :class="[
                'font-semibold wrap-anywhere lining-nums',
                row
                    ? [
                          valueTone,
                          'col-start-2 row-span-2 row-start-1 text-end text-[1rem] tracking-[-0.025em]',
                      ]
                    : 'mt-3 text-[clamp(1rem,12cqi,1.6875rem)]/tight tracking-[-0.035em] text-[var(--ui-ink)]',
            ]"
        >
            {{ value
            }}<span
                v-if="unit"
                class="ms-1 text-[0.8125rem] font-medium tracking-normal text-[var(--ui-ink-2)]"
                >{{ unit }}</span
            >
        </p>
        <div
            :class="[
                'flex flex-wrap items-center gap-x-2 gap-y-1',
                row ? 'col-start-1 row-start-2 mt-1' : 'mt-2',
            ]"
        >
            <span
                v-if="change"
                :class="[
                    changeIsGood === null
                        ? 'bg-[var(--ui-well)] text-[var(--ui-ink-2)]'
                        : changeIsGood
                          ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                          : 'bg-[var(--ui-critical-wash)] text-[var(--ui-critical)]',
                    'inline-flex h-5 items-center rounded-md px-1.5 text-xs font-medium tabular-nums',
                ]"
            >
                <span v-if="change.direction !== 'flat'" class="sr-only">{{
                    change.direction === 'up' ? 'Subiu ' : 'Desceu '
                }}</span>
                {{ changeText }}
            </span>

            <span
                v-else-if="previous !== undefined && current !== undefined"
                class="text-xs text-[var(--ui-ink-3)]"
            >
                {{ current > 0 ? 'novo neste período' : 'sem movimento' }}
            </span>

            <span
                v-if="comparisonLabel && (change || previous !== undefined)"
                :class="row ? 'sr-only' : 'text-xs text-[var(--ui-ink-3)]'"
            >
                vs {{ comparisonLabel.toLowerCase() }}
            </span>

            <span v-if="previousValue" class="text-xs text-[var(--ui-ink-3)]"
                >Antes {{ previousValue }}</span
            >
            <span v-if="detail" class="text-xs text-[var(--ui-ink-3)]">
                {{ detail }}
            </span>
        </div>
    </div>
</template>
