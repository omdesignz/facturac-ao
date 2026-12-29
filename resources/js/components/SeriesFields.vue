<script setup lang="ts">
import { computed, useId } from 'vue';
import FormField from '@/components/FormField.vue';
import SelectInput from '@/components/SelectInput.vue';

const props = defineProps<{
    types?: { value: string; label: string }[];
    years: number[];
}>();

const documentType = defineModel<string>('documentType', { required: true });
const year = defineModel<number>('year', { required: true });
const uid = useId();
const documents = computed(() =>
    (props.types ?? [{ value: 'FT', label: 'Factura' }]).map(
        ({ value, label }) => ({
            value,
            label: value + ' · ' + label,
        }),
    ),
);
const periods = computed(() =>
    props.years.map((value) => ({ value, label: String(value) })),
);
</script>
<template>
    <div class="@container">
        <div class="grid gap-4 @sm:grid-cols-[minmax(0,1fr)_8rem]">
            <FormField
                class="min-w-0"
                label="Tipo de documento"
                :for="uid + '-document'"
            >
                <SelectInput
                    :id="uid + '-document'"
                    v-model="documentType"
                    :options="documents"
                />
            </FormField>
            <FormField label="Ano da série" :for="uid + '-year'">
                <SelectInput
                    :id="uid + '-year'"
                    v-model="year"
                    :options="periods"
                />
            </FormField>
        </div>
    </div>
</template>
