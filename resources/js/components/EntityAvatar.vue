<script setup lang="ts">
import { Building2 } from '@lucide/vue';
import { computed } from 'vue';
import { initials } from '@/lib/initials';

const props = withDefaults(
    defineProps<{ name?: string | null; size?: 'sm' | 'md' | 'lg' }>(),
    { name: null, size: 'md' },
);
const palettes = [
    'bg-[#e6edff] text-[#3c58a3] dark:bg-blue-400/15 dark:text-blue-200',
    'bg-[#e0f5f0] text-[#126b59] dark:bg-emerald-400/15 dark:text-emerald-200',
    'bg-[#f0e9ff] text-[#694bab] dark:bg-violet-400/15 dark:text-violet-200',
    'bg-[#ffecdc] text-[#a54c19] dark:bg-orange-400/15 dark:text-orange-200',
    'bg-[#dff2fc] text-[#1a6187] dark:bg-sky-400/15 dark:text-sky-200',
    'bg-[#fce5ee] text-[#994263] dark:bg-rose-400/15 dark:text-rose-200',
    'bg-[#edf3d7] text-[#516617] dark:bg-lime-400/15 dark:text-lime-200',
];
const sizes = {
    sm: 'size-8 text-[0.6875rem]',
    md: 'size-9 text-xs',
    lg: 'size-11 text-sm',
};
const palette = computed(() => {
    if (!props.name) {
        return 'bg-[var(--ui-well)] text-[var(--ui-ink-3)]';
    }

    const hash = Array.from(props.name.trim().toLocaleUpperCase()).reduce(
        (value, char) => (value * 31 + char.charCodeAt(0)) >>> 0,
        0,
    );

    return palettes[hash % palettes.length];
});
</script>

<template>
    <span
        aria-hidden="true"
        :class="[
            'inline-grid shrink-0 place-items-center rounded-full font-semibold tracking-[-0.025em]',
            palette,
            sizes[size],
        ]"
    >
        <template v-if="name">{{ initials(name) }}</template>
        <Building2 v-else class="size-4" />
    </span>
</template>
