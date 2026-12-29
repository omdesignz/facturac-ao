<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import { CheckCircle2, LoaderCircle } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { logout } from '@/routes';
import { send as verificationSend } from '@/routes/verification';

const page = usePage();
const user = computed(() => page.props.auth.user);
const linkWasSent = computed(
    () =>
        (page.props.flash as { status?: string }).status ===
        'verification-link-sent',
);
</script>

<template>
    <AuthLayout
        title="Confirme o seu email"
        :description="`Enviámos uma ligação para ${user?.email ?? 'o seu email'}.`"
    >
        <Head title="Confirmar email" />

        <div
            v-if="linkWasSent"
            class="mb-6 flex gap-3 rounded-xl bg-[var(--ui-positive-wash)] p-4 text-sm/6 text-[var(--ui-positive)]"
            role="status"
        >
            <CheckCircle2 class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <span>Foi enviada uma nova ligação de verificação.</span>
        </div>

        <p class="text-sm/6 text-[var(--ui-ink-2)]">
            Abra a ligação neste navegador. Se a mensagem ainda não chegou,
            verifique a pasta de correio não solicitado.
        </p>
        <Form
            v-bind="verificationSend.form()"
            class="mt-6"
            #default="{ processing }"
        >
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
                {{ processing ? 'A reenviar…' : 'Reenviar email' }}
            </AppButton>
        </Form>

        <template #footer>
            <p class="text-center">
                Email errado?
                <Link
                    :href="logout.url()"
                    method="post"
                    as="button"
                    class="rounded font-semibold text-[var(--ui-ink)] focus-ring hover:underline"
                    >Terminar sessão</Link
                >
            </p>
        </template>
    </AuthLayout>
</template>
