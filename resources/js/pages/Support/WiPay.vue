<script setup lang="ts">
import { Head, useHttp } from '@inertiajs/vue3';
import {
    Activity,
    BadgeCheck,
    CircleCheck,
    CirclePause,
    CreditCard,
    LoaderCircle,
    LockKeyhole,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { billingDate } from '@/lib/billing';
import { confirmAction } from '@/lib/confirm';
import { edit, update, verify, verifySandbox } from '@/routes/support/wipay';

interface Gateway {
    revision: number;
    environment: 'sandbox' | 'production' | null;
    available: boolean;
    sandboxConfigured: boolean;
    activeId: string | null;
    activatedAt: string | null;
    pausedAt: string | null;
    pendingId: string | null;
    checkedAt: string | null;
}
type Change = 'activate' | 'discard' | 'pause' | 'resume';
type Action = 'stage' | Change;
type Operation = Action | 'verify' | 'sandbox';
type Submission = {
    action: Action;
    revision: number;
    client_id?: string;
    client_secret?: string;
    confirmed?: boolean;
};

const props = defineProps<{ gateway: Gateway; canChange: boolean }>();
const current = ref(props.gateway);
const fields = ref<HTMLFormElement | null>(null);
const reset = ref(0);
const reload = ref(false);
const failure = ref('');
const success = ref('');
const busy = ref<Operation | null>(null);
const canTestSandbox = computed(
    () =>
        props.canChange &&
        current.value.environment === 'sandbox' &&
        current.value.sandboxConfigured,
);
const status = computed(() => {
    if (current.value.pausedAt) {
        return 'Em pausa';
    }

    if (current.value.environment === 'sandbox') {
        return 'Modo de testes';
    }

    return current.value.available ? 'Em produção' : 'Inactivo';
});
const message = computed(() => {
    if (current.value.pausedAt) {
        return 'Os novos pagamentos estão suspensos. Os pedidos já enviados à WiPay podem ser concluídos.';
    }

    if (current.value.environment === 'sandbox') {
        return 'Os pagamentos de teste não activam planos nem pacotes em produção.';
    }

    if (!current.value.available) {
        return 'Os clientes ainda não podem pagar com a WiPay.';
    }

    return 'Esta conta recebe os pagamentos dos planos e dos pacotes de documentos.';
});
const form = useHttp<Submission, Gateway>({
    action: 'stage',
    revision: current.value.revision,
});
const check = useHttp<Partial<Submission>, { verified: boolean }>({});
const sandbox = useHttp<
    { revision: number; action?: never },
    { verified: boolean; environment: string }
>({
    revision: current.value.revision,
});

// Read only for this request. Inertia copies successful form data into reset defaults.
function field(id: string): string {
    const input = fields.value?.elements.namedItem(id);

    return input instanceof HTMLInputElement ? input.value : '';
}
function credentials() {
    return {
        client_id: field('merchant-id'),
        client_secret: field('merchant-secret'),
    };
}
check.transform(credentials);
form.transform(({ action, revision }) =>
    action === 'stage'
        ? { action, revision, ...credentials() }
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
    check.cancel();
    sandbox.cancel();
});

const notices: Record<Action, string> = {
    stage: 'Credenciais verificadas. A conta em uso mantém-se até à activação.',
    activate: 'Os novos pagamentos serão recebidos nesta conta.',
    discard: 'Credenciais pendentes eliminadas.',
    pause: 'Novos pagamentos em pausa.',
    resume: 'Pagamentos em produção retomados.',
};

async function submit(action: Operation) {
    if (
        !props.canChange ||
        busy.value ||
        reload.value ||
        (action === 'sandbox' && !canTestSandbox.value)
    ) {
        return;
    }

    busy.value = action;
    failure.value = '';
    success.value = '';
    form.clearErrors();
    check.clearErrors();
    sandbox.clearErrors();

    try {
        if (action === 'sandbox') {
            sandbox.revision = current.value.revision;
            const result = await sandbox.submit(verifySandbox());

            if (result?.verified === true && result.environment === 'sandbox') {
                success.value =
                    'Ligação à sandbox confirmada. A WiPay validou os acessos de pagamento e assinatura. Nenhum pagamento foi criado.';
            } else {
                feedback(sandbox.hasErrors ? 422 : undefined);
            }

            return;
        }

        if (action === 'verify') {
            const result = await check.submit(verify());

            if (result?.verified === true) {
                success.value =
                    'A WiPay confirmou os acessos de pagamento e assinatura. A Facturac não guardou as credenciais nem alterou a conta em uso.';
            } else {
                feedback(check.hasErrors ? 422 : undefined);
            }

            return;
        }

        form.revision = current.value.revision;
        form.action = action;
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
        if (action === 'stage' || action === 'verify') {
            clearFields();
            check.response = null;
        }

        sandbox.response = null;
        busy.value = null;
    }
}

function feedback(code?: number) {
    reload.value =
        code !== 422 || !!form.errors.revision || !!sandbox.errors.revision;
    failure.value =
        sandbox.errors.revision ||
        sandbox.errors.action ||
        check.errors.action ||
        form.errors.revision ||
        form.errors.action ||
        form.errors.confirmed ||
        requestFailure(code);
}

function requestFailure(code?: number): string {
    switch (code) {
        case 423:
            return 'Volte a confirmar a sua palavra-passe para continuar.';
        case 422:
            return busy.value === 'sandbox'
                ? 'Não foi possível testar a ligação à sandbox. Actualize a página e tente novamente.'
                : 'Reveja os campos e volte a introduzir o par de credenciais.';
        case 429:
            return 'Demasiadas tentativas. Aguarde um minuto antes de voltar a tentar.';
        default:
            return 'Não foi possível confirmar o resultado. Actualize a página antes de tentar novamente.';
    }
}

async function confirmSave() {
    if (
        !props.canChange ||
        busy.value ||
        reload.value ||
        !fields.value?.reportValidity()
    ) {
        return;
    }

    if (
        await confirmAction({
            title: 'Guardar credenciais?',
            message:
                'A Facturac vai verificar e guardar este par cifrado para activação posterior. Para fazer apenas um teste, cancele e escolha “Testar sem guardar”.',
            confirmLabel: 'Guardar credenciais',
            tone: 'neutral',
        })
    ) {
        await submit('stage');
    }
}

async function change(action: Change) {
    const account = current.value.activeId;
    const pending = current.value.pendingId;
    const dialog = {
        activate: {
            title: 'Activar pagamentos reais?',
            message:
                'Confirmo que ' +
                pending +
                ' é a conta de produção fornecida pela WiPay. Esta conta receberá os novos pagamentos. Os pedidos anteriores mantêm a conta original.',
            confirmLabel: 'Activar em produção',
        },
        discard: {
            title: 'Eliminar as credenciais pendentes?',
            message:
                'O par de credenciais de ' +
                pending +
                ' será apagado. A conta em uso mantém-se.',
            confirmLabel: 'Eliminar credenciais',
        },
        pause: {
            title: 'Suspender novos pagamentos?',
            message:
                'Os clientes deixam de poder iniciar pagamentos de planos ou pacotes. Os pedidos já enviados à WiPay podem ser concluídos.',
            confirmLabel: 'Suspender pagamentos',
        },
        resume: {
            title: 'Retomar pagamentos reais?',
            message:
                'Após nova verificação, a conta ' +
                account +
                ' voltará a receber pagamentos.',
            confirmLabel: 'Retomar em produção',
        },
    }[action];

    if (
        await confirmAction({
            ...dialog,
            tone:
                action === 'discard' || action === 'pause'
                    ? 'danger'
                    : 'neutral',
        })
    ) {
        await submit(action);
    }
}
</script>

<template>
    <AppLayout>
        <Head title="Pagamentos WiPay" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-7">
                <PageHeader
                    eyebrow="Plataforma"
                    title="Pagamentos WiPay"
                    description="Gira a conta que recebe os pagamentos de todas as empresas na Facturac."
                />
                <div
                    class="max-w-3xl space-y-6 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
                >
                    <section
                        class="rounded-xl surface p-5 sm:p-6"
                        aria-labelledby="merchant-status"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-3"
                        >
                            <h2
                                id="merchant-status"
                                class="flex items-center gap-2.5 font-semibold text-[var(--ui-ink)]"
                            >
                                <CreditCard
                                    class="size-[1.125rem] text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />
                                Conta em uso
                            </h2>
                            <span
                                class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium"
                                :class="
                                    current.available &&
                                    current.environment === 'production'
                                        ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                                        : 'bg-[var(--ui-wash)] text-[var(--ui-ink-2)]'
                                "
                            >
                                <span
                                    class="size-1.5 rounded-full bg-current"
                                    aria-hidden="true"
                                />
                                {{ status }}
                            </span>
                        </div>
                        <p class="mt-3">{{ message }}</p>
                        <div
                            v-if="
                                canChange && current.environment === 'sandbox'
                            "
                            class="mt-4 flex flex-col gap-3 border-t border-[var(--ui-line)] pt-4 sm:flex-row sm:items-center sm:justify-between sm:gap-6"
                            :aria-busy="busy === 'sandbox'"
                        >
                            <p v-if="canTestSandbox" class="text-[0.8125rem]">
                                O teste usa as credenciais já configuradas no
                                servidor e não cria pagamentos.
                            </p>
                            <p v-else class="text-[0.8125rem]">
                                As credenciais da sandbox não estão disponíveis
                                no servidor.
                            </p>
                            <AppButton
                                v-if="canTestSandbox"
                                type="button"
                                class="shrink-0 max-sm:w-full"
                                :disabled="!!busy || reload"
                                @click="submit('sandbox')"
                            >
                                <LoaderCircle
                                    v-if="busy === 'sandbox'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                <Activity
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{
                                    busy === 'sandbox'
                                        ? 'A testar a sandbox…'
                                        : 'Testar ligação à sandbox'
                                }}
                            </AppButton>
                        </div>
                        <div
                            v-if="current.activeId"
                            class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] pt-4"
                        >
                            <div>
                                <code
                                    class="font-medium text-[var(--ui-ink)]"
                                    >{{ current.activeId }}</code
                                >
                                <p class="mt-1 text-xs text-[var(--ui-ink-3)]">
                                    {{
                                        current.pausedAt
                                            ? 'Suspensa'
                                            : 'Activada'
                                    }}
                                    em
                                    {{
                                        billingDate(
                                            current.pausedAt ??
                                                current.activatedAt,
                                            true,
                                        )
                                    }}
                                </p>
                            </div>
                            <AppButton
                                v-if="canChange"
                                :disabled="!!busy || reload"
                                @click="
                                    change(
                                        current.pausedAt ? 'resume' : 'pause',
                                    )
                                "
                            >
                                <LoaderCircle
                                    v-if="busy === 'resume' || busy === 'pause'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                <CirclePause
                                    v-else-if="!current.pausedAt"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{
                                    current.pausedAt
                                        ? 'Retomar pagamentos'
                                        : 'Suspender pagamentos'
                                }}
                            </AppButton>
                        </div>
                    </section>
                    <div
                        v-if="failure"
                        role="alert"
                        class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-[var(--ui-critical-wash)] px-4 py-3 text-[var(--ui-critical)]"
                    >
                        <p class="min-w-0 flex-auto">{{ failure }}</p>
                        <AppButton
                            v-if="reload"
                            size="sm"
                            :href="edit.url()"
                            external
                            >Voltar a verificar</AppButton
                        >
                    </div>
                    <p
                        v-else-if="success"
                        role="status"
                        class="flex items-start gap-2 text-[var(--ui-positive)]"
                    >
                        <CircleCheck
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        {{ success }}
                    </p>
                    <section
                        v-if="!canChange"
                        class="flex items-start gap-2.5 border-t border-[var(--ui-line)] pt-5"
                    >
                        <LockKeyhole
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <p>
                            Só é possível alterar as credenciais na plataforma
                            de produção, com uma ligação segura.
                        </p>
                    </section>
                    <section
                        v-else-if="current.pendingId"
                        aria-labelledby="pending-credentials"
                    >
                        <h2
                            id="pending-credentials"
                            class="text-base font-semibold tracking-tight text-[var(--ui-ink)]"
                        >
                            Confirmar a conta de produção
                        </h2>
                        <div
                            class="mt-4 flex items-start gap-3 border-y border-[var(--ui-line)] py-4"
                        >
                            <BadgeCheck
                                class="mt-0.5 size-5 shrink-0 text-[var(--ui-positive)]"
                                aria-hidden="true"
                            />
                            <div>
                                <code
                                    class="font-semibold text-[var(--ui-ink)]"
                                    >{{ current.pendingId }}</code
                                >
                                <p class="mt-1 text-[var(--ui-ink-3)]">
                                    Acessos de pagamento e assinatura
                                    verificados em
                                    {{ billingDate(current.checkedAt, true) }}.
                                </p>
                            </div>
                        </div>
                        <p class="mt-4">
                            A verificação não distingue as contas de teste das
                            de produção. Confira o final do Client ID com os
                            dados de produção recebidos da WiPay antes de
                            activar.
                        </p>
                        <div class="mt-5 flex flex-wrap items-center gap-2">
                            <AppButton
                                variant="ink"
                                :disabled="!!busy || reload"
                                @click="change('activate')"
                            >
                                <LoaderCircle
                                    v-if="busy === 'activate'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                Activar pagamentos reais
                            </AppButton>
                            <AppButton
                                variant="quiet"
                                :disabled="!!busy || reload"
                                @click="change('discard')"
                                >Descartar</AppButton
                            >
                        </div>
                    </section>

                    <form
                        v-else
                        ref="fields"
                        autocomplete="off"
                        aria-labelledby="merchant-credentials"
                        :aria-busy="busy === 'stage' || busy === 'verify'"
                        @input="success = ''"
                        @submit.prevent="submit('verify')"
                    >
                        <h2
                            id="merchant-credentials"
                            class="text-base font-semibold tracking-tight text-[var(--ui-ink)]"
                        >
                            {{
                                current.activeId
                                    ? 'Testar ou substituir credenciais'
                                    : 'Credenciais de produção'
                            }}
                        </h2>
                        <p class="mt-1.5">
                            Use as credenciais de produção fornecidas pela
                            WiPay. O teste verifica os acessos de pagamento e
                            assinatura sem fazer cobranças nem mudar a conta em
                            uso.
                        </p>
                        <div
                            :key="reset"
                            class="mt-5 grid gap-4 sm:grid-cols-2 sm:items-start"
                        >
                            <FormField
                                v-slot="{ validation }"
                                for="merchant-id"
                                label="Client ID"
                                :error="
                                    check.errors.client_id ||
                                    form.errors.client_id
                                "
                            >
                                <PasswordInput
                                    id="merchant-id"
                                    label="Client ID"
                                    placeholder="wp_…"
                                    autocomplete="off"
                                    maxlength="255"
                                    required
                                    :disabled="!!busy || reload"
                                    v-bind="validation"
                                />
                            </FormField>
                            <FormField
                                v-slot="{ validation }"
                                for="merchant-secret"
                                label="Client Secret"
                                :error="
                                    check.errors.client_secret ||
                                    form.errors.client_secret
                                "
                            >
                                <PasswordInput
                                    id="merchant-secret"
                                    label="Client Secret"
                                    placeholder="WPS_…"
                                    autocomplete="new-password"
                                    maxlength="512"
                                    required
                                    :disabled="!!busy || reload"
                                    v-bind="validation"
                                />
                            </FormField>
                        </div>
                        <div class="mt-5 flex flex-wrap items-center gap-2.5">
                            <AppButton
                                type="submit"
                                variant="ink"
                                class="max-sm:w-full"
                                :disabled="!!busy || reload"
                            >
                                <LoaderCircle
                                    v-if="busy === 'verify'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                <ShieldCheck
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{
                                    busy === 'verify'
                                        ? 'A testar…'
                                        : 'Testar sem guardar'
                                }}
                            </AppButton>
                            <AppButton
                                type="button"
                                class="max-sm:w-full"
                                :disabled="!!busy || reload"
                                @click="confirmSave"
                            >
                                <LoaderCircle
                                    v-if="busy === 'stage'"
                                    class="size-4 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                                <LockKeyhole
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{
                                    busy === 'stage'
                                        ? 'A verificar…'
                                        : 'Verificar e guardar'
                                }}
                            </AppButton>
                        </div>
                        <p class="mt-4 text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Após o teste, os campos ficam vazios. Guardar exige
                            uma confirmação separada.
                        </p>
                    </form>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
