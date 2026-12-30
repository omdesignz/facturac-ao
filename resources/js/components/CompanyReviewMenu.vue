<script setup lang="ts">
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue';
import {
    BadgeCheck,
    ChevronDown,
    FlaskConical,
    LoaderCircle,
    RotateCcw,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { useFloatingPanel } from '@/lib/floating-panel';

export type AccountReview = 'unreviewed' | 'regular' | 'test';
const props = defineProps<{
    workspace: string;
    decision: AccountReview;
    label: string;
    reason: string | null;
    busy: boolean;
    disabled: boolean;
}>();
defineEmits<{ decide: [decision: AccountReview] }>();
const choices = computed(() =>
    (
        [
            { value: 'test', label: 'Marcar como teste', icon: FlaskConical },
            {
                value: 'regular',
                label:
                    props.decision === 'test'
                        ? 'Retirar marca de teste'
                        : 'Marcar como real',
                icon: BadgeCheck,
            },
            {
                value: 'unreviewed',
                label: 'Repor análise automática',
                icon: RotateCcw,
            },
        ] as const
    ).filter((option) => option.value !== props.decision),
);
const anchor = ref<HTMLElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const { style } = useFloatingPanel({
    anchor,
    panel,
    open: computed(() => panel.value !== null),
    minWidth: 232,
    estimatedHeight: 112,
});
</script>

<template>
    <div>
        <Menu as="div" v-slot="{ open }">
            <span ref="anchor" class="inline-flex max-w-full">
                <MenuButton
                    type="button"
                    :disabled="disabled"
                    :aria-label="'Classificar ' + workspace + ' · ' + label"
                    class="-mx-1.5 flex min-h-8 items-center gap-1.5 rounded-md px-1.5 text-left text-[0.8125rem] font-medium whitespace-nowrap focus-ring transition-colors hover:bg-[var(--ui-wash)] disabled:opacity-60 pointer-coarse:min-h-11"
                    :class="[
                        open ? 'bg-[var(--ui-wash)]' : '',
                        reason
                            ? 'text-amber-800 dark:text-amber-300'
                            : 'text-[var(--ui-ink-2)]',
                    ]"
                >
                    <LoaderCircle
                        v-if="busy"
                        class="size-3.5 shrink-0 animate-spin"
                        aria-hidden="true"
                    />
                    <span
                        v-else-if="reason"
                        class="size-1.5 shrink-0 rounded-full bg-amber-500"
                        aria-hidden="true"
                    />
                    <FlaskConical
                        v-else-if="decision === 'test'"
                        class="size-3.5 shrink-0"
                        aria-hidden="true"
                    />
                    <BadgeCheck
                        v-else-if="decision === 'regular'"
                        class="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400"
                        aria-hidden="true"
                    />
                    {{ label }}
                    <ChevronDown
                        class="size-3.5 shrink-0 text-[var(--ui-ink-3)] motion-safe:transition-transform"
                        :class="{ 'rotate-180': open }"
                        aria-hidden="true"
                    />
                </MenuButton>
            </span>
            <Teleport v-if="open" to="body">
                <div ref="panel" :style="style" class="z-50">
                    <MenuItems
                        static
                        class="space-y-0.5 menu-panel p-1.5 focus:outline-none"
                    >
                        <MenuItem
                            v-for="choice in choices"
                            :key="choice.value"
                            v-slot="{ active }"
                        >
                            <button
                                type="button"
                                class="flex min-h-10 w-full items-center gap-2.5 rounded-lg px-3 text-left text-sm font-medium text-[var(--ui-ink)] pointer-coarse:min-h-11"
                                :class="{ 'bg-[var(--ui-wash)]': active }"
                                @click="$emit('decide', choice.value)"
                            >
                                <component
                                    :is="choice.icon"
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                {{ choice.label }}
                            </button>
                        </MenuItem>
                    </MenuItems>
                </div>
            </Teleport>
        </Menu>
        <p v-if="reason" class="text-xs/4 text-[var(--ui-ink-3)]">
            {{ reason }}
        </p>
    </div>
</template>
