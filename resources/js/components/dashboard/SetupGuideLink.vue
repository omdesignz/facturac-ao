<script setup lang="ts">
import { BookOpen } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';

defineProps<{ href: string }>();
</script>

<template>
    <AppButton
        :href="href"
        external
        target="_blank"
        rel="noopener noreferrer"
        size="sm"
    >
        <BookOpen class="size-4" aria-hidden="true" />
        Guia ilustrado (PDF)
    </AppButton>
</template>
