<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import OneTimeCodeInput from '@/components/OneTimeCodeInput.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { focusFirstInvalid } from '@/lib/focus';
import { store as twoFactorLoginStore } from '@/routes/two-factor/login';

const useRecoveryCode = ref(false);
const recoveryInput = ref<HTMLInputElement | null>(null);
const codeInput = ref<InstanceType<typeof OneTimeCodeInput> | null>(null);

/**
 * Switching between the two kinds of code swaps the field under the reader's
 * hands. Focus would otherwise stay on the toggle, so the next thing typed
 * goes nowhere; it follows the field that has just appeared instead.
 */
watch(
    useRecoveryCode,
    (usingRecoveryCode) => {
        (usingRecoveryCode ? recoveryInput : codeInput).value?.focus();
    },
    { flush: 'post' },
);

/**
 * A refused code empties the boxes. The boxes clear themselves rather than
 * through `reset-on-error`, which would only empty the hidden field and leave
 * the old digits on screen, and the same message twice would not tell them.
 */
function onError(): void {
    if (useRecoveryCode.value) {
        focusFirstInvalid();

        return;
    }

    codeInput.value?.clear();
}
</script>

<template>
    <AuthLayout
        :title="
            useRecoveryCode
                ? 'Código de recuperação'
                : 'Verificação em dois passos'
        "
        :description="
            useRecoveryCode
                ? 'Use um dos códigos que guardou ao activar a verificação em dois passos.'
                : 'Introduza os seis dígitos da aplicação de autenticação.'
        "
    >
        <Head title="Autenticação de dois factores" />

        <Form
            v-bind="twoFactorLoginStore.form()"
            :reset-on-error="useRecoveryCode ? ['recovery_code'] : []"
            class="space-y-5"
            @error="onError"
            #default="{ errors, processing, submit }"
        >
            <FormField
                v-if="useRecoveryCode"
                for="recovery-code"
                label="Código de recuperação"
                :error="errors.recovery_code"
                error-id="recovery-code-error"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="recovery-code"
                    ref="recoveryInput"
                    name="recovery_code"
                    type="text"
                    autocomplete="one-time-code"
                    autocapitalize="characters"
                    spellcheck="false"
                    required
                    data-auth-autofocus
                    class="block form-input font-mono tracking-wider uppercase"
            /></FormField>
            <FormField
                v-else
                for="code"
                label="Código da aplicação"
                :error="errors.code"
                error-id="code-error"
                ><OneTimeCodeInput
                    id="code"
                    ref="codeInput"
                    name="code"
                    label="Código da aplicação"
                    :error="errors.code"
                    error-id="code-error"
                    autofocus
                    @complete="processing || submit()"
            /></FormField>

            <AppButton
                variant="ink"
                size="lg"
                type="submit"
                :disabled="processing"
                class="w-full"
            >
                <LoaderCircle
                    v-if="processing"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                />
                {{ processing ? 'A validar…' : 'Validar acesso' }}
            </AppButton>
        </Form>

        <template #footer>
            <p class="text-center">
                <button
                    type="button"
                    class="rounded font-semibold text-brand-700 focus-ring hover:text-brand-600 dark:text-brand-300 dark:hover:text-brand-100"
                    @click="useRecoveryCode = !useRecoveryCode"
                >
                    {{
                        useRecoveryCode
                            ? 'Usar código da aplicação'
                            : 'Usar um código de recuperação'
                    }}
                </button>
            </p>
        </template>
    </AuthLayout>
</template>
