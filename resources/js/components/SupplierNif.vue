<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps<{ nif: string }>();
const number = ref<HTMLElement | null>(null);
const outcome = ref<'copied' | 'select' | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;

function reset() {
    clearTimeout(timer);
    outcome.value = null;
}
watch(() => props.nif, reset);
onBeforeUnmount(reset);

async function copy() {
    reset();
    const value = props.nif;

    try {
        await navigator.clipboard.writeText(value);

        if (value !== props.nif || !number.value) {
            return;
        }

        outcome.value = 'copied';
    } catch {
        if (value !== props.nif || !number.value) {
            return;
        }

        const selection = window.getSelection();

        if (selection) {
            const range = document.createRange();
            range.selectNodeContents(number.value);
            selection.removeAllRanges();
            selection.addRange(range);
        }

        outcome.value = 'select';
    }

    timer = setTimeout(reset, 3600);
}
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-x-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
    >
        <span
            >NIF
            <span ref="number" class="tabular-nums select-all">{{
                nif
            }}</span></span
        >
        <button
            type="button"
            class="grid size-8 shrink-0 place-items-center rounded-lg focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] pointer-coarse:size-10"
            aria-label="Copiar NIF do fornecedor"
            title="Copiar NIF"
            @click="copy"
        >
            <Check
                v-if="outcome === 'copied'"
                class="size-4 text-[var(--ui-positive)]"
                aria-hidden="true"
            />
            <Copy v-else class="size-[0.9375rem]" aria-hidden="true" />
        </button>
        <span role="status" aria-live="polite">{{
            outcome === 'copied'
                ? 'NIF copiado'
                : outcome === 'select'
                  ? 'Use Copiar no dispositivo.'
                  : ''
        }}</span>
    </div>
</template>
