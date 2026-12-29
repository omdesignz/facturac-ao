<script setup lang="ts">
import { Minus, Plus } from '@lucide/vue';
import { computed } from 'vue';
import { countValue } from '@/lib/decimal';

defineOptions({ inheritAttrs: false });
const props = withDefaults(
    defineProps<{ label: string; min?: number; max: number }>(),
    { min: 0 },
);
const model = defineModel<number | string | null>({ required: true });
const count = computed(() =>
    typeof model.value === 'number' ? model.value : 0,
);

function input(event: Event) {
    model.value = countValue(
        (event.target as HTMLInputElement).value,
        props.max,
    );
}

function adjust(change: number) {
    if (typeof model.value === 'string') {
        return;
    }

    model.value = Math.max(
        props.min,
        Math.min(props.max, count.value + change),
    );
}
</script>

<template>
    <div
        class="flex min-w-0 items-center rounded-[var(--ui-radius-control,0.625rem)] bg-[var(--surface-raised)] shadow-[var(--ui-control-shadow)] has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-[var(--ui-gold-ink)] has-[[aria-invalid=true]]:outline-2 has-[[aria-invalid=true]]:outline-rose-500"
    >
        <button
            type="button"
            class="mx-0.5 icon-button shrink-0 rounded-md text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] focus-visible:bg-[var(--ui-head)] focus-visible:outline-2 focus-visible:outline-[var(--ui-gold-ink)] disabled:cursor-not-allowed disabled:opacity-40"
            :disabled="typeof model === 'string' || count <= min"
            :aria-label="'Diminuir ' + label"
            @click="adjust(-1)"
        >
            <Minus class="size-4" aria-hidden="true" />
        </button>
        <input
            v-bind="$attrs"
            type="text"
            inputmode="numeric"
            role="spinbutton"
            :aria-valuemin="min"
            :aria-valuemax="max"
            :aria-valuenow="typeof model === 'number' ? model : undefined"
            :aria-valuetext="model === null ? 'Sem valor' : undefined"
            class="form-input min-w-0 flex-1 border-0! bg-transparent! px-0.5! text-center numeric shadow-none! outline-none!"
            :value="model"
            autocomplete="off"
            @input="input"
            @keydown.up.prevent="adjust(1)"
            @keydown.down.prevent="adjust(-1)"
        />
        <button
            type="button"
            class="mx-0.5 icon-button shrink-0 rounded-md text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] focus-visible:bg-[var(--ui-head)] focus-visible:outline-2 focus-visible:outline-[var(--ui-gold-ink)] disabled:cursor-not-allowed disabled:opacity-40"
            :disabled="typeof model === 'string' || count >= max"
            :aria-label="'Aumentar ' + label"
            @click="adjust(1)"
        >
            <Plus class="size-4" aria-hidden="true" />
        </button>
    </div>
</template>
