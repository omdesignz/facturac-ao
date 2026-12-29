<script setup lang="ts">
import { Undo2 } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';

defineProps<{
    buttonId: string;
    item: { index: number; line: { product_description: string } };
    disabled: boolean;
}>();
defineEmits<{ restore: [] }>();
</script>
<template>
    <div
        class="flex items-center justify-between gap-3 bg-[var(--ui-wash)] px-4 py-2.5 text-[0.8125rem] sm:px-5"
    >
        <p class="min-w-0">
            <span class="font-medium">Linha {{ item.index + 1 }} removida</span>
            <span
                v-if="item.line.product_description"
                class="mt-0.5 block truncate text-xs text-[var(--ui-ink-3)]"
            >
                {{ item.line.product_description }}
            </span>
        </p>
        <AppButton
            :id="buttonId"
            class="shrink-0 scroll-mt-32"
            size="sm"
            :disabled="disabled"
            @click="$emit('restore')"
        >
            <Undo2 class="size-4" aria-hidden="true" />
            Desfazer
        </AppButton>
    </div>
</template>
