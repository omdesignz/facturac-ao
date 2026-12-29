<script setup lang="ts">
import {
    CircleAlert,
    CircleCheck,
    Clock3,
    PencilLine,
    TriangleAlert,
} from '@lucide/vue';
import type { Component } from 'vue';

type StatusTone =
    | 'success'
    | 'active'
    | 'warning'
    | 'danger'
    | 'info'
    | 'neutral'
    | 'draft'
    | 'contingency';

withDefaults(
    defineProps<{
        label: string;
        tone?: StatusTone;
        /** Still moving. The clock already says so; kept so callers need not change. */
        pulse?: boolean;
    }>(),
    {
        tone: 'neutral',
        pulse: false,
    },
);

/** Routine states read as text. Exceptions retain a coloured background and an icon. */
const styles: Record<StatusTone, string> = {
    success: 'text-[var(--ui-positive)]',
    active: 'text-[var(--ui-ink-2)]',
    info: 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]',
    warning:
        'bg-[color-mix(in_oklch,var(--ui-warning)_13%,transparent)] text-[var(--ui-warning)]',
    danger: 'bg-[var(--ui-critical-wash)] text-[var(--ui-critical)]',
    contingency:
        'bg-[color-mix(in_oklch,var(--ui-warning)_13%,transparent)] text-[var(--ui-warning)]',
    neutral: 'text-[var(--ui-ink-2)]',
    draft: 'text-[var(--ui-ink-3)]',
};

const marks: Partial<Record<StatusTone, Component>> = {
    success: CircleCheck,
    info: Clock3,
    warning: TriangleAlert,
    danger: CircleAlert,
    contingency: TriangleAlert,
    draft: PencilLine,
};
</script>

<template>
    <span
        :title="label"
        :class="[
            styles[tone],
            ['warning', 'danger', 'contingency', 'info'].includes(tone)
                ? 'ps-1.5 pe-2'
                : '',
            'inline-flex h-[1.375rem] max-w-full min-w-0 items-center gap-1.5 rounded-[5px] text-[0.78125rem] font-medium whitespace-nowrap',
        ]"
    >
        <component
            :is="marks[tone]"
            v-if="marks[tone]"
            class="size-[0.8125rem] shrink-0"
            :stroke-width="1.85"
            aria-hidden="true"
        />
        <span
            v-if="tone === 'active'"
            class="size-1.5 shrink-0 rounded-full bg-[var(--ui-positive)]"
            aria-hidden="true"
        />
        <span class="truncate">{{ label }}</span>
    </span>
</template>
