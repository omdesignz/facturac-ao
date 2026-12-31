<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, useId } from 'vue';
import FormField from '@/components/FormField.vue';
import SelectInput from '@/components/SelectInput.vue';
import { index as establishments } from '@/routes/establishments';

export interface SeriesOffice {
    id: string;
    name: string;
    code: string;
    number: string | null;
    representative_required?: boolean;
}

const props = defineProps<{
    offices: SeriesOffice[];
    disabled?: boolean;
}>();
const selected = defineModel<string>({ required: true });
const id = useId();
const current = computed(() =>
    props.offices.find((office) => office.id === selected.value),
);
const options = computed(() =>
    props.offices.map((office) => ({
        value: office.id,
        label: office.name,
        hint:
            office.code +
            (office.number
                ? ' · AGT ' + office.number
                : ' · Falta o número da AGT') +
            (office.representative_required ? ' · Apenas consulta' : ''),
    })),
);
</script>

<template>
    <div class="grid min-w-0 gap-2 text-sm/6">
        <FormField v-if="offices.length > 1" :for="id" label="Estabelecimento">
            <SelectInput
                :id="id"
                v-model="selected"
                :options="options"
                :disabled="disabled"
            />
        </FormField>
        <p v-if="current?.number" class="wrap-anywhere text-[var(--ui-ink-2)]">
            <template v-if="offices.length === 1"
                >{{ current.name }} · </template
            >Agência AGT
            <strong class="font-medium text-[var(--ui-ink)]">{{
                current.number
            }}</strong>
        </p>
        <p v-else class="text-[var(--ui-ink-2)]">
            Para pedir uma série, registe a agência no Portal do Contribuinte e
            guarde o número atribuído pela AGT.
            <Link
                class="font-medium text-[var(--ui-ink)] underline underline-offset-2 focus-ring active:opacity-70"
                :href="establishments.url({ query: { editar: current?.id } })"
                >{{
                    current
                        ? 'Indicar número da agência'
                        : 'Ver estabelecimentos'
                }}</Link
            >
        </p>
    </div>
</template>
