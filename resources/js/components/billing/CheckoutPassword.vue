<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { ArrowLeft, LoaderCircle } from '@lucide/vue';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { store as confirmPassword } from '@/routes/password/confirm';

const emit = defineEmits<{ finish: [confirmed: boolean] }>();
const form = ref<HTMLFormElement | null>(null);
const request = useHttp(confirmPassword(), { password: '' });
const failed =
    'Não foi possível confirmar a identidade. Verifique a ligação e tente novamente.';

function focusPassword(): void {
    form.value?.querySelector('input')?.focus();
}

async function confirm(): Promise<void> {
    if (!form.value || request.processing) {
        return;
    }

    const password = new FormData(form.value).get('password');

    if (typeof password !== 'string' || !password) {
        focusPassword();

        return;
    }

    request.clearErrors();
    request.transform(() => ({ password }));
    form.value.reset();

    try {
        await request.submit({
            onSuccess: (_, response) => {
                if (response.status === 201) {
                    emit('finish', true);
                } else {
                    request.setError('password', failed);
                }
            },
            onHttpException: ({ status }) => {
                request.setError(
                    'password',
                    status === 429
                        ? 'Demasiadas tentativas. Aguarde um momento antes de tentar novamente.'
                        : status === 419
                          ? 'A sessão expirou. Actualize a página e volte a entrar.'
                          : failed,
                );

                return false;
            },
        });
    } catch {
        if (!request.hasErrors) {
            request.setError('password', failed);
        }
    } finally {
        request.transform((data) => data);

        if (request.hasErrors) {
            await nextTick();
            focusPassword();
        }
    }
}

onMounted(focusPassword);
onBeforeUnmount(() => request.cancel());
</script>

<template>
    <form
        ref="form"
        class="grid min-w-0 gap-4 text-sm"
        @submit.prevent="confirm"
    >
        <div class="space-y-2">
            <slot>
                <h3 class="font-semibold text-[var(--ui-ink)]">
                    Confirme a sua identidade
                </h3>
            </slot>
            <p class="text-[var(--ui-ink-2)]">
                Use a palavra-passe do Facturac. Os dados ficam nesta página e
                poderá rever tudo antes de continuar.
            </p>
        </div>
        <FormField
            for="checkout-password"
            label="Palavra-passe"
            :error="request.errors.password"
            error-id="checkout-password-error"
            #default="{ validation }"
        >
            <PasswordInput
                v-bind="validation"
                id="checkout-password"
                name="password"
                label="a palavra-passe"
                autocomplete="current-password"
                required
                :disabled="request.processing"
                @input="request.clearErrors('password')"
            />
        </FormField>
        <div class="grid gap-2">
            <AppButton
                type="submit"
                variant="ink"
                size="lg"
                :disabled="request.processing"
            >
                <LoaderCircle
                    v-if="request.processing"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                />
                {{
                    request.processing ? 'A confirmar…' : 'Confirmar identidade'
                }}
            </AppButton>
            <AppButton
                :disabled="request.processing"
                @click="emit('finish', false)"
            >
                <ArrowLeft class="size-4" aria-hidden="true" />
                Voltar à revisão
            </AppButton>
        </div>
    </form>
</template>
