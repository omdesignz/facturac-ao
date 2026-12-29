<script setup lang="ts">
import { Eye, EyeOff } from '@lucide/vue';
import { ref } from 'vue';

defineOptions({ inheritAttrs: false });

defineProps<{
    id: string;
    label: string;
}>();

const shown = ref(false);
</script>

<template>
    <div class="relative">
        <input
            v-bind="$attrs"
            :id="id"
            :type="shown ? 'text' : 'password'"
            autocapitalize="none"
            autocorrect="off"
            spellcheck="false"
            class="block form-input pe-12"
        />
        <button
            type="button"
            class="absolute inset-y-0 inset-e-0.5 my-auto grid size-11 place-items-center rounded-lg text-[var(--ui-ink-3)] focus-ring hover:text-[var(--ui-ink)]"
            :aria-pressed="shown"
            :aria-controls="id"
            :aria-label="(shown ? 'Ocultar ' : 'Mostrar ') + label"
            @click="shown = !shown"
        >
            <component
                :is="shown ? EyeOff : Eye"
                class="size-[1.0625rem]"
                :stroke-width="1.8"
                aria-hidden="true"
            />
        </button>
    </div>
</template>
