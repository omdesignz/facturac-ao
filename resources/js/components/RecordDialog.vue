<script setup lang="ts">
import {
    Dialog,
    DialogPanel,
    DialogTitle,
    TransitionChild,
    TransitionRoot,
} from '@headlessui/vue';
import { X } from '@lucide/vue';
import { watch } from 'vue';
import { restoreDialogFocus } from '@/lib/focus';

/**
 * Modal shell for the create/edit forms on the register pages. The forms are
 * short enough that a dialog beats a dedicated route — the list stays in view
 * behind it, which is the context you want when editing a record.
 */
const props = defineProps<{
    open: boolean;
    title: string;
    description?: string;
    /** A short label above the title naming the register, e.g. "Artigos". */
    eyebrow?: string;
}>();

const emit = defineEmits<{ close: []; afterLeave: [] }>();
let origin: HTMLElement | null = null;

watch(
    () => props.open,
    (open) => {
        if (open && typeof document !== 'undefined') {
            origin =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
        }
    },
    { flush: 'sync' },
);

function afterLeave(): void {
    const previous = origin;
    origin = null;
    emit('afterLeave');
    void restoreDialogFocus(previous);
}
</script>

<template>
    <TransitionRoot as="template" :show="open" @after-leave="afterLeave">
        <Dialog class="relative z-50" @close="$emit('close')">
            <TransitionChild
                as="template"
                enter="ease-out duration-200"
                enter-from="opacity-0"
                enter-to="opacity-100"
                leave="ease-out duration-150"
                leave-from="opacity-100"
                leave-to="opacity-0"
            >
                <div class="fixed inset-0 dialog-scrim" />
            </TransitionChild>

            <div class="fixed inset-0 z-50 overflow-y-auto overscroll-contain">
                <div
                    class="flex min-h-full items-end justify-center pt-10 sm:items-center sm:p-6"
                >
                    <TransitionChild
                        as="template"
                        enter="transition-[opacity,translate,scale] ease-out duration-200"
                        enter-from="max-sm:translate-y-full sm:scale-[0.98] sm:opacity-0"
                        enter-to="max-sm:translate-y-0 sm:scale-100 sm:opacity-100"
                        leave="transition-[opacity,translate,scale] ease-out duration-150"
                        leave-from="max-sm:translate-y-0 sm:scale-100 sm:opacity-100"
                        leave-to="max-sm:translate-y-full sm:scale-[0.98] sm:opacity-0"
                    >
                        <DialogPanel
                            class="relative w-full max-w-2xl dialog-panel p-5 max-sm:rounded-b-none max-sm:pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:p-7"
                        >
                            <p
                                v-if="eyebrow"
                                class="eyebrow text-[var(--ui-ink-3)]"
                            >
                                {{ eyebrow }}
                            </p>
                            <DialogTitle
                                class="pr-12 text-xl/7 font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                                :class="eyebrow ? 'mt-2' : ''"
                            >
                                {{ title }}
                            </DialogTitle>
                            <p
                                v-if="description"
                                class="mt-1 max-w-[34rem] text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                            >
                                {{ description }}
                            </p>

                            <div class="mt-6">
                                <slot />
                            </div>

                            <!-- Last in the DOM so the dialog opens focused on
                                 the first field, not on its own close button. -->
                            <button
                                type="button"
                                class="absolute top-3.5 right-3.5 icon-button rounded-lg text-[var(--ui-ink-3)] focus-ring transition hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] sm:top-5 sm:right-5"
                                @click="$emit('close')"
                            >
                                <span class="sr-only">Fechar</span>
                                <X class="size-4" aria-hidden="true" />
                            </button>
                        </DialogPanel>
                    </TransitionChild>
                </div>
            </div>
        </Dialog>
    </TransitionRoot>
</template>
