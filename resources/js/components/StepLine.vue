<script setup lang="ts">
import { Check } from '@lucide/vue';

export interface Step {
    key: string;
    label: string;
    detail?: string;
    state: 'complete' | 'current' | 'upcoming';
}

/**
 * A short path drawn as a line. The gold dot is where you are: it moves along
 * as steps close. Upright on a narrow screen; `wideFrom` says when there is
 * room to lay it flat, which depends on how much each step has to say.
 */
withDefaults(
    defineProps<{
        steps: Step[];
        label: string;
        wideFrom?: 'sm' | 'xl';
    }>(),
    { wideFrom: 'xl' },
);

const flat = {
    sm: {
        list: 'sm:flex',
        item: 'sm:block sm:flex-1 sm:pe-6 sm:pb-0',
        line: 'sm:start-6 sm:end-0 sm:top-[0.6875rem] sm:bottom-auto sm:h-px sm:w-auto',
        text: 'sm:mt-3',
    },
    xl: {
        list: 'xl:flex',
        item: 'xl:block xl:flex-1 xl:pe-6 xl:pb-0',
        line: 'xl:start-6 xl:end-0 xl:top-[0.6875rem] xl:bottom-auto xl:h-px xl:w-auto',
        text: 'xl:mt-3',
    },
};
</script>

<template>
    <ol :class="flat[wideFrom].list" :aria-label="label">
        <li
            v-for="(step, index) in steps"
            :key="step.key"
            :aria-current="step.state === 'current' ? 'step' : undefined"
            :class="['relative flex gap-3 pb-5 last:pb-0', flat[wideFrom].item]"
        >
            <span
                v-if="index < steps.length - 1"
                :class="[
                    'absolute start-[0.6875rem] top-6 bottom-0 w-px',
                    flat[wideFrom].line,
                    step.state === 'complete'
                        ? 'bg-[var(--ui-ink)]'
                        : 'bg-[var(--ui-line-strong)]',
                ]"
                aria-hidden="true"
            />
            <span
                class="relative grid size-6 shrink-0 place-items-center rounded-full"
                :class="
                    step.state === 'complete'
                        ? 'bg-[var(--ui-ink)] text-[var(--surface-raised)]'
                        : step.state === 'current'
                          ? 'bg-[#161616] dark:ring-1 dark:ring-white/15'
                          : 'bg-[var(--surface-raised)] shadow-[inset_0_0_0_1.5px_var(--ui-line-strong)]'
                "
                aria-hidden="true"
            >
                <Check
                    v-if="step.state === 'complete'"
                    class="size-3.5"
                    :stroke-width="2.6"
                />
                <span
                    v-else-if="step.state === 'current'"
                    class="size-2 rounded-full bg-accent-400"
                />
            </span>
            <div :class="['min-w-0', flat[wideFrom].text]">
                <p
                    class="text-[0.8125rem]/6 font-semibold"
                    :class="
                        step.state === 'upcoming'
                            ? 'text-[var(--ui-ink-2)]'
                            : 'text-[var(--ui-ink)]'
                    "
                >
                    {{ step.label
                    }}<span class="sr-only">{{
                        step.state === 'complete'
                            ? ': concluído'
                            : ': por concluir'
                    }}</span>
                </p>
                <p v-if="step.detail" class="text-xs/5 text-[var(--ui-ink-3)]">
                    {{ step.detail }}
                </p>
            </div>
        </li>
    </ol>
</template>
