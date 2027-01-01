<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, LoaderCircle } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { focusFirstInvalid } from '@/lib/focus';
import { dashboard } from '@/routes';
import { store as passwordConfirmStore } from '@/routes/password/confirm';

defineProps<{ googleLinked?: boolean }>();
</script>

<template>
    <AuthLayout
        title="Confirme a palavra-passe"
        description="Por segurança, confirme a sua identidade antes de continuar."
    >
        <Head title="Confirmar palavra-passe" />

        <p
            v-if="googleLinked"
            class="mb-5 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
        >
            Use a palavra-passe da Facturac. Se criou a conta com Google e ainda
            não definiu uma, termine a sessão e escolha «Esqueceu-se?» no ecrã
            de entrada.
        </p>

        <Form
            v-bind="passwordConfirmStore.form()"
            :reset-on-success="['password']"
            class="space-y-5"
            @error="focusFirstInvalid()"
            #default="{ errors, processing }"
        >
            <FormField
                for="password"
                label="Palavra-passe"
                :error="errors.password"
                error-id="password-error"
                #default="{ validation }"
                ><PasswordInput
                    v-bind="validation"
                    id="password"
                    name="password"
                    label="a palavra-passe"
                    autocomplete="current-password"
                    required
                    data-auth-autofocus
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
                {{ processing ? 'A confirmar…' : 'Confirmar e continuar' }}
            </AppButton>
        </Form>

        <template #footer>
            <p class="text-center">
                <Link
                    :href="dashboard.url()"
                    class="inline-flex min-h-11 items-center gap-2 rounded px-2 font-semibold text-brand-700 focus-ring hover:text-brand-600 dark:text-brand-300 dark:hover:text-brand-100"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    Voltar à app
                </Link>
            </p>
        </template>
    </AuthLayout>
</template>
