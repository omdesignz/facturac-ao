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
            <Undo2 class="undo-icon size-4" aria-hidden="true" />
            Desfazer
        </AppButton>
    </div>
</template>
<style scoped>
@keyframes show-undo {
    from {
        opacity: 0;
        transform: translateX(3px) rotate(22deg);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .undo-icon {
        animation: show-undo 160ms cubic-bezier(0.2, 0.8, 0.3, 1);
    }
}
</style>
