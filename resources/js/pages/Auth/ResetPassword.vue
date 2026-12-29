<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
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
        title="Escolha uma nova palavra-passe"
        description="Esta ligação expira em breve. Depois de a alterar, terá de entrar de novo nos seus dispositivos."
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
                ><input
                    v-bind="validation"
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="new-password"
                    required
                    data-auth-autofocus
                    class="block form-input"
            /></FormField>

            <FormField
                for="password-confirmation"
                label="Confirmar palavra-passe"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="password-confirmation"
                    name="password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    required
                    class="block form-input"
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
