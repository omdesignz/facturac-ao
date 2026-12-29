<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { focusFirstInvalid } from '@/lib/focus';
import { update as passwordUpdate } from '@/routes/password';

defineProps<{
    email: string;
    token: string;
}>();
</script>

<template>
    <AuthLayout
        title="Nova palavra-passe"
        description="Use pelo menos 12 caracteres, com maiúsculas, minúsculas, números e um símbolo."
    >
        <Head title="Nova palavra-passe" />

        <Form
            v-bind="passwordUpdate.form()"
            :reset-on-success="['password', 'password_confirmation']"
            class="space-y-5"
            @error="focusFirstInvalid()"
            #default="{ errors, processing }"
        >
            <input type="hidden" name="token" :value="token" />

            <FormField
                for="email"
                label="Email"
                :error="errors.email"
                error-id="email-error"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="email"
                    name="email"
                    type="email"
                    autocomplete="username"
                    required
                    readonly
                    :value="email"
                    class="block form-input"
            /></FormField>

            <FormField
                for="password"
                label="Nova palavra-passe"
                :error="errors.password"
                error-id="password-error"
                #default="{ validation }"
                ><PasswordInput
                    v-bind="validation"
                    id="password"
                    label="a nova palavra-passe"
                    name="password"
                    autocomplete="new-password"
                    required
                    data-auth-autofocus
            /></FormField>

            <FormField
                for="password-confirmation"
                label="Confirmar palavra-passe"
                :error="errors.password_confirmation"
                error-id="password-confirmation-error"
                #default="{ validation }"
                ><PasswordInput
                    v-bind="validation"
                    id="password-confirmation"
                    label="a confirmação da palavra-passe"
                    name="password_confirmation"
                    autocomplete="new-password"
                    required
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
                {{ processing ? 'A guardar…' : 'Guardar nova palavra-passe' }}
            </AppButton>
        </Form>
    </AuthLayout>
</template>
