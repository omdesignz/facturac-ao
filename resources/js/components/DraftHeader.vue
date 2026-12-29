<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
defineProps<{ back: string; backLabel: string; title: string }>();
</script>
<template>
    <header
        class="sticky inset-bs-[calc(var(--app-bar-height)+var(--impersonation-bar,0px))] z-20 -mx-4 -mt-6 flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ui-line)] bg-[var(--surface-page)] px-4 py-4 sm:-mx-6 sm:px-6 lg:-mx-8 lg:-mt-7 lg:px-8 lg:py-5 [@media(max-height:32rem)]:static"
    >
        <div class="flex min-w-0 items-center gap-2.5">
            <Link
                :href="back"
                class="-ms-1.5 icon-button shrink-0 rounded-lg text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
                :aria-label="backLabel"
                :title="backLabel"
                ><ArrowLeft class="size-[1.125rem]" aria-hidden="true"
            /></Link>
            <h1
                class="text-xl font-[650] tracking-[-0.025em] [overflow-wrap:anywhere] text-[var(--ui-ink)] sm:text-[1.375rem]"
            >
                {{ title }}
            </h1>
            <slot name="status" />
        </div>
        <div
            v-if="$slots.default"
            class="flex flex-wrap items-center justify-between gap-3 max-sm:grow sm:gap-4 max-sm:[&>.btn:only-child]:grow"
        >
            <slot />
        </div>
    </header>
</template>
