<script setup lang="ts">
import { Head, useHttp } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    CircleCheck,
    Info,
    LoaderCircle,
    LockKeyhole,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CopyButton from '@/components/CopyButton.vue';
import FormField from '@/components/FormField.vue';
import GoogleMark from '@/components/GoogleMark.vue';
import PageHeader from '@/components/PageHeader.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { billingDate } from '@/lib/billing';
import { confirmAction } from '@/lib/confirm';
import type { ConfirmRequest } from '@/lib/confirm';
import { edit, update } from '@/routes/support/google';

interface Settings {
    revision: number;
    enabled: boolean;
    paused: boolean;
    activeId: string | null;
    activeError: boolean;
    server: boolean;
    activatedAt: string | null;
    pendingId: string | null;
    pendingError: boolean;
}
type Change = 'activate' | 'discard' | 'pause' | 'resume';
type Action = 'stage' | Change;
type Submission = {
    revision: number;
    action: Action;
    confirmed?: boolean;
    client_id?: string;
    client_secret?: string;
};

const props = defineProps<{
    settings: Settings;
    callbackUrl: string;
    canChange: boolean;
}>();
const current = ref(props.settings);
const fields = ref<HTMLFormElement | null>(null);
const reset = ref(0);
const reload = ref(false);
const busy = ref<Action | null>(null);
const failure = ref('');
const success = ref('');
const pending = computed(
    () => !!current.value.pendingId || current.value.pendingError,
);
const disabled = computed(
    () => !props.canChange || !!busy.value || reload.value,
);
const status = computed(() => {
    if (current.value.activeError) {
        return 'Requer atenção';
    }

    if (current.value.paused) {
        return 'Em pausa';
    }

    return current.value.enabled ? 'Activa' : 'Inactiva';
});
const description = computed(() => {
    if (current.value.activeError) {
        return 'Não foi possível ler as credenciais em uso. Guarde um novo par para recuperar o acesso com Google.';
    }

    if (current.value.enabled) {
        return 'Os clientes podem usar a Google ao entrar ou criar conta. A autenticação multifactor mantém-se.';
    }

    if (current.value.paused) {
        return 'A opção foi retirada da entrada e do registo. As sessões abertas continuam válidas.';
    }

    return 'O botão Continuar com Google fica disponível na entrada e no registo depois da activação.';
});
const form = useHttp<Submission, Settings>({
    revision: current.value.revision,
    action: 'stage',
});

// Never put the credentials in reactive form defaults, page props or browser history.
function field(id: string): string {
    const input = fields.value?.elements.namedItem(id);

    return input instanceof HTMLInputElement ? input.value : '';
}
form.transform(({ action, revision }) =>
    action === 'stage'
        ? {
              action,
              revision,
              client_id: field('google-client'),
              client_secret: field('google-secret'),
          }
        : { action, revision, confirmed: true },
);

function clearFields() {
    fields.value?.reset();
    reset.value++;
}
onMounted(() => window.addEventListener('pagehide', clearFields));
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', clearFields);
    clearFields();
    form.cancel();
});

const notices: Record<Action, string> = {
    stage: 'Credenciais guardadas. Reveja o cliente antes de activar.',
    activate: 'Entrada com Google activada para todas as empresas.',
    discard: 'Credenciais pendentes eliminadas.',
    pause: 'Entrada com Google em pausa.',
    resume: 'Entrada com Google reactivada.',
};

function confirmation(action: Change): ConfirmRequest {
    switch (action) {
        case 'activate':
            return {
                tone: 'neutral',
                title: current.value.activeId
                    ? 'Substituir o cliente Google?'
                    : 'Activar a entrada com Google?',
                message:
                    'O cliente ' +
                    current.value.pendingId +
                    ' será usado na entrada e no registo de todas as empresas. Confirme que guardou o endereço de retorno na Google.',
                confirmLabel: current.value.activeId
                    ? 'Substituir e activar'
                    : 'Activar para todos',
            };
        case 'pause':
            return {
                title: 'Pausar a entrada com Google?',
                message:
                    'A opção vai desaparecer da entrada e do registo para todas as empresas. As sessões abertas continuam válidas.',
                confirmLabel: 'Pausar entrada',
            };
        case 'resume':
            return {
                tone: 'neutral',
                title: 'Retomar a entrada com Google?',
                message:
                    'O cliente ' +
                    current.value.activeId +
                    ' volta a estar disponível para todas as empresas.',
                confirmLabel: 'Retomar entrada',
            };
        case 'discard':
            return {
                title: 'Eliminar as credenciais pendentes?',
                message:
                    'A configuração em uso mantém-se. Para recuperar este par terá de o introduzir novamente.',
                confirmLabel: 'Eliminar credenciais',
                tone: 'danger',
            };
    }
}

function feedback(code?: number) {
    reload.value = code !== 422 || !!form.errors.revision;
    failure.value =
        form.errors.revision ||
        form.errors.action ||
        form.errors.confirmed ||
        (code === 423
            ? 'Volte a confirmar a palavra-passe antes de continuar.'
            : code === 422
              ? 'Reveja os campos e volte a introduzir as credenciais.'
              : code === 429
                ? 'Demasiadas tentativas. Aguarde um minuto antes de voltar a tentar.'
                : 'Não foi possível confirmar o resultado. Actualize a página antes de tentar novamente.');
}
async function submit(action: Action) {
    if (disabled.value) {
        return;
    }

    if (action !== 'stage' && !(await confirmAction(confirmation(action)))) {
        return;
    }

    if (disabled.value) {
        return;
    }

    busy.value = action;
    failure.value = '';
    success.value = '';
    form.clearErrors();

    try {
        form.action = action;
        form.revision = current.value.revision;
        const response = await form.submit(update());

        if (!response || response.revision !== current.value.revision + 1) {
            feedback(form.hasErrors ? 422 : undefined);

            return;
        }

        current.value = response;
        success.value = notices[action];
    } catch (error) {
        feedback(
            (error as { response?: { status?: number } })?.response?.status,
        );
    } finally {
        clearFields();
        busy.value = null;
    }
}
</script>

<template>
    <AppLayout>
        <Head title="Entrar com Google" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Plataforma · Acesso"
                    title="Entrar com Google"
                >
                    <template #avatar>
                        <span
                            class="grid size-11 shrink-0 place-items-center rounded-xl border border-[var(--ui-line)]"
                        >
                            <GoogleMark />
                        </span>
                    </template>
                </PageHeader>
                <div
                    class="max-w-3xl text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
                >
                    <section
                        aria-labelledby="google-status"
                        class="flex flex-wrap items-center justify-between gap-4 border-b border-[var(--ui-line)] pb-6"
                    >
                        <div class="min-w-0 flex-1 basis-72 space-y-1.5">
                            <h2
                                id="google-status"
                                class="flex flex-wrap items-center gap-2 font-semibold text-[var(--ui-ink)]"
                            >
                                <span
                                    class="size-2 rounded-full"
                                    :class="
                                        current.enabled
                                            ? 'bg-[var(--ui-positive)]'
                                            : 'bg-[var(--ui-ink-3)]'
                                    "
                                    aria-hidden="true"
                                />
                                {{ status }}
                                <span
                                    v-if="current.activeId"
                                    class="font-mono text-xs font-normal text-[var(--ui-ink-3)]"
                                    >{{ current.activeId }}</span
                                >
                            </h2>
                            <p>{{ description }}</p>
                            <p
                                v-if="current.server"
                                class="text-xs text-[var(--ui-ink-3)]"
                            >
                                Configurada no servidor.
                            </p>
                            <p
                                v-else-if="current.activatedAt"
                                class="text-xs text-[var(--ui-ink-3)]"
                            >
                                Activada em
                                {{ billingDate(current.activatedAt) }}
                            </p>
                        </div>
                        <AppButton
                            v-if="current.enabled"
                            :disabled="disabled"
                            @click="submit('pause')"
                            >Pausar entrada</AppButton
                        >
                        <AppButton
                            v-else-if="current.paused && current.activeId"
                            :disabled="disabled"
                            @click="submit('resume')"
                            >Retomar entrada</AppButton
                        >
                    </section>
                    <p
                        v-if="!canChange"
                        class="mt-5 flex items-start gap-2 rounded-lg bg-[var(--ui-wash)] p-3"
                    >
                        <Info
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />Só pode alterar estas definições em produção, numa
                        ligação segura.
                    </p>
                    <div
                        v-if="failure"
                        role="alert"
                        class="mt-5 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--ui-critical-wash)] px-4 py-3 text-[var(--ui-critical)]"
                    >
                        {{ failure }}
                        <AppButton
                            v-if="reload"
                            size="sm"
                            :href="edit.url()"
                            external
                            >Actualizar página</AppButton
                        >
                    </div>
                    <p
                        v-if="success"
                        role="status"
                        class="mt-5 flex items-start gap-2 text-[var(--ui-positive)]"
                    >
                        <CircleCheck
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />{{ success }}
                    </p>
                    <section
                        v-if="pending"
                        aria-labelledby="pending-credentials"
                        class="mt-6 space-y-3 rounded-xl surface p-5 sm:p-6"
                    >
                        <h2
                            id="pending-credentials"
                            class="text-[0.9375rem] font-semibold text-[var(--ui-ink)]"
                        >
                            Credenciais pendentes
                        </h2>
                        <p v-if="current.pendingError">
                            Não foi possível ler o par guardado. Elimine-o e
                            introduza novas credenciais.
                        </p>
                        <p v-else>
                            Cliente
                            <span class="font-mono text-[var(--ui-ink)]">{{
                                current.pendingId
                            }}</span
                            >. A Facturac verificou o formato. A ligação à
                            Google só é testada ao entrar.
                        </p>
                        <div class="flex flex-wrap gap-2 pt-1">
                            <AppButton
                                v-if="current.pendingId"
                                variant="ink"
                                :disabled="disabled"
                                @click="submit('activate')"
                            >
                                <LoaderCircle
                                    v-if="busy === 'activate'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                {{
                                    current.activeId
                                        ? 'Substituir e activar'
                                        : 'Activar entrada'
                                }}
                            </AppButton>
                            <AppButton
                                :disabled="disabled"
                                @click="submit('discard')"
                                >Eliminar pendentes</AppButton
                            >
                        </div>
                    </section>
                    <section
                        aria-labelledby="callback"
                        class="space-y-3 border-b border-[var(--ui-line)] py-6"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2"
                        >
                            <h2
                                id="callback"
                                class="text-[0.9375rem] font-semibold text-[var(--ui-ink)]"
                            >
                                Endereço de retorno
                            </h2>
                            <a
                                class="inline-flex items-center gap-1 rounded text-[0.8125rem] font-medium text-[var(--ui-ink)] underline-offset-4 focus-ring hover:underline"
                                href="https://developers.google.com/identity/gsi/web/guides/get-google-api-clientid"
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                Guia da Google<ArrowUpRight
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                            </a>
                        </div>
                        <p>
                            Na Google Cloud, abra
                            <strong>Google Auth Platform → Clientes</strong>.
                            Escolha um cliente OAuth do tipo
                            <strong>Aplicação Web</strong> e adicione este
                            endereço aos URI de redireccionamento autorizados.
                        </p>
                        <div
                            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-wash)] py-2 ps-3 pe-2"
                        >
                            <code
                                class="min-w-0 font-mono text-[0.8125rem] break-all text-[var(--ui-ink)] select-all"
                                >{{ callbackUrl }}</code
                            >
                            <CopyButton :value="callbackUrl" label="Copiar" />
                        </div>
                    </section>
                    <form
                        v-if="!pending && canChange"
                        ref="fields"
                        autocomplete="off"
                        aria-labelledby="google-credentials"
                        class="space-y-4 py-6"
                        method="post"
                        @submit.prevent="submit('stage')"
                    >
                        <div class="space-y-1.5">
                            <h2
                                id="google-credentials"
                                class="text-[0.9375rem] font-semibold text-[var(--ui-ink)]"
                            >
                                {{
                                    current.activeId
                                        ? 'Substituir credenciais'
                                        : 'Credenciais do cliente Web'
                                }}
                            </h2>
                            <p>
                                Copie os dois valores do mesmo cliente. Guardar
                                mantém a configuração actual até confirmar a
                                activação.
                            </p>
                        </div>
                        <div
                            :key="reset"
                            class="grid items-start gap-4 sm:grid-cols-2"
                        >
                            <FormField
                                v-slot="{ validation }"
                                for="google-client"
                                label="Client ID"
                                :error="form.errors.client_id"
                            >
                                <PasswordInput
                                    id="google-client"
                                    label="Client ID"
                                    placeholder="ID do cliente Web"
                                    autocomplete="new-password"
                                    maxlength="255"
                                    required
                                    :disabled="disabled"
                                    v-bind="validation"
                                />
                            </FormField>
                            <FormField
                                v-slot="{ validation }"
                                for="google-secret"
                                label="Client Secret"
                                :error="form.errors.client_secret"
                            >
                                <PasswordInput
                                    id="google-secret"
                                    label="Client Secret"
                                    placeholder="Segredo do cliente Web"
                                    autocomplete="new-password"
                                    maxlength="512"
                                    required
                                    :disabled="disabled"
                                    v-bind="validation"
                                />
                            </FormField>
                        </div>
                        <div
                            class="flex flex-wrap items-center justify-between gap-4 pt-1"
                        >
                            <p
                                class="flex min-w-0 items-center gap-2 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                <LockKeyhole
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                />Credenciais cifradas no servidor.
                            </p>
                            <AppButton
                                type="submit"
                                variant="ink"
                                :disabled="disabled"
                                class="max-sm:w-full"
                            >
                                <LoaderCircle
                                    v-if="busy === 'stage'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                Guardar sem activar
                            </AppButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
