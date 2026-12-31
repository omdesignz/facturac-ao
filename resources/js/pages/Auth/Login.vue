<script setup lang="ts">
import { Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { Passkeys } from '@laravel/passkeys';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { ArrowRight, KeyRound, LoaderCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import GoogleMark from '@/components/GoogleMark.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { focusFirstInvalid } from '@/lib/focus';
import { passkeyMessage } from '@/lib/passkey-message';
import { dashboard, register } from '@/routes';
import { store as loginStore } from '@/routes/login';
import { request as passwordRequest } from '@/routes/password';
import { redirect as googleRedirect } from '@/routes/social/google';
import { invitation as reviewInvitation } from '@/routes/team';

const props = defineProps<{
    canResetPassword: boolean;
    googleEnabled: boolean;
    invitation?: string | null;
}>();

/**
 * True only while the button below is actually working.
 *
 * The composable's own `isLoading` cannot be used here: with `autofill` on it
 * opens a conditional WebAuthn request on mount that stays pending for the
 * whole life of the page, waiting for the browser's passkey dropdown. Binding
 * the button to that leaves it reading "a confirmar" and disabled from the
 * moment the page loads, without anybody having pressed it.
 */
const confirmingPasskey = ref(false);
const openingAccount = ref(false);
const passkeyPending = computed(
    () => confirmingPasskey.value || openingAccount.value,
);
const passkeyNotice = ref<string | null>(null);

// `autofill` surfaces saved passkeys straight from the email field's dropdown;
// the button below is the explicit fallback.
const { verify: verifyPasskey, isSupported: passkeySupported } =
    usePasskeyVerify({
        autofill: true,
        onSuccess: (response) => {
            if (openingAccount.value) {
                return;
            }

            openingAccount.value = true;
            passkeyNotice.value = null;
            Passkeys.cancel();
            router.visit(
                props.invitation
                    ? reviewInvitation.url(props.invitation)
                    : (response.redirect ?? dashboard.url()),
                {
                    onFinish: () => {
                        openingAccount.value = false;
                    },
                },
            );
        },
        onError: (error) => {
            // The background request aborts whenever it is superseded or the
            // page goes away. Only an attempt the reader actually made is worth
            // putting an error under the button for.
            if (confirmingPasskey.value && !openingAccount.value) {
                passkeyNotice.value = passkeyMessage(error, 'login');
            }
        },
    });

async function signInWithPasskey(): Promise<void> {
    if (passkeyPending.value) {
        return;
    }

    confirmingPasskey.value = true;
    passkeyNotice.value = null;

    // The conditional request opened on mount still holds the browser's single
    // WebAuthn slot; starting a second one while it is pending is rejected.
    Passkeys.cancel();

    try {
        await verifyPasskey();
    } finally {
        confirmingPasskey.value = false;
    }
}

const page = usePage();
const flash = computed(
    () =>
        page.props.flash as {
            error?: string;
            status?: string;
            success?: string;
        },
);
</script>

<template>
    <AuthLayout
        title="Entre na sua conta"
        :description="
            invitation
                ? 'Entre com o email que recebeu o convite. Se ainda não tem conta, abra uma com esse endereço.'
                : undefined
        "
    >
        <Head title="Entrar" />

        <div
            v-if="flash.error"
            class="mb-5 rounded-lg bg-[var(--ui-critical-wash)] px-3 py-2.5 text-[0.8125rem]/5 font-medium text-[var(--ui-critical)]"
            role="alert"
        >
            {{ flash.error }}
        </div>
        <div
            v-else-if="flash.status || flash.success"
            class="mb-5 rounded-lg bg-[var(--ui-positive-wash)] px-3 py-2.5 text-[0.8125rem]/5 font-medium text-[var(--ui-positive)]"
            role="status"
        >
            {{ flash.success ?? flash.status }}
        </div>

        <Form
            v-bind="loginStore.form()"
            :reset-on-success="['password']"
            class="flex flex-col"
            @error="focusFirstInvalid()"
            #default="{ errors, processing }"
        >
            <FormField
                for="email"
                label="Email"
                :error="errors.email"
                error-id="email-error"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="email"
                    data-auth-autofocus
                    name="email"
                    type="email"
                    inputmode="email"
                    autocomplete="username webauthn"
                    autocapitalize="none"
                    spellcheck="false"
                    required
                    class="block form-input"
                    placeholder="nome@empresa.ao"
            /></FormField>

            <FormField
                class="mt-5"
                for="password"
                label="Palavra-passe"
                :error="errors.password"
                error-id="password-error"
            >
                <template v-if="canResetPassword" #action
                    ><Link
                        :href="passwordRequest.url()"
                        class="tap-target rounded text-[0.8125rem] font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] hover:underline"
                    >
                        Esqueceu-se?
                    </Link></template
                >
                <template #default="{ validation }">
                    <PasswordInput
                        v-bind="validation"
                        id="password"
                        name="password"
                        label="a palavra-passe"
                        autocomplete="current-password"
                        required
                    />
                </template>
            </FormField>
            <label
                class="mt-3 flex min-h-11 w-fit items-center gap-2.5 text-[0.8125rem] text-[var(--ui-ink-2)]"
            >
                <input
                    name="remember"
                    type="checkbox"
                    value="1"
                    class="form-checkbox"
                />
                Manter sessão neste dispositivo
            </label>

            <AppButton
                variant="ink"
                size="lg"
                type="submit"
                :disabled="processing"
                class="mt-3 w-full text-sm"
            >
                <LoaderCircle
                    v-if="processing"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                />
                {{ processing ? 'A entrar…' : 'Entrar' }}
                <ArrowRight
                    v-if="!processing"
                    class="size-4"
                    :stroke-width="2.2"
                    aria-hidden="true"
                />
            </AppButton>
        </Form>

        <div v-if="passkeySupported || googleEnabled" class="mt-5 grid gap-3">
            <div
                class="mb-1 flex items-center gap-4 text-[0.8125rem] text-[var(--ui-ink-3)]"
                aria-hidden="true"
            >
                <span class="h-px flex-1 bg-[var(--ui-line)]" />ou<span
                    class="h-px flex-1 bg-[var(--ui-line)]"
                />
            </div>
            <template v-if="passkeySupported"
                ><AppButton
                    variant="outline"
                    size="lg"
                    :disabled="passkeyPending"
                    :aria-busy="passkeyPending"
                    aria-describedby="passkey-notice"
                    class="access-provider w-full"
                    @click="signInWithPasskey"
                >
                    <LoaderCircle
                        v-if="passkeyPending"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    <KeyRound
                        v-else
                        class="size-4"
                        :stroke-width="1.8"
                        aria-hidden="true"
                    />
                    {{
                        passkeyPending
                            ? 'A confirmar…'
                            : 'Continuar com chave de acesso'
                    }}
                </AppButton>
                <p
                    id="passkey-notice"
                    role="status"
                    class="text-center text-[0.8125rem]/5 text-[var(--ui-ink-2)] empty:hidden"
                >
                    {{ passkeyNotice }}
                </p>
            </template>
            <template v-if="googleEnabled"
                ><AppButton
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
        </div>
        <template #footer>
            Ainda não tem conta?
            <Link
                :href="register.url()"
                class="tap-target rounded font-semibold whitespace-nowrap text-[var(--ui-ink)] focus-ring hover:underline"
                >Abrir conta</Link
            >
        </template>
    </AuthLayout>
</template>
