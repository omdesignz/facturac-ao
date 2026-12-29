<script setup lang="ts">
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import type { Register } from '@/types/register';

defineProps<{ page: Register<unknown> }>();
</script>
<template>
    <nav
        v-if="page.last_page > 1"
        class="flex flex-wrap items-center justify-between gap-3 py-5 text-[0.8125rem] text-[var(--ui-ink-3)]"
        aria-label="Paginação"
    >
        <span class="tabular-nums"
            >{{ page.from }}–{{ page.to }} de {{ page.total }}</span
        >
        <div class="flex items-center gap-2">
            <AppButton
                size="sm"
                :href="page.prev_page_url ?? undefined"
                :disabled="!page.prev_page_url"
                aria-label="Página anterior"
                ><ChevronLeft class="size-4" aria-hidden="true"
            /></AppButton>
            <span class="px-1 tabular-nums"
                >{{ page.current_page }} / {{ page.last_page }}</span
            >
            <AppButton
                size="sm"
                :href="page.next_page_url ?? undefined"
                :disabled="!page.next_page_url"
                aria-label="Página seguinte"
                ><ChevronRight class="size-4" aria-hidden="true"
            /></AppButton>
        </div>
    </nav>
</template>
