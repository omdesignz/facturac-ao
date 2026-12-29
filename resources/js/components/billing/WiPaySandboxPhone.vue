<script setup lang="ts">
import { useId } from 'vue';
import FormError from '@/components/FormError.vue';

defineProps<{
    scenarios: { phone: string; label: string }[];
    disabled: boolean;
    error?: string;
}>();
const phone = defineModel<string>({ required: true });
const id = useId();
</script>

<template>
    <fieldset
        class="min-w-0"
        :disabled="disabled"
        :aria-describedby="error ? id + '-error' : id + '-hint'"
    >
        <legend class="text-sm font-semibold text-[var(--ui-ink)]">
            Telemóvel de teste
        </legend>
        <div
            class="mt-2 divide-y divide-[var(--ui-line)] rounded-lg border border-[var(--ui-line)] bg-[var(--surface-raised)]"
        >
            <label
                v-for="scenario in scenarios"
                :key="scenario.phone"
                class="flex min-h-11 cursor-pointer items-center gap-2 px-3 py-2 text-sm text-[var(--ui-ink-2)] hover:bg-[var(--ui-head)]"
            >
                <input
                    v-model="phone"
                    type="radio"
                    :name="id"
                    :value="scenario.phone"
                    required
                    class="size-4 shrink-0 accent-[var(--ui-ink)] focus-ring"
                />
                <span>{{ scenario.label }}</span>
                <span
                    class="ms-auto numeric font-medium text-[var(--ui-ink)]"
                    >{{ scenario.phone }}</span
                >
            </label>
        </div>
        <p :id="id + '-hint'" class="mt-2 text-xs/5 text-[var(--ui-ink-3)]">
            Se a WiPay pedir o telemóvel, repita {{ phone }}. Para obter a
            entidade e a referência, escolha Multicaixa e depois «multicaixa».
            Não faça transferências reais.
        </p>
        <FormError :id="id + '-error'" :message="error" />
    </fieldset>
</template>
