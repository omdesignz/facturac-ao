<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, Building2, LoaderCircle } from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import ProfileReminderOptIn from '@/components/ProfileReminderOptIn.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { logout } from '@/routes';
import { invitation as review } from '@/routes/team';
import { store as workspaceStore } from '@/routes/workspace';

const page = usePage();
const props = defineProps<{
    invitations: { id: string; company: string }[];
    canRequestReminder?: boolean;
}>();
const creating = ref(!props.invitations?.length);
</script>

<template>
    <AuthLayout
        :title="
            creating ? 'Como chama o seu negócio?' : 'Convites de administração'
        "
        :description="
            creating
                ? `Olá, ${page.props.auth.user?.name ?? ''}. Este nome identifica a sua conta na aplicação.`
                : 'Reveja o convite para entrar numa empresa. Não precisa de criar outro espaço.'
        "
    >
        <Head
            :title="
                creating
                    ? 'Criar espaço de trabalho'
                    : 'Convites de administração'
            "
        />

        <div v-if="invitations?.length" class="mb-6 space-y-3">
            <Link
                v-for="invite in invitations"
                :key="invite.id"
                :href="review.url(invite.id)"
                class="flex items-center justify-between gap-3 rounded-xl border border-[var(--ui-line)] p-4 text-sm focus-ring hover:bg-[var(--ui-wash)]"
            >
                <span class="min-w-0">
                    <strong class="block font-semibold wrap-anywhere">{{
                        invite.company
                    }}</strong>
                    <span class="text-[var(--ui-ink-2)]">Rever convite</span>
                </span>
                <ArrowRight class="size-4 shrink-0" aria-hidden="true" />
            </Link>
            <AppButton
                v-if="!creating"
                variant="quiet"
                class="w-full"
                @click="creating = true"
                >Criar a minha própria empresa</AppButton
            >
        </div>

        <div
            v-if="creating"
            class="mb-6 flex gap-3 rounded-xl bg-brand-50 p-4 text-sm/6 text-brand-900 ring-1 ring-brand-200 dark:bg-brand-400/10 dark:text-brand-200 dark:ring-brand-400/20"
        >
            <Building2 class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <span
                >Use um nome fácil de reconhecer. A denominação legal e o NIF
                vêm a seguir.</span
            >
        </div>

        <Form
            v-if="creating"
            v-bind="workspaceStore.form()"
            class="space-y-5"
            #default="{ errors, processing }"
        >
            <FormField
                for="workspace-name"
                label="Nome do espaço"
                :error="errors.workspace_name"
                #default="{ validation }"
                ><input
                    v-bind="validation"
                    id="workspace-name"
                    name="workspace_name"
                    type="text"
                    autocomplete="organization"
                    required
                    autofocus
                    class="block form-input"
                    placeholder="Ex.: Kwanza Mercantil"
            /></FormField>

            <ProfileReminderOptIn
                v-if="canRequestReminder && !invitations?.length"
            />
            <AppButton
                variant="gold"
                type="submit"
                :disabled="processing"
                class="w-full"
            >
                <LoaderCircle
                    v-if="processing"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                />
                {{ processing ? 'A criar…' : 'Criar espaço' }}
            </AppButton>
        </Form>

        <template #footer>
            <p class="text-center">
                Não é a conta certa?
                <Link
                    :href="logout.url()"
                    method="post"
                    as="button"
                    class="font-semibold text-brand-700 hover:text-brand-600 dark:text-brand-300"
                    >Terminar sessão</Link
                >
            </p>
        </template>
    </AuthLayout>
</template>
