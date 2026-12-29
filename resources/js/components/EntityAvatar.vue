<script setup lang="ts">
import { Building2 } from '@lucide/vue';
import { initials } from '@/lib/initials';

withDefaults(
    defineProps<{ name?: string | null; size?: 'sm' | 'md' | 'lg' }>(),
    { name: null, size: 'md' },
);
const sizes = {
    sm: 'size-7 text-[0.6875rem]',
    md: 'size-8 text-xs',
    lg: 'size-11 text-sm',
};
</script>

<template>
    <span
        aria-hidden="true"
        :class="[
            'inline-grid shrink-0 place-items-center rounded-full bg-[var(--ui-well)] font-medium tracking-[-0.025em] text-[var(--ui-ink-2)]',
            sizes[size],
        ]"
    >
        <template v-if="name">{{ initials(name) }}</template>
        <Building2 v-else class="size-4" />
    </span>
</template>
