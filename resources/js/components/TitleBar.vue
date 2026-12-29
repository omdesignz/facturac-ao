<script setup lang="ts">
/**
 * The heading and actions of a working screen, with room to wrap on a phone.
 */
defineProps<{
    /** The group in the sidebar, e.g. "Cobrar". */
    section: string;
    title: string;
    register?: boolean;
}>();
</script>

<template>
    <header
        :class="
            register
                ? 'max-md:[&_.register-search]:order-3 max-md:[&_.register-search]:basis-full'
                : ''
        "
        class="flex flex-wrap items-center gap-x-3 gap-y-4 px-4 pt-6 pb-5 sm:px-6 lg:px-8 lg:pt-8 lg:pb-6"
    >
        <span class="sr-only">{{ section }}</span>
        <h1
            class="text-page-title leading-[1.2] font-[650] tracking-[-0.025em] text-[var(--ui-ink)]"
        >
            {{ title }}
        </h1>
        <slot name="meta" />
        <span class="flex-1" />
        <div
            v-if="$slots.actions"
            :class="register ? 'max-md:contents' : 'max-md:w-full'"
            class="flex min-w-0 flex-wrap items-center gap-3"
        >
            <slot name="actions" />
        </div>
    </header>
</template>
