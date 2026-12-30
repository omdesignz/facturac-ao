<script setup lang="ts">
import { Check, Copy, Link2 } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import type { ButtonSize, ButtonVariant } from '@/lib/button';

const props = withDefaults(
    defineProps<{
        value: string;
        label?: string;
        link?: boolean;
        iconOnly?: boolean;
        variant?: ButtonVariant;
        size?: ButtonSize;
    }>(),
    {
        label: 'Copiar',
        link: false,
        iconOnly: false,
        variant: 'quiet',
        size: 'sm',
    },
);

const copied = ref(false);
const failed = ref(false);
let expiry: ReturnType<typeof setTimeout>;
let sequence = 0;
function clear() {
    clearTimeout(expiry);
    sequence++;
    copied.value = false;
    failed.value = false;
}
async function copy() {
    clear();
    const current = sequence;

    try {
        await navigator.clipboard.writeText(props.value);

        if (current !== sequence) {
            return;
        }

        copied.value = true;
        expiry = setTimeout(clear, 2000);
    } catch {
        if (current === sequence) {
            failed.value = true;
        }
    }
}

watch(() => props.value, clear);
onBeforeUnmount(clear);
</script>
<template>
    <div class="copy-button">
        <AppButton
            :size="size"
            :variant="variant"
            :disabled="!value"
            :class="{ 'aspect-square px-0!': iconOnly }"
            :title="iconOnly ? label : undefined"
            @click="copy"
        >
            <span class="grid size-4 place-items-center" aria-hidden="true">
                <Transition name="copied">
                    <component
                        :is="copied ? Check : link ? Link2 : Copy"
                        class="col-start-1 row-start-1 size-4"
                        :class="{
                            'text-emerald-700 dark:text-emerald-400': copied,
                        }"
                    />
                </Transition>
            </span>
            <span :class="iconOnly ? 'sr-only' : 'grid'" aria-live="polite">
                <span
                    class="col-start-1 row-start-1"
                    :class="{ invisible: copied }"
                    >{{ label }}</span
                >
                <span
                    class="col-start-1 row-start-1"
                    :class="{ invisible: !copied }"
                    >Copiado</span
                >
            </span>
        </AppButton>
        <div
            v-if="failed"
            class="mt-2 text-sm text-[var(--ui-ink-2)]"
            role="alert"
        >
            Seleccione e copie o texto.
            <p
                class="mt-1 cursor-text text-xs text-pretty wrap-anywhere select-all"
                tabindex="0"
            >
                {{ value }}
            </p>
        </div>
    </div>
</template>
<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .copied-enter-active {
        transition:
            transform 165ms cubic-bezier(0.15, 0.77, 0.3, 1.3),
            opacity 110ms ease-out;
    }
    .copied-leave-active {
        transition: opacity 85ms ease-out;
    }
    .copied-enter-from {
        transform: scale(0.65) rotate(-8deg);
        opacity: 0;
    }
    .copied-leave-to {
        opacity: 0;
    }
}
</style>
