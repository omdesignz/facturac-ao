<script setup lang="ts">
import type { Component } from 'vue';

/**
 * The heading every form section opens with: an icon, the title and one
 * line saying what the card is for. One component so the invoice, the quote and
 * the transport guide read as the same screen in three places.
 */
defineProps<{
    icon?: Component;
}>();
</script>

<template>
    <div class="flex items-center gap-2.5">
        <span
            v-if="icon"
            class="grid size-5 shrink-0 place-items-center text-[var(--ui-ink-2)]"
        >
            <component
                :is="icon"
                class="size-[1.125rem]"
                :stroke-width="1.7"
                aria-hidden="true"
            />
        </span>
        <div class="min-w-0">
            <h2
                class="text-[0.9375rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]"
            >
                <slot />
            </h2>
            <p
                v-if="$slots.description"
                class="mt-0.5 text-xs/5 text-[var(--ui-ink-3)]"
            >
                <slot name="description" />
            </p>
        </div>
    </div>
</template>
