<script setup lang="ts">
import {
    Form,
    Head,
    Link,
    router,
    useForm,
    useHttp,
    usePage,
} from '@inertiajs/vue3';
import {
    Monitor,
    ArrowRight,
    Bell,
    Check,
    Copy,
    LogOut,
    MonitorSmartphone,
    KeyRound,
    LoaderCircle,
    LockKeyhole,
    RefreshCw,
    ShieldCheck,
    ShieldOff,
    Smartphone,
    Timer,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AccountSettingsNav from '@/components/AccountSettingsNav.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import GoogleMark from '@/components/GoogleMark.vue';
import OneTimeCodeInput from '@/components/OneTimeCodeInput.vue';
import PasskeyManager from '@/components/PasskeyManager.vue';
import type { Passkey } from '@/components/PasskeyManager.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { show as agtConnection } from '@/routes/agt/connection';
import { security } from '@/routes/settings';
import { update as updateIssuingVerification } from '@/routes/settings/issuing-verification';
import { update as updateNotifications } from '@/routes/settings/notifications';
import {
    destroy as destroySession,
    destroyOthers as destroyOtherSessions,
} from '@/routes/settings/sessions';
import { update as updateWorkSession } from '@/routes/settings/work-session';
import {
    confirm as confirmTwoFactor,
    disable as disableTwoFactor,
    enable as enableTwoFactor,
    qrCode,
    recoveryCodes,
    regenerateRecoveryCodes,
} from '@/routes/two-factor';
import type { SelectOption } from '@/types/select';

interface TwoFactorState {
    enabled: boolean;
    confirmed: boolean;
    required_for_role: boolean;
}

interface QrCodeResponse {
    svg: string;
    url: string;
}

interface WorkSessionState {
    minutes: number;
    min_minutes: number;
    max_minutes: number;
    enabled: boolean;
}

interface ActiveSession {
    id: string;
    is_current: boolean;
    ip_address: string | null;
    browser: string;
    platform: string;
    last_active_at: string | null;
}

interface NotificationTopicState {
    value: string;
    label: string;
    description: string;
    database: boolean;
    mail: boolean;
}

const props = defineProps<{
    twoFactor: TwoFactorState;
    workSessionPreference: WorkSessionState;
    passkeys: Passkey[];
    socialConnections: {
        google: boolean;
    };
    notificationTopics: NotificationTopicState[];
    sessions: ActiveSession[];
    issuingVerification: {
        required: boolean;
        can_change: boolean;
    };
}>();

const page = usePage();
const securityAreas = [
    { id: 'acesso', label: 'Acesso', icon: ShieldCheck, href: security.url() },
    {
        id: 'sessoes',
        label: 'Sessões',
        icon: MonitorSmartphone,
        href: security.url({ query: { area: 'sessoes' } }),
    },
    {
        id: 'notificacoes',
        label: 'Notificações',
        icon: Bell,
        href: security.url({ query: { area: 'notificacoes' } }),
    },
];
const section = computed(() => {
    const area = new URLSearchParams(page.url.split('?')[1]).get('area');

    return securityAreas.find((item) => item.id === area)?.id ?? 'acesso';
});
const continueSetup = computed(() => {
    const workspace = page.props.currentWorkspace;

    return (
        props.twoFactor.confirmed &&
        !page.props.impersonation &&
        (workspace?.role === 'owner' || workspace?.role === 'administrator') &&
        workspace.legal_entity?.status === 'configured' &&
        !workspace.legal_entity.agt.verified
    );
});
const passkeysFirst = computed(() => props.twoFactor.confirmed);

function durationLabel(minutes: number): string {
    if (minutes < 60) {
        return minutes + ' minutos';
    }

    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    return (
        hours +
        (hours === 1 ? ' hora' : ' horas') +
        (rest ? ' e ' + rest + ' min' : '')
    );
}

const issuingVerificationForm = useForm({
    requires_mfa_to_issue: props.issuingVerification.required,
});

/**
 * The owner's switch for the whole company. Turning it off is the risky
 * direction, so it says what changes before it is saved.
 */
async function setIssuingVerification(required: boolean): Promise<void> {
    if (!required) {
        const confirmed = await confirmAction({
            title: 'Deixar de pedir a verificação em dois passos para emitir?',
            message:
                'Quem pode emitir nesta empresa passa a emitir só com a palavra-passe. Entrar na conta, a ligação à AGT, o plano e as integrações continuam a pedir a verificação.',
            confirmLabel: 'Deixar de pedir',
        });

        if (!confirmed) {
            issuingVerificationForm.requires_mfa_to_issue = true;

            return;
        }
    }

    issuingVerificationForm.requires_mfa_to_issue = required;
    issuingVerificationForm.put(updateIssuingVerification.url(), {
        preserveScroll: true,
        onError: () => {
            issuingVerificationForm.requires_mfa_to_issue =
                props.issuingVerification.required;
        },
    });
}

const workSessionForm = useForm({
    work_session_minutes: props.workSessionPreference.minutes,
});

/** Common focus-block lengths, with the current value kept selectable. */
const workSessionOptions = computed<SelectOption<number>[]>(() => {
    const presets = [15, 25, 45, 60, 90, 120, 240];
    const values = presets.includes(props.workSessionPreference.minutes)
        ? presets
        : [...presets, props.workSessionPreference.minutes].sort(
              (a, b) => a - b,
          );

    return values
        .filter(
            (minutes) =>
                minutes >= props.workSessionPreference.min_minutes &&
                minutes <= props.workSessionPreference.max_minutes,
        )
        .map((minutes) => ({
            value: minutes,
            label: durationLabel(minutes),
        }));
});

const dateTimeFormatter = new Intl.DateTimeFormat('pt-PT', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

function formatDateTime(value: string | null): string {
    return value ? dateTimeFormatter.format(new Date(value)) : 'Sem registo';
}

async function endSession(session: ActiveSession): Promise<void> {
    const confirmed = await confirmAction({
        title: `Terminar a sessão em ${session.browser} no ${session.platform}?`,
        message:
            'Esse dispositivo passa a precisar de entrar outra vez. Se não o reconhece, mude também a palavra-passe.',
        confirmLabel: 'Terminar sessão',
    });

    if (!confirmed) {
        return;
    }

    router.delete(destroySession.url({ session: session.id }), {
        preserveScroll: true,
    });
}

async function endOtherSessions(): Promise<void> {
    const confirmed = await confirmAction({
        title: 'Terminar todas as outras sessões?',
        message:
            'Continua com sessão iniciada neste dispositivo; todos os outros terão de entrar outra vez.',
        confirmLabel: 'Terminar as outras',
    });

    if (!confirmed) {
        return;
    }

    router.delete(destroyOtherSessions.url(), { preserveScroll: true });
}

const notificationForm = useForm({
    topics: Object.fromEntries(
        props.notificationTopics.map((topic) => [
            topic.value,
            { database: topic.database, mail: topic.mail },
        ]),
    ) as Record<string, { database: boolean; mail: boolean }>,
});

const notificationChannels = [
    { key: 'database', label: 'Na aplicação' },
    { key: 'mail', label: 'Por email' },
] as const;
useUnsavedChanges(
    () => notificationForm.isDirty || workSessionForm.isDirty,
    () => notificationForm.processing || workSessionForm.processing,
);
function saveNotificationPreferences(): void {
    notificationForm.put(updateNotifications.url(), { preserveScroll: true });
}

function saveWorkSession(): void {
    workSessionForm.put(updateWorkSession.url(), { preserveScroll: true });
}

const qrRequest = useHttp<Record<string, never>, QrCodeResponse>(qrCode(), {});
const recoveryRequest = useHttp<Record<string, never>, string[]>(
    recoveryCodes(),
    {},
);
const copied = ref(false);
/** The 2FA confirmation boxes, emptied when a code is refused. */
const confirmationCode = ref<InstanceType<typeof OneTimeCodeInput> | null>(
    null,
);

const recoveryCodeList = computed(() => recoveryRequest.response ?? []);

async function loadQrCode(): Promise<void> {
    if (!props.twoFactor.enabled || props.twoFactor.confirmed) {
        return;
    }

    await qrRequest.submit();
}

async function loadRecoveryCodes(): Promise<void> {
    await recoveryRequest.submit();
}

async function copyRecoveryCodes(): Promise<void> {
    if (recoveryCodeList.value.length === 0) {
        return;
    }

    try {
        await navigator.clipboard.writeText(recoveryCodeList.value.join('\n'));
    } catch {
        return;
    }

    copied.value = true;
    window.setTimeout(() => {
        copied.value = false;
    }, 2500);
}

watch(
    () => [props.twoFactor.enabled, props.twoFactor.confirmed] as const,
    ([enabled, confirmed]) => {
        if (enabled && !confirmed) {
            void loadQrCode();
        }
    },
    { immediate: true },
);
</script>

<template>
    <AppLayout>
        <Head title="Segurança da conta" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <AccountSettingsNav />
                <header class="space-y-2">
                    <h1 class="text-page-title font-[650] text-[var(--ui-ink)]">
                        Segurança da conta
                    </h1>
                    <p
                        class="text-sm/6 text-pretty text-[var(--ui-ink-3)] max-sm:sr-only"
                    >
                        Proteja o acesso, reveja as sessões e escolha as
                        notificações.
                    </p>
                </header>

                <div
                    class="grid min-w-0 items-start gap-5 lg:grid-cols-[11.5rem_minmax(0,1fr)] xl:grid-cols-[13rem_minmax(0,1fr)] xl:gap-8"
                >
                    <nav
                        aria-label="Secções de segurança"
                        class="grid grid-cols-3 gap-1 rounded-xl bg-[var(--ui-wash)] p-1 lg:sticky lg:top-24 lg:grid-cols-1 lg:bg-transparent lg:p-0"
                    >
                        <Link
                            v-for="area in securityAreas"
                            :key="area.id"
                            :href="area.href"
                            :aria-current="
                                section === area.id ? 'page' : undefined
                            "
                            :class="[
                                'flex min-h-10 items-center justify-center gap-2.5 rounded-lg px-1 text-[0.78125rem] font-medium focus-ring sm:px-3 sm:text-sm lg:justify-start pointer-coarse:min-h-11',
                                section === area.id
                                    ? 'bg-[var(--surface-raised)] font-semibold text-[var(--ui-ink)] shadow-[var(--ui-control-shadow)] lg:bg-accent-400/20 lg:shadow-none'
                                    : 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]',
                            ]"
                        >
                            <component
                                :is="area.icon"
                                class="hidden size-[1.0625rem] sm:block"
                                :stroke-width="1.8"
                                aria-hidden="true"
                            />{{ area.label }}
                        </Link>
                    </nav>
                    <div class="min-w-0 space-y-5">
                        <template v-if="section === 'acesso'">
                            <div
                                v-if="continueSetup"
                                class="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-[var(--ui-positive-wash)] p-4 sm:px-5"
                            >
                                <div
                                    class="flex min-w-0 flex-[1_1_15rem] items-start gap-3"
                                >
                                    <ShieldCheck
                                        class="mt-0.5 size-5 shrink-0 text-[var(--ui-positive)]"
                                        aria-hidden="true"
                                    />
                                    <div>
                                        <h2
                                            class="text-sm/5 font-semibold text-[var(--ui-ink)]"
                                        >
                                            Conta protegida
                                        </h2>
                                        <p
                                            class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                        >
                                            Guarde os códigos de recuperação.
                                            Depois, continue a configuração da
                                            empresa.
                                        </p>
                                    </div>
                                </div>
                                <AppButton
                                    :href="agtConnection.url()"
                                    variant="ink"
                                    class="max-sm:w-full"
                                    >Continuar na Ligação AGT<ArrowRight
                                        class="size-4"
                                        aria-hidden="true"
                                /></AppButton>
                            </div>
                            <PasskeyManager
                                v-if="passkeysFirst"
                                :passkeys="passkeys"
                            />
                            <section
                                class="overflow-hidden rounded-2xl surface"
                            >
                                <div
                                    class="flex flex-col items-start gap-3 border-b border-[var(--ui-hairline)] p-4 sm:flex-row sm:justify-between sm:gap-5 sm:p-6"
                                >
                                    <div class="flex gap-4">
                                        <span
                                            class="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-400/15 text-amber-800 dark:text-amber-200"
                                        >
                                            <Smartphone
                                                class="size-5"
                                                aria-hidden="true"
                                            />
                                        </span>
                                        <div>
                                            <h2
                                                class="font-semibold text-zinc-950 dark:text-white"
                                            >
                                                Autenticação de dois factores
                                            </h2>
                                            <p
                                                class="mt-1 max-w-xl text-sm/6 text-zinc-500 dark:text-zinc-400"
                                            >
                                                Use uma aplicação de
                                                autenticação para gerar códigos
                                                temporários. O segundo factor é
                                                obrigatório para proprietários,
                                                administradores e contabilistas.
                                            </p>
                                        </div>
                                    </div>
                                    <StatusBadge
                                        class="w-fit shrink-0"
                                        :label="
                                            twoFactor.confirmed
                                                ? 'Protegida'
                                                : twoFactor.enabled
                                                  ? 'A confirmar'
                                                  : 'Inactiva'
                                        "
                                        :tone="
                                            twoFactor.confirmed
                                                ? 'success'
                                                : 'warning'
                                        "
                                    />
                                </div>

                                <div v-if="!twoFactor.enabled" class="p-6">
                                    <div
                                        v-if="twoFactor.required_for_role"
                                        class="mb-5 flex gap-3 rounded-xl bg-amber-50 p-4 text-sm/6 text-amber-900 ring-1 ring-amber-200 dark:bg-amber-400/10 dark:text-amber-200 dark:ring-amber-400/20"
                                    >
                                        <LockKeyhole
                                            class="mt-0.5 size-5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <span
                                            >Active a autenticação de dois
                                            factores para concluir a ligação à
                                            AGT e aceder às operações protegidas
                                            da empresa.</span
                                        >
                                    </div>

                                    <Form
                                        v-bind="enableTwoFactor.form()"
                                        #default="{ processing }"
                                    >
                                        <AppButton
                                            variant="ink"
                                            type="submit"
                                            :disabled="processing"
                                        >
                                            <LoaderCircle
                                                v-if="processing"
                                                class="size-4 animate-spin"
                                                aria-hidden="true"
                                            />
                                            {{
                                                processing
                                                    ? 'A preparar…'
                                                    : 'Activar MFA'
                                            }}
                                        </AppButton>
                                    </Form>
                                </div>

                                <div
                                    v-else-if="!twoFactor.confirmed"
                                    class="grid grid-cols-1 gap-8 p-6 lg:grid-cols-[13rem_minmax(0,1fr)]"
                                >
                                    <div
                                        class="grid min-h-52 place-items-center rounded-2xl bg-white p-3 ring-1 ring-zinc-200 dark:ring-white/10"
                                    >
                                        <LoaderCircle
                                            v-if="qrRequest.processing"
                                            class="size-6 animate-spin text-brand-700"
                                            aria-label="A carregar código QR"
                                        />
                                        <div
                                            v-else-if="qrRequest.response?.svg"
                                            class="size-48 [&>svg]:size-full"
                                            aria-label="Código QR para a aplicação autenticadora"
                                            v-html="qrRequest.response.svg"
                                        />
                                        <button
                                            v-else
                                            type="button"
                                            class="text-sm font-semibold text-brand-700 dark:text-brand-300"
                                            @click="loadQrCode"
                                        >
                                            Carregar código QR
                                        </button>
                                    </div>

                                    <div>
                                        <p
                                            class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                        >
                                            Passo final
                                        </p>
                                        <h3
                                            class="mt-2 text-lg font-semibold text-zinc-950 dark:text-white"
                                        >
                                            Leia o QR e confirme o código
                                        </h3>
                                        <ol
                                            class="mt-4 space-y-2 text-sm/6 text-zinc-600 dark:text-zinc-400"
                                        >
                                            <li>
                                                1. Adicione uma nova conta na
                                                aplicação autenticadora.
                                            </li>
                                            <li>2. Leia este código QR.</li>
                                            <li>
                                                3. Introduza o código de seis
                                                dígitos apresentado.
                                            </li>
                                        </ol>

                                        <Form
                                            v-bind="confirmTwoFactor.form()"
                                            @error="confirmationCode?.clear()"
                                            class="mt-6 flex max-w-sm flex-col items-start gap-4"
                                            #default="{
                                                errors,
                                                processing,
                                                submit,
                                            }"
                                        >
                                            <div class="w-full">
                                                <OneTimeCodeInput
                                                    id="confirmation-code"
                                                    ref="confirmationCode"
                                                    name="code"
                                                    label="Código de confirmação"
                                                    :error="errors.code"
                                                    error-id="confirmation-code-error"
                                                    @complete="
                                                        processing || submit()
                                                    "
                                                />
                                                <FormError
                                                    id="confirmation-code-error"
                                                    :message="errors.code"
                                                />
                                            </div>
                                            <AppButton
                                                variant="ink"
                                                type="submit"
                                                :disabled="processing"
                                            >
                                                <LoaderCircle
                                                    v-if="processing"
                                                    class="size-4 animate-spin"
                                                    aria-hidden="true"
                                                />
                                                Confirmar
                                            </AppButton>
                                        </Form>

                                        <Form
                                            v-bind="disableTwoFactor.form()"
                                            class="mt-5"
                                            #default="{ processing }"
                                        >
                                            <button
                                                type="submit"
                                                :disabled="processing"
                                                class="inline-flex items-center gap-2 text-sm font-semibold text-zinc-500 transition hover:text-rose-700 disabled:opacity-60 dark:text-zinc-400 dark:hover:text-rose-300"
                                            >
                                                <ShieldOff
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />
                                                Cancelar configuração do MFA
                                            </button>
                                        </Form>
                                    </div>
                                </div>

                                <div v-else class="p-6">
                                    <div
                                        class="flex gap-3 rounded-xl bg-emerald-50 p-4 text-sm/6 text-emerald-800 ring-1 ring-emerald-200 dark:bg-emerald-400/10 dark:text-emerald-200 dark:ring-emerald-400/20"
                                    >
                                        <ShieldCheck
                                            class="mt-0.5 size-5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <span
                                            >O segundo factor está confirmado e
                                            será pedido no próximo início de
                                            sessão.</span
                                        >
                                    </div>

                                    <div class="mt-6 flex flex-wrap gap-3">
                                        <AppButton
                                            variant="outline"
                                            :disabled="
                                                recoveryRequest.processing
                                            "
                                            @click="loadRecoveryCodes"
                                        >
                                            <LoaderCircle
                                                v-if="
                                                    recoveryRequest.processing
                                                "
                                                class="size-4 animate-spin"
                                                aria-hidden="true"
                                            />
                                            <KeyRound
                                                v-else
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                            Mostrar códigos de recuperação
                                        </AppButton>

                                        <Form
                                            v-bind="disableTwoFactor.form()"
                                            #default="{ processing }"
                                        >
                                            <button
                                                type="submit"
                                                :disabled="processing"
                                                class="flex h-10 items-center justify-center gap-2 rounded-full px-[1.125rem] text-sm font-semibold text-rose-700 ring-1 ring-rose-200 transition ring-inset hover:bg-rose-50 disabled:opacity-60 dark:text-rose-300 dark:ring-rose-400/20 dark:hover:bg-rose-400/10"
                                            >
                                                <ShieldOff
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />
                                                Desactivar MFA
                                            </button>
                                        </Form>
                                    </div>

                                    <div
                                        v-if="recoveryCodeList.length > 0"
                                        class="mt-6 rounded-2xl bg-zinc-950 p-5 text-white ring-1 ring-zinc-800"
                                    >
                                        <div
                                            class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                                        >
                                            <div>
                                                <h3 class="font-semibold">
                                                    Códigos de recuperação
                                                </h3>
                                                <p
                                                    class="mt-1 text-xs/5 text-zinc-400"
                                                >
                                                    Guarde-os fora deste
                                                    dispositivo. Cada código só
                                                    funciona uma vez.
                                                </p>
                                            </div>
                                            <button
                                                type="button"
                                                class="flex items-center gap-2 rounded-lg bg-white/10 px-3 py-2 text-xs font-semibold hover:bg-white/15"
                                                @click="copyRecoveryCodes"
                                            >
                                                <Check
                                                    v-if="copied"
                                                    class="size-4 text-emerald-300"
                                                    aria-hidden="true"
                                                />
                                                <Copy
                                                    v-else
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />
                                                {{
                                                    copied
                                                        ? 'Copiados'
                                                        : 'Copiar'
                                                }}
                                            </button>
                                        </div>
                                        <div
                                            class="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2"
                                        >
                                            <code
                                                v-for="code in recoveryCodeList"
                                                :key="code"
                                                class="rounded-lg bg-white/5 px-3 py-2 font-mono text-sm text-zinc-200"
                                                >{{ code }}</code
                                            >
                                        </div>
                                        <Form
                                            v-bind="
                                                regenerateRecoveryCodes.form()
                                            "
                                            class="mt-4"
                                            #default="{ processing }"
                                            @success="loadRecoveryCodes"
                                        >
                                            <button
                                                type="submit"
                                                :disabled="processing"
                                                class="flex items-center gap-2 text-xs font-semibold text-accent-400 hover:text-amber-200 disabled:opacity-60"
                                            >
                                                <RefreshCw
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />
                                                Gerar novos códigos e invalidar
                                                estes
                                            </button>
                                        </Form>
                                    </div>
                                </div>
                            </section>

                            <PasskeyManager
                                v-if="!passkeysFirst"
                                :passkeys="passkeys"
                            />
                            <section class="rounded-2xl surface p-6">
                                <h2
                                    class="font-semibold text-zinc-950 dark:text-white"
                                >
                                    Para emitir documentos
                                </h2>
                                <p
                                    class="mt-1 max-w-xl text-sm/6 text-zinc-500 dark:text-zinc-400"
                                >
                                    Esta opção aplica-se à emissão de documentos
                                    em toda a empresa. As operações que exigem
                                    aprovação do representante mantêm essa
                                    confirmação.
                                </p>
                                <div class="mt-5">
                                    <ToggleSwitch
                                        v-if="issuingVerification.can_change"
                                        :model-value="
                                            issuingVerificationForm.requires_mfa_to_issue
                                        "
                                        :disabled="
                                            issuingVerificationForm.processing
                                        "
                                        @change="setIssuingVerification"
                                    >
                                        <template #label
                                            >Pedir a verificação em dois
                                            passos</template
                                        >
                                        <template #description
                                            >Só o dono da empresa muda esta
                                            opção.</template
                                        >
                                    </ToggleSwitch>
                                    <p
                                        v-else
                                        class="text-sm/6 text-[var(--ui-ink-2)]"
                                    >
                                        {{
                                            issuingVerification.required
                                                ? 'Esta empresa pede a verificação em dois passos para emitir. Só o dono a pode dispensar.'
                                                : 'O dono da empresa dispensou a verificação em dois passos para emitir.'
                                        }}
                                    </p>
                                    <FormError
                                        :message="
                                            issuingVerificationForm.errors
                                                .requires_mfa_to_issue
                                        "
                                    />
                                </div>
                            </section>

                            <section class="rounded-2xl surface p-6">
                                <div
                                    class="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div class="flex gap-4">
                                        <span
                                            class="grid size-11 shrink-0 place-items-center rounded-xl bg-zinc-100 dark:bg-white/5"
                                        >
                                            <GoogleMark />
                                        </span>
                                        <div>
                                            <h2
                                                class="font-semibold text-zinc-950 dark:text-white"
                                            >
                                                Conta Google
                                            </h2>
                                            <p
                                                class="mt-1 text-sm/6 text-zinc-500 dark:text-zinc-400"
                                            >
                                                {{
                                                    socialConnections.google
                                                        ? 'Ligada para entrada segura. Não guardamos tokens Google.'
                                                        : 'Não existe uma identidade Google ligada a esta conta.'
                                                }}
                                            </p>
                                        </div>
                                    </div>
                                    <StatusBadge
                                        class="w-fit shrink-0"
                                        :label="
                                            socialConnections.google
                                                ? 'Ligada'
                                                : 'Não ligada'
                                        "
                                        :tone="
                                            socialConnections.google
                                                ? 'success'
                                                : 'neutral'
                                        "
                                    />
                                </div>
                            </section>
                        </template>
                        <template v-else-if="section === 'sessoes'">
                            <section
                                v-if="workSessionPreference.enabled"
                                class="overflow-hidden rounded-2xl surface"
                            >
                                <div
                                    class="flex flex-col items-start gap-3 border-b border-[var(--ui-hairline)] p-4 sm:flex-row sm:justify-between sm:gap-5 sm:p-6"
                                >
                                    <div class="flex gap-4">
                                        <span
                                            class="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-400/15 text-amber-800 dark:text-amber-200"
                                        >
                                            <Timer
                                                class="size-5"
                                                aria-hidden="true"
                                            />
                                        </span>
                                        <div>
                                            <h2
                                                class="font-semibold text-zinc-950 dark:text-white"
                                            >
                                                Sessão de trabalho
                                            </h2>
                                            <p
                                                class="mt-1 max-w-xl text-sm/6 text-zinc-500 dark:text-zinc-400"
                                            >
                                                Cada sessão dura um tempo fixo,
                                                contado pelo servidor. Não é
                                                reiniciada por actualizar a
                                                página nem por continuar a
                                                trabalhar — no fim, avisamos
                                                antes de fechar.
                                            </p>
                                        </div>
                                    </div>
                                    <StatusBadge
                                        class="w-fit shrink-0"
                                        :label="`${workSessionPreference.minutes} min`"
                                        tone="info"
                                    />
                                </div>

                                <div
                                    class="flex flex-col gap-4 p-6 sm:flex-row sm:items-end"
                                >
                                    <FormField
                                        class="w-full sm:max-w-xs"
                                        for="work-session-minutes"
                                        label="Duração"
                                        :error="
                                            workSessionForm.errors
                                                .work_session_minutes
                                        "
                                        ><SelectInput
                                            id="work-session-minutes"
                                            v-model="
                                                workSessionForm.work_session_minutes
                                            "
                                            :options="workSessionOptions"
                                    /></FormField>
                                    <AppButton
                                        variant="ink"
                                        :disabled="workSessionForm.processing"
                                        @click="saveWorkSession"
                                    >
                                        <LoaderCircle
                                            v-if="workSessionForm.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        Guardar
                                    </AppButton>
                                </div>
                                <p
                                    class="px-6 pb-6 text-xs text-zinc-500 dark:text-zinc-400"
                                >
                                    Guardar começa já uma sessão nova com a
                                    duração escolhida.
                                </p>
                            </section>

                            <section
                                class="overflow-hidden rounded-2xl surface"
                            >
                                <div
                                    class="flex flex-col items-start gap-3 border-b border-[var(--ui-hairline)] p-4 sm:flex-row sm:justify-between sm:gap-5 sm:p-6"
                                >
                                    <div class="flex gap-4">
                                        <span
                                            class="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-400/15 text-amber-800 dark:text-amber-200"
                                        >
                                            <MonitorSmartphone
                                                class="size-5"
                                                aria-hidden="true"
                                            />
                                        </span>
                                        <div>
                                            <h2
                                                class="font-semibold text-zinc-950 dark:text-white"
                                            >
                                                Sessões abertas
                                            </h2>
                                            <p
                                                class="mt-1 max-w-xl text-sm/6 text-zinc-500 dark:text-zinc-400"
                                            >
                                                Onde a sua conta está aberta
                                                neste momento. Se não reconhecer
                                                um dispositivo, termine-o e mude
                                                a palavra-passe.
                                            </p>
                                        </div>
                                    </div>
                                    <button
                                        v-if="sessions.length > 1"
                                        type="button"
                                        class="w-fit shrink-0 rounded-xl px-3.5 py-2 text-sm font-semibold text-zinc-700 ring-1 ring-zinc-300 focus-ring transition hover:bg-zinc-50 dark:text-zinc-200 dark:ring-white/15 dark:hover:bg-white/5"
                                        @click="endOtherSessions"
                                    >
                                        Terminar as outras
                                    </button>
                                </div>

                                <ul
                                    class="divide-y divide-zinc-100 dark:divide-white/10"
                                >
                                    <li
                                        v-for="session in sessions"
                                        :key="session.id"
                                        class="flex items-center justify-between gap-4 p-6"
                                    >
                                        <div class="min-w-0">
                                            <p
                                                class="flex flex-wrap items-center gap-2 text-sm font-medium text-zinc-950 dark:text-white"
                                            >
                                                {{ session.browser }} no
                                                {{ session.platform }}
                                                <StatusBadge
                                                    class="w-fit shrink-0"
                                                    v-if="session.is_current"
                                                    label="Este dispositivo"
                                                    tone="success"
                                                />
                                            </p>
                                            <p
                                                class="mt-1 numeric text-xs text-zinc-500 dark:text-zinc-400"
                                            >
                                                {{
                                                    session.ip_address ??
                                                    'Endereço desconhecido'
                                                }}
                                                ·
                                                {{
                                                    formatDateTime(
                                                        session.last_active_at,
                                                    )
                                                }}
                                            </p>
                                        </div>

                                        <button
                                            v-if="!session.is_current"
                                            type="button"
                                            class="icon-button shrink-0 text-zinc-400 focus-ring transition hover:bg-rose-50 hover:text-rose-700 dark:hover:bg-rose-400/10 dark:hover:text-rose-300"
                                            @click="endSession(session)"
                                        >
                                            <span class="sr-only"
                                                >Terminar a sessão em
                                                {{ session.browser }}</span
                                            >
                                            <LogOut
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                        </button>
                                    </li>
                                </ul>

                                <EmptyState
                                    v-if="sessions.length === 0"
                                    size="inline"
                                    :icon="Monitor"
                                    title="Não há registo de sessões para mostrar."
                                />
                            </section>
                        </template>
                        <template v-else
                            ><section
                                class="relative min-w-0 rounded-2xl surface"
                                aria-labelledby="topics-label"
                            >
                                <header
                                    class="flex items-start gap-3 p-4 sm:gap-4 sm:p-6"
                                >
                                    <span
                                        class="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-400/15 text-amber-800 dark:text-amber-200"
                                    >
                                        <Bell
                                            class="size-5"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <div>
                                        <h2
                                            id="topics-label"
                                            class="font-semibold text-[var(--ui-ink)]"
                                        >
                                            Notificações
                                        </h2>
                                        <p
                                            class="mt-1 max-w-xl text-sm/6 text-pretty text-[var(--ui-ink-3)]"
                                        >
                                            Escolha onde quer receber cada
                                            aviso. Receberá sempre alertas de
                                            acesso do apoio à sua conta. As
                                            notificações do telemóvel são
                                            configuradas na aplicação móvel.
                                        </p>
                                    </div>
                                </header>
                                <div
                                    class="sticky top-[calc(var(--app-bar-height)+var(--impersonation-bar,0px))] z-10 hidden grid-cols-[minmax(0,1fr)_8rem_6rem] items-center gap-1 border-y border-[var(--ui-hairline)] bg-[var(--ui-wash)] px-6 py-3 text-center text-[0.8125rem] font-[550] text-[var(--ui-ink-2)] sm:grid"
                                    aria-hidden="true"
                                >
                                    <span class="text-left">Tema</span
                                    ><span>Na aplicação</span
                                    ><span>Por email</span>
                                </div>
                                <ul
                                    class="divide-y divide-[var(--ui-hairline)] max-sm:border-t max-sm:border-[var(--ui-hairline)]"
                                >
                                    <li
                                        v-for="topic in notificationTopics"
                                        :key="topic.value"
                                        class="grid scroll-my-48 items-center gap-x-1 gap-y-1 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_8rem_6rem] sm:px-6 sm:py-3.5"
                                    >
                                        <div class="min-w-0 sm:pe-3">
                                            <p
                                                class="text-sm font-[550] text-[var(--ui-ink)]"
                                            >
                                                {{ topic.label }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                            >
                                                {{ topic.description }}
                                            </p>
                                        </div>
                                        <div class="flex gap-5 sm:contents">
                                            <label
                                                v-for="channel in notificationChannels"
                                                :key="channel.key"
                                                class="flex min-h-11 cursor-pointer items-center justify-center gap-2 rounded-lg text-[0.8125rem] font-medium hover:bg-[var(--ui-wash)]"
                                            >
                                                <input
                                                    v-model="
                                                        notificationForm.topics[
                                                            topic.value
                                                        ][channel.key]
                                                    "
                                                    type="checkbox"
                                                    class="form-checkbox"
                                                    :aria-label="
                                                        topic.label +
                                                        ' ' +
                                                        channel.label.toLowerCase()
                                                    "
                                                    :disabled="
                                                        notificationForm.processing
                                                    "
                                                /><span class="sm:sr-only">{{
                                                    channel.label
                                                }}</span>
                                            </label>
                                        </div>
                                    </li>
                                </ul>
                                <footer
                                    :class="{
                                        sticky: notificationForm.isDirty,
                                    }"
                                    class="bottom-[calc(4rem+env(safe-area-inset-bottom))] z-10 flex flex-wrap items-center justify-end gap-3 rounded-b-2xl border-t border-[var(--ui-hairline)] bg-[var(--surface-raised)] px-4 py-3 sm:px-6 lg:bottom-0"
                                >
                                    <span
                                        v-if="notificationForm.hasErrors"
                                        role="alert"
                                        class="me-auto text-sm text-rose-700 dark:text-rose-300"
                                        >{{
                                            Object.values(
                                                notificationForm.errors,
                                            )[0]
                                        }}</span
                                    >
                                    <span
                                        v-else-if="notificationForm.isDirty"
                                        role="status"
                                        class="me-auto text-[0.8125rem] text-[var(--ui-ink-3)]"
                                        >Alterações por guardar</span
                                    >
                                    <AppButton
                                        variant="ink"
                                        :disabled="
                                            notificationForm.processing ||
                                            !notificationForm.isDirty
                                        "
                                        class="max-sm:w-full"
                                        @click="saveNotificationPreferences"
                                        ><LoaderCircle
                                            v-if="notificationForm.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />Guardar preferências</AppButton
                                    >
                                </footer>
                            </section></template
                        >
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
