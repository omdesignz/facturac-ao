<script setup lang="ts" generic="T extends string">
import { useResizeObserver } from '@vueuse/core';
import { onMounted, ref, watch } from 'vue';

const props = defineProps<{
    label: string;
    modelValue: T;
    navRows?: boolean;
    compactCounts?: boolean;
    options: { value: T; label: string; count?: number; attention?: boolean }[];
}>();
defineEmits<{ 'update:modelValue': [value: T] }>();

const rail = ref<HTMLDivElement | null>(null);

const fadeStart = ref(false);
const fadeEnd = ref(false);

function measure(): void {
    const strip = rail.value;

    if (!strip) {
        return;
    }

    fadeStart.value = strip.scrollLeft > 1;
    fadeEnd.value =
        strip.scrollWidth - strip.scrollLeft - strip.clientWidth > 1;
}

useResizeObserver(rail, revealActive);

/** Scroll the strip only. A shared, filtered URL should not scroll the page. */
function revealActive(): void {
    const strip = rail.value;
    const active = strip?.querySelector<HTMLElement>('[aria-pressed=true]');

    if (!strip || !active) {
        return;
    }

    const edge = strip.getBoundingClientRect();
    const item = active.getBoundingClientRect();

    if (item.left < edge.left) {
        strip.scrollLeft -= edge.left - item.left + 12;
    } else if (item.right > edge.right) {
        strip.scrollLeft += item.right - edge.right + 12;
    }

    measure();
}

onMounted(revealActive);
watch(() => props.modelValue, revealActive, { flush: 'post' });
</script>

<template>
    <div
        ref="rail"
        :aria-label="label"
        role="group"
        :style="{
            maskImage:
                fadeStart || fadeEnd
                    ? 'linear-gradient(to right,' +
                      (fadeStart ? 'transparent, black 1.5rem' : 'black') +
                      ',' +
                      (fadeEnd
                          ? 'black calc(100% - 1.5rem), transparent'
                          : 'black') +
                      ')'
                    : undefined,
        }"
        @scroll.passive="measure"
        class="flex min-w-0 [scrollbar-width:none] items-center gap-2 overflow-x-auto overscroll-x-contain min-[24rem]:gap-2.5 sm:gap-6"
    >
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            :aria-pressed="modelValue === option.value"
            :data-nav-row="navRows ? '' : undefined"
            :aria-current="
                navRows && modelValue === option.value ? 'true' : undefined
            "
            :class="[
                'relative flex min-h-11 shrink-0 items-center gap-1 rounded-t-md py-3 text-xs font-[550] focus-visible:outline-2 focus-visible:outline-offset-[-3px] focus-visible:outline-accent-500 motion-safe:transition-colors min-[24rem]:gap-1.5 min-[24rem]:text-[0.78125rem] sm:gap-2 sm:px-px sm:py-3.5 sm:text-[0.84375rem]',
                modelValue === option.value
                    ? 'text-[var(--ui-ink)]'
                    : 'text-[var(--ui-ink-3)] hover:text-[var(--ui-ink)]',
            ]"
            @click="
                modelValue !== option.value &&
                $emit('update:modelValue', option.value)
            "
        >
            {{ option.label }}
            <span
                v-if="option.count !== undefined"
                :class="[
                    'rounded-md px-1.5 py-0.5 text-[0.71875rem]/4 font-semibold tabular-nums',
                    compactCounts &&
                        !(option.attention && option.count > 0) &&
                        (modelValue === option.value
                            ? 'max-[24rem]:sr-only'
                            : 'max-[33rem]:sr-only'),
                    option.attention && option.count > 0
                        ? 'bg-[var(--ui-critical-wash)] text-[var(--ui-critical)]'
                        : modelValue === option.value
                          ? 'bg-[var(--ui-well)] text-[var(--ui-ink)]'
                          : 'text-[var(--ui-ink-3)]',
                ]"
                >{{ option.count }}</span
            >
            <span
                aria-hidden="true"
                class="absolute inset-x-0 bottom-0 h-0.5 rounded-t-sm bg-[var(--ui-ink)] motion-safe:transition-transform"
                :class="
                    modelValue === option.value ? 'scale-x-100' : 'scale-x-0'
                "
            />
        </button>
    </div>
</template>
