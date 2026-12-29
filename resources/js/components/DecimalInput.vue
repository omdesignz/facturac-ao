<script setup lang="ts">
import { ref } from 'vue';
import { canonicalDecimal, displayDecimal } from '@/lib/decimal';

const props = defineProps<{ scale: number; fixed?: boolean }>();
const model = defineModel<string>({ required: true });
const draft = ref<string | null>(null);

function startEdit(event: FocusEvent) {
    const input = event.target as HTMLInputElement;
    draft.value = input.value;
    input.select();
}

function edit(event: Event) {
    const value = (event.target as HTMLInputElement).value;
    draft.value = value;
    model.value = canonicalDecimal(value);
}
</script>
<template>
    <input
        type="text"
        inputmode="decimal"
        class="form-input numeric"
        autocomplete="off"
        :value="draft ?? displayDecimal(model, props.scale, props.fixed)"
        @focus="startEdit"
        @input="edit"
        @blur="draft = null"
    />
</template>
