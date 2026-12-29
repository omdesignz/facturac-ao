<script setup lang="ts">
import {
    Dialog,
    DialogDescription,
    DialogPanel,
    DialogTitle,
    TransitionChild,
    TransitionRoot,
} from '@headlessui/vue';
import { TriangleAlert } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { buttonClass } from '@/lib/button';
import { usePendingConfirm } from '@/lib/confirm';
import type { ConfirmRequest, ConfirmScope } from '@/lib/confirm';

const props = defineProps<{ scope?: ConfirmScope }>();
const { pending, answer } = props.scope ?? usePendingConfirm();

onBeforeUnmount(() => answer(false));

const cancelButton = ref<HTMLButtonElement | null>(null);
const activePrompt = shallowRef<ConfirmRequest | null>(pending.value);

watch(
    pending,
    (prompt) => {
        if (prompt !== null) {
            activePrompt.value = prompt;
        }
    },
    { immediate: true },
);

const isDanger = computed(() => activePrompt.value?.tone !== 'neutral');
</script>

<template>
    <TransitionRoot as="template" :show="pending !== null">
        <Dialog
            class="relative z-[60]"
            :initial-focus="cancelButton"
            @close="answer(false)"
        >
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

            <div
                class="fixed inset-0 z-[60] overflow-y-auto overscroll-contain"
            >
                <div
                    class="flex min-h-full items-end justify-center p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:items-center"
                >
                    <TransitionChild
                        as="template"
                        enter="transition-[opacity,translate,scale] ease-out duration-200"
                        enter-from="max-sm:translate-y-full sm:scale-95 sm:opacity-0"
                        enter-to="max-sm:translate-y-0 sm:scale-100 sm:opacity-100"
                        leave="transition-[opacity,translate,scale] ease-out duration-150"
                        leave-from="max-sm:translate-y-0 sm:scale-100 sm:opacity-100"
                        leave-to="max-sm:translate-y-full sm:scale-95 sm:opacity-0"
                    >
                        <DialogPanel
                            class="relative w-full max-w-md dialog-panel p-5 sm:p-6"
                        >
                            <div v-if="activePrompt" class="flex gap-4">
                                <span
                                    :class="[
                                        isDanger
                                            ? 'bg-rose-100 text-rose-700 dark:bg-rose-400/10 dark:text-rose-300'
                                            : 'bg-brand-100 text-brand-700 dark:bg-brand-400/10 dark:text-brand-300',
                                        'grid size-10 shrink-0 place-items-center rounded-xl',
                                    ]"
                                >
                                    <TriangleAlert
                                        class="size-5"
                                        aria-hidden="true"
                                    />
                                </span>

                                <div class="min-w-0 flex-1">
                                    <DialogTitle
                                        class="text-base font-semibold text-zinc-950 dark:text-white"
                                    >
                                        {{ activePrompt.title }}
                                    </DialogTitle>
                                    <DialogDescription
                                        as="p"
                                        class="mt-1.5 text-sm/6 text-zinc-600 dark:text-zinc-400"
                                    >
                                        {{ activePrompt.message }}
                                    </DialogDescription>
                                </div>
                            </div>

                            <div
                                v-if="activePrompt"
                                class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                            >
                                <button
                                    ref="cancelButton"
                                    type="button"
                                    :class="buttonClass('outline')"
                                    @click="answer(false)"
                                >
                                    {{ activePrompt.cancelLabel ?? 'Cancelar' }}
                                </button>
                                <button
                                    type="button"
                                    :class="
                                        buttonClass(isDanger ? 'danger' : 'ink')
                                    "
                                    @click="answer(true)"
                                >
                                    {{ activePrompt.confirmLabel }}
                                </button>
                            </div>
                        </DialogPanel>
                    </TransitionChild>
                </div>
            </div>
        </Dialog>
    </TransitionRoot>
</template>
