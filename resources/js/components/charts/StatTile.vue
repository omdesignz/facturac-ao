<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        label: string;
        value: string;
        /** The currency, set quieter than the figure it belongs to. */
        unit?: string;
        detail?: string;
        /** Previous-period value, in the same unit, to derive the change from. */
        previous?: number;
        current?: number;
        /** For debts a rise is not good news; null for tax, which is neither. */
        higherIsBetter?: boolean | null;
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
            Math.abs(percent) < 0.5
                ? ('flat' as const)
                : percent > 0
                  ? ('up' as const)
                  : ('down' as const),
    };
});

const changeIsGood = computed(() => {
    if (
        props.higherIsBetter === null ||
        change.value === null ||
        change.value.direction === 'flat'
    ) {
        return null;
    }

    return (change.value.direction === 'up') === props.higherIsBetter;
});

/** "+12 %", "−100 %": signed, so the figure reads without its arrow. */
const changeText = computed(() => {
    if (change.value === null || change.value.direction === 'flat') {
        return 'sem variação';
    }

    const figure = Math.abs(change.value.percent).toFixed(0);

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
    <div class="min-w-0 px-4 py-4 sm:px-5">
        <p class="text-xs text-[var(--ui-ink-2)]">{{ label }}</p>

        <!-- Proportional figures on the headline number: tabular digits make a
             large standalone value look loose. -->
        <p
            :class="[
                valueTone,
                'mt-1.5 text-lg/6 font-semibold tracking-[-0.02em] [overflow-wrap:anywhere] lining-nums sm:text-xl/7',
            ]"
        >
            {{ value
            }}<span
                v-if="unit"
                class="ms-1 text-xs font-medium tracking-normal text-[var(--ui-ink-3)]"
                >{{ unit }}</span
            >
        </p>

        <p
            class="mt-1 flex flex-wrap items-baseline gap-x-1.5 text-xs text-[var(--ui-ink-3)]"
        >
            <span
                v-if="change"
                :class="[
                    changeIsGood === null
                        ? ''
                        : changeIsGood
                          ? 'font-medium text-[var(--ui-positive)]'
                          : 'font-medium text-[var(--ui-critical)]',
                    'tabular-nums',
                ]"
            >
                <span v-if="change.direction !== 'flat'" class="sr-only">{{
                    change.direction === 'up' ? 'Subiu ' : 'Desceu '
                }}</span>
                {{ changeText }}
            </span>

            <span v-else-if="previous !== undefined && current !== undefined">
                {{ current > 0 ? 'novo neste período' : 'sem movimento' }}
            </span>

            <!-- The page says once what the figures are held against; a screen
                 reader still hears it with each one. -->
            <span
                v-if="comparisonLabel && (change || previous !== undefined)"
                class="sr-only"
            >
                face a {{ comparisonLabel.toLowerCase() }}
            </span>

            <span v-if="detail">{{ detail }}</span>
        </p>
    </div>
</template>
