<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { Eye, EyeOff, LoaderCircle } from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import GoogleMark from '@/components/GoogleMark.vue';
import ProfileReminderOptIn from '@/components/ProfileReminderOptIn.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { focusFirstInvalid } from '@/lib/focus';
import { login } from '@/routes';
import { store as registerStore } from '@/routes/register';
import { redirect as googleRedirect } from '@/routes/social/google';

defineProps<{
    googleEnabled: boolean;
    invitation?: string | null;
    canRequestReminder?: boolean;
}>();

const passwordInput = ref<HTMLInputElement | null>(null);
const confirmationInput = ref<HTMLInputElement | null>(null);
const confirmationError = ref<string>();
const passwordsShown = ref(false);

// Compare the actual fields, including autofill. Only the error is reactive.
function checkConfirmation(report = false): void {
    const password = passwordInput.value;
    const confirmation = confirmationInput.value;

    if (!password || !confirmation) {
        return;
    }

    const message =
        password.value &&
        confirmation.value &&
        password.value !== confirmation.value
            ? 'As palavras-passe não coincidem.'
            : '';

    confirmation.setCustomValidity(message);

    if (report || !message) {
        confirmationError.value = message || undefined;
    }
}
</script>

<template>
    <AuthLayout
        title="Crie a sua conta"
        :description="
            invitation
                ? 'Use o email que recebeu o convite. Depois de confirmar o endereço, poderá entrar na equipa sem criar uma nova empresa.'
                : 'O NIF e a morada podem ser preenchidos depois.'
        "
    >
        <Head title="Criar conta" />

        <Form
            v-bind="registerStore.form()"
            :reset-on-success="['password', 'password_confirmation']"
            class="flex flex-col gap-4"
            @error="focusFirstInvalid()"
            #default="{ errors, processing }"
        >
            <FormField
                for="name"
                label="O seu nome"
                :error="errors.name"
                error-id="name-error"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="name"
                    name="name"
                    type="text"
                    autocomplete="name"
                    data-auth-autofocus
                    enterkeyhint="next"
                    required
                    class="block form-input"
            /></FormField>

            <input
                v-if="invitation"
                type="hidden"
                name="invitation"
                :value="invitation"
            />
            <FormField
                v-else
                for="workspace-name"
                label="Nome do negócio"
                :error="errors.workspace_name"
                error-id="workspace-name-error"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="workspace-name"
                    name="workspace_name"
                    type="text"
                    autocomplete="organization"
                    enterkeyhint="next"
                    required
                    class="block form-input"
                    placeholder="Kwanza Mercantil"
            /></FormField>

            <FormField
                for="email"
                label="Email profissional"
                :error="errors.email"
                error-id="email-error"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="email"
                    name="email"
                    type="email"
                    inputmode="email"
                    autocomplete="username"
                    enterkeyhint="next"
                    autocapitalize="none"
                    spellcheck="false"
                    required
                    class="block form-input"
                    placeholder="nome@empresa.ao"
            /></FormField>

            <div
                class="grid items-start gap-3 sm:grid-cols-2 sm:gap-x-5 sm:gap-y-2"
            >
                <FormField
                    for="password"
                    label="Palavra-passe"
                    :error="errors.password"
                    error-id="password-error"
                    #default="{ validation }"
                    hint-id="password-hint"
                    ><input
                        v-bind="validation"
                        id="password"
                        ref="passwordInput"
                        name="password"
                        :type="passwordsShown ? 'text' : 'password'"
                        autocomplete="new-password"
                        autocapitalize="none"
                        autocorrect="off"
                        spellcheck="false"
                        enterkeyhint="next"
                        required
                        class="block form-input"
                        @input="checkConfirmation()"
                        @change="checkConfirmation(true)"
                /></FormField>

                <div
                    class="flex items-start justify-between gap-3 text-[0.8125rem]/5 text-[var(--ui-ink-3)] sm:col-span-full sm:row-start-2"
                >
                    <p id="password-hint">
                        Pelo menos 12 caracteres, com maiúsculas, minúsculas,
                        números e um símbolo.
                    </p>
                    <button
                        type="button"
                        class="inline-flex shrink-0 items-center gap-1.5 rounded font-medium text-[var(--ui-ink-2)] focus-ring active:opacity-70 pointer-coarse:min-h-11 pointer-fine:hover:text-[var(--ui-ink)]"
                        aria-controls="password password-confirmation"
                        :aria-pressed="passwordsShown"
                        :aria-label="
                            passwordsShown
                                ? 'Ocultar as palavras-passe'
                                : 'Mostrar as palavras-passe'
                        "
                        @click="passwordsShown = !passwordsShown"
                    >
                        <EyeOff
                            v-if="passwordsShown"
                            class="size-[1.2em] shrink-0"
                            aria-hidden="true"
                        />
                        <Eye
                            v-else
                            class="size-[1.2em] shrink-0"
                            aria-hidden="true"
                        />
                        {{ passwordsShown ? 'Ocultar' : 'Mostrar' }}
                    </button>
                </div>

                <FormField
                    for="password-confirmation"
                    label="Confirmar palavra-passe"
                    :error="confirmationError ?? errors.password_confirmation"
                    error-id="password-confirmation-error"
                    #default="{ validation }"
                    ><input
                        v-bind="validation"
                        id="password-confirmation"
                        ref="confirmationInput"
                        name="password_confirmation"
                        :type="passwordsShown ? 'text' : 'password'"
                        autocomplete="new-password"
                        autocapitalize="none"
                        autocorrect="off"
                        spellcheck="false"
                        enterkeyhint="done"
                        required
                        class="block form-input"
                        @input="checkConfirmation()"
                        @change="checkConfirmation(true)"
                        @blur="checkConfirmation(true)"
                        @invalid="checkConfirmation(true)"
                /></FormField>
            </div>

            <ProfileReminderOptIn v-if="canRequestReminder && !invitation" />

            <div>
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
                    {{ processing ? 'A criar…' : 'Criar conta' }}
                </AppButton>
            </div>
        </Form>

        <template v-if="googleEnabled">
            <div
                class="my-5 flex items-center gap-4 text-[0.8125rem] text-[var(--ui-ink-3)]"
            >
                <span class="h-px flex-1 bg-[var(--ui-line)]" />ou<span
                    class="h-px flex-1 bg-[var(--ui-line)]"
                />
            </div>
            <AppButton
                variant="outline"
                size="lg"
                external
                :href="googleRedirect.url()"
                class="access-provider w-full"
            >
                <GoogleMark />
                Continuar com Google
            </AppButton>
        </template>

        <template #footer>
            <p class="text-center">
                Já tem conta?
                <Link
                    :href="login.url()"
                    class="tap-target rounded font-semibold text-[var(--ui-ink)] focus-ring active:opacity-70 pointer-fine:hover:underline pointer-fine:hover:underline-offset-2"
                    >Entrar</Link
                >
            </p>
        </template>
    </AuthLayout>
</template>
