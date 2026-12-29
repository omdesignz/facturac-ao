<script setup lang="ts">
import { X } from '@lucide/vue';

defineProps<{
    label: string;
    clearLabel: string;
}>();
defineEmits<{ clear: [] }>();
</script>

<template>
    <div
        data-selection-tray
        role="group"
        :aria-label="label"
        class="fixed inset-x-0 bottom-0 z-30 mx-auto flex w-full max-w-full items-center gap-2 border-t border-[var(--ui-hairline)] bg-[var(--ui-pop)] px-3 pt-2.5 pb-[calc(.625rem+env(safe-area-inset-bottom))] shadow-[0_-4px_16px_#12204308] sm:gap-4 sm:px-5 lg:sticky lg:inset-be-6 lg:z-20 lg:w-fit lg:rounded-2xl lg:border lg:p-2 lg:shadow-[var(--ui-pop-shadow)]"
        @keydown.esc.stop.prevent="$emit('clear')"
    >
        <button
            type="button"
            class="icon-button shrink-0 rounded-lg text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-head)]"
            :aria-label="clearLabel"
            :title="clearLabel"
            @click="$emit('clear')"
        >
            <X class="size-[1.125rem]" aria-hidden="true" />
        </button>
        <div
            aria-live="polite"
            class="min-w-0 flex-1 pe-1 sm:pe-3 lg:flex-initial"
        >
            <slot name="summary" />
        </div>
        <slot />
    </div>
</template>
