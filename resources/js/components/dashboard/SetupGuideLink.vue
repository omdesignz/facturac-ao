<script setup lang="ts">
import { BookOpen } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';

defineProps<{ href: string; compact?: boolean }>();
</script>

<template>
    <AppButton
        :href="href"
        external
        target="_blank"
        rel="noopener noreferrer"
        :variant="compact ? 'quiet' : 'outline'"
        :size="compact ? 'sm' : 'md'"
    >
        <BookOpen class="size-4" aria-hidden="true" />
        <span :class="{ 'max-sm:sr-only': compact }">Guia ilustrado (PDF)</span>
        <span v-if="compact" class="sm:hidden" aria-hidden="true">Guia</span>
    </AppButton>
</template>
