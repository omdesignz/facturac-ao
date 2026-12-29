<script setup lang="ts">
import { Search, X } from '@lucide/vue';
import { ref, useId } from 'vue';

/**
 * The search box in a title bar with a magnifier, and a clear button once
 * something is typed. The page owns the query and decides when to search.
 */
defineProps<{
    /** Read by screen readers; the placeholder is only a hint. */
    label: string;
    placeholder?: string;
    disabled?: boolean;
}>();

const query = defineModel<string>({ required: true });
const input = ref<HTMLInputElement | null>(null);
const fieldId = useId();

function clear(): void {
    query.value = '';
    input.value?.focus();
}

defineExpose({ focus: () => input.value?.focus() });
</script>

<template>
    <div
        class="relative flex h-9 min-w-0 items-center gap-2.5 rounded-[7px] bg-[var(--surface-raised)] ps-3 pe-2 text-[var(--ui-ink-3)] shadow-[var(--ui-control-shadow)] focus-within:shadow-[0_0_0_1px_var(--color-accent-400),0_0_0_4px_var(--ui-halo)] max-md:w-full md:w-64 pointer-coarse:h-11"
    >
        <label :for="fieldId" class="sr-only">{{ label }}</label>
        <Search class="size-4 shrink-0" aria-hidden="true" />
        <input
            ref="input"
            :id="fieldId"
            v-model="query"
            type="search"
            :disabled="disabled"
            autocomplete="off"
            spellcheck="false"
            enterkeyhint="search"
            :placeholder="placeholder"
            class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[0.84375rem] font-normal text-ellipsis text-[var(--ui-ink)] outline-hidden placeholder:text-[var(--ui-ink-3)] [&::-webkit-search-cancel-button]:hidden"
        />
        <button
            v-if="query && !disabled"
            type="button"
            class="grid size-7 shrink-0 place-items-center rounded-md text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] pointer-coarse:size-10"
            @click="clear"
        >
            <span class="sr-only">Limpar procura</span>
            <X class="size-3" :stroke-width="2.4" aria-hidden="true" />
        </button>
    </div>
</template>
