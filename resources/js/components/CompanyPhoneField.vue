<script setup lang="ts">
import { Phone } from '@lucide/vue';
import FormField from '@/components/FormField.vue';

defineProps<{ error?: string; disabled?: boolean }>();
const phone = defineModel<string>({ required: true });
</script>

<template>
    <FormField
        v-slot="{ validation }"
        for="company-phone"
        label="Telefone da empresa"
        optional
        :error="error"
        hint-id="company-phone-hint"
    >
        <div class="field-adorned">
            <Phone class="field-adornment-start size-4" aria-hidden="true" />
            <input
                id="company-phone"
                v-model="phone"
                v-bind="validation"
                class="block form-input tabular-nums"
                name="contact_phone"
                type="tel"
                autocomplete="tel"
                placeholder="+244 9XX XXX XXX"
                :disabled="disabled"
                maxlength="32"
            />
        </div>
        <p
            id="company-phone-hint"
            class="mt-1.5 text-xs/5 text-[var(--ui-ink-2)]"
        >
            Para contacto pela equipa Facturac. Não aparece nas facturas.
        </p>
    </FormField>
</template>
