<script setup lang="ts">
import { ArrowLeft, Download, LoaderCircle, Eye } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
defineProps<{
    errors: string[];
    notice: string;
    incomplete: boolean;
    tooMany: boolean;
    showingPreview: boolean;
    busy: 'download' | 'preview' | null;
}>();
defineEmits<{ edit: []; download: [] }>();
</script>
<template>
    <div class="space-y-3">
        <div
            v-if="errors.length"
            role="alert"
            class="text-[0.8125rem] leading-5 text-[var(--ui-critical)]"
        >
            <p v-for="(error, i) in errors" :key="i">{{ error }}</p>
        </div>
        <p
            v-if="notice"
            role="status"
            class="text-[0.8125rem] leading-5 text-[var(--ui-ink-2)]"
        >
            {{ notice }}
        </p>
        <p
            v-if="tooMany"
            role="alert"
            class="text-[0.8125rem] leading-5 text-[var(--ui-critical)]"
        >
            Reduza o período ou aplique mais filtros para descarregar.
        </p>
        <div
            class="flex flex-wrap gap-2"
            :class="showingPreview ? '' : 'lg:flex-col'"
        >
            <AppButton
                v-if="showingPreview"
                @click="$emit('edit')"
                :disabled="!!busy"
                class="max-sm:grow"
                ><ArrowLeft class="size-4" aria-hidden="true" />Editar
                filtros</AppButton
            >
            <AppButton
                v-else
                type="submit"
                class="max-lg:grow"
                :disabled="!!busy || incomplete"
            >
                <LoaderCircle
                    v-if="busy === 'preview'"
                    class="size-4 motion-safe:animate-spin"
                    aria-hidden="true"
                /><Eye v-else class="size-4" aria-hidden="true" />Pré-visualizar
            </AppButton>
            <AppButton
                variant="ink"
                @click="$emit('download')"
                :disabled="!!busy || incomplete || tooMany"
                class="max-lg:grow"
            >
                <LoaderCircle
                    v-if="busy === 'download'"
                    class="size-4 motion-safe:animate-spin"
                    aria-hidden="true"
                /><Download v-else class="size-4" aria-hidden="true" />
                <span
                    >{{ busy === 'download' ? 'A preparar…' : 'Descarregar'
                    }}<span class="max-sm:sr-only"> Excel</span></span
                >
            </AppButton>
        </div>
    </div>
</template>
