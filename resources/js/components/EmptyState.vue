<script setup lang="ts">
import { Inbox } from '@lucide/vue';
import { computed } from 'vue';
import type { Component } from 'vue';
import RegisterIllustration from '@/components/RegisterIllustration.vue';

/** Use a full page for the first record, a panel for filtered lists and
 * reports, and a single line for nested lists and small popovers. */
const props = defineProps<{
    icon?: Component;
    illustration?: InstanceType<typeof RegisterIllustration>['$props']['kind'];
    title: string;
    description?: string;
    size?: 'page' | 'panel' | 'inline';
    heading?: 'h2' | 'h3' | 'p';
}>();

const density = computed(
    () => props.size ?? (props.illustration ? 'page' : 'panel'),
);
</script>

<template>
    <div
        :data-empty-state="density"
        class="flex min-w-0 items-center justify-center wrap-anywhere"
        :class="{
            'flex-col px-5 py-14 text-center': density === 'page',
            'flex-col px-4 py-8 text-center': density === 'panel',
            'gap-2.5 px-3 py-5 text-start': density === 'inline',
        }"
    >
        <component
            :is="icon ?? Inbox"
            v-if="density === 'inline'"
            aria-hidden="true"
            :stroke-width="1.65"
            class="size-4 shrink-0 text-[var(--ui-ink-3)]"
        />
        <RegisterIllustration
            v-else
            :kind="illustration"
            :icon="icon ?? Inbox"
            class="shrink-0 text-blue-600 dark:text-blue-400"
            :class="density === 'page' ? 'mb-4 w-24' : 'mb-3 w-20'"
        />
        <div class="min-w-0">
            <component
                :is="heading ?? 'p'"
                :class="{
                    'text-base/6 font-semibold tracking-[-0.015em] text-[var(--ui-ink)]':
                        density === 'page',
                    'text-sm/5 font-medium tracking-[-0.01em] text-[var(--ui-ink)]':
                        density === 'panel',
                    'text-[0.8125rem]/5 text-[var(--ui-ink-2)]':
                        density === 'inline',
                    'text-balance': density !== 'inline',
                }"
            >
                {{ title }}
            </component>
            <p
                v-if="description || $slots.description"
                class="text-pretty text-[var(--ui-ink-3)]"
                :class="
                    density === 'page'
                        ? 'mx-auto mt-1.5 max-w-[26rem] text-sm/6'
                        : 'mx-auto mt-1 max-w-sm text-[0.8125rem]/5'
                "
            >
                <slot name="description">{{ description }}</slot>
            </p>
            <div
                v-if="$slots.default"
                class="flex flex-wrap items-center gap-2 empty:hidden"
                :class="
                    density === 'page'
                        ? 'mt-5 justify-center'
                        : density === 'panel'
                          ? 'mt-3 justify-center'
                          : 'mt-2'
                "
            >
                <slot />
            </div>
        </div>
    </div>
</template>
