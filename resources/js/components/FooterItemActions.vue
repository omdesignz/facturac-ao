<script setup lang="ts">
import { ArrowDown, ArrowUp, Trash2 } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';

defineProps<{ name: string; index: number; count: number }>();
const visible = defineModel<boolean>({ required: true });
defineEmits<{ move: [direction: -1 | 1]; remove: [] }>();
</script>
<template>
    <div class="flex flex-wrap items-center gap-1">
        <ToggleSwitch
            v-model="visible"
            :aria-label="'Mostrar ' + name + ' no rodapé'"
        />
        <span class="mr-auto px-1 text-xs text-[var(--ui-ink-2)]">{{
            visible ? 'Visível' : 'Oculto'
        }}</span>
        <template v-if="count > 1">
            <AppButton
                size="sm"
                variant="quiet"
                class="px-2!"
                :aria-label="'Subir ' + name"
                :disabled="index === 0"
                @click="$emit('move', -1)"
            >
                <ArrowUp class="size-4" aria-hidden="true" />
            </AppButton>
            <AppButton
                size="sm"
                variant="quiet"
                class="px-2!"
                :aria-label="'Descer ' + name"
                :disabled="index === count - 1"
                @click="$emit('move', 1)"
            >
                <ArrowDown class="size-4" aria-hidden="true" />
            </AppButton>
        </template>
        <AppButton
            size="sm"
            variant="quiet"
            class="px-2! hover:text-rose-600"
            :aria-label="'Remover ' + name"
            @click="$emit('remove')"
        >
            <Trash2 class="size-4" aria-hidden="true" />
        </AppButton>
    </div>
</template>
