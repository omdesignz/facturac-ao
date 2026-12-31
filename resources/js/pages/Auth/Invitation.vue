<script setup lang="ts">
import { Form, Head, Link, useHttp, usePage } from '@inertiajs/vue3';
import { ArrowRight, LoaderCircle, ShieldCheck } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormError from '@/components/FormError.vue';
import OneTimeCodeInput from '@/components/OneTimeCodeInput.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { dashboard, logout } from '@/routes';
import { accept } from '@/routes/team';
import {
    confirm,
    enable,
    qrCode,
    recoveryCodes,
    secretKey,
} from '@/routes/two-factor';

const props = defineProps<{
    invitation: { id: string; company: string; expires: string } | null;
    twoFactor: { enabled: boolean; confirmed: boolean };
}>();
const page = usePage();
const qr = useHttp<Record<string, never>, { svg: string }>(qrCode(), {});
const secret = useHttp<Record<string, never>, { secretKey: string }>(
    secretKey(),
    {},
);
const codes = useHttp<Record<string, never>, string[]>(recoveryCodes(), {});
const codeInput = ref<InstanceType<typeof OneTimeCodeInput> | null>(null);
const needsSetup = computed(
    () =>
        props.invitation &&
        props.twoFactor.enabled &&
        !props.twoFactor.confirmed,
);
const manual = ref(false);
const failed = ref(false);
const newlyConfirmed = ref(false);
const showCodes = ref(false);

async function loadDetails(): Promise<void> {
    failed.value = false;

    try {
        if (needsSetup.value) {
            if (manual.value) {
                await secret.submit();
            } else {
                await qr.submit();
            }
        } else if (showCodes.value && props.twoFactor.confirmed) {
            await codes.submit();
        }
    } catch {
        failed.value = true;
    }
}

onMounted(() => void loadDetails());
watch([needsSetup, manual, showCodes], () => void loadDetails());
</script>

<template>
    <AuthLayout
        eyebrow="Convite de administração"
        :title="invitation?.company ?? 'Convite indisponível'"
    >
        <Head title="Convite de administração" />
        <div class="space-y-5 text-sm/6 text-[var(--ui-ink-2)]">
            <template v-if="invitation">
                <p>
                    Como administrador, terá acesso à empresa inteira e poderá
                    escolher os representantes de cada estabelecimento. O acesso
                    começa quando aceitar.
                </p>
                <div v-if="!twoFactor.enabled" class="space-y-3">
                    <p class="font-semibold text-[var(--ui-ink)]">
                        Proteja a sua conta
                    </p>
                    <p>
                        Prepare uma aplicação autenticadora no telemóvel. Vai
                        precisar dela para confirmar o acesso.
                    </p>
                    <Form v-bind="enable.form()" #default="{ processing }">
                        <AppButton
                            type="submit"
                            class="w-full"
                            variant="ink"
                            size="lg"
                            :disabled="processing"
                        >
                            <ShieldCheck class="size-4" aria-hidden="true" />
                            Activar autenticação em dois passos
                        </AppButton>
                    </Form>
                </div>
                <div v-else-if="!twoFactor.confirmed" class="space-y-4">
                    <p>
                        {{
                            manual
                                ? 'Adicione esta chave à aplicação autenticadora. Guarde-a em privado.'
                                : 'Na aplicação autenticadora, adicione uma conta e leia o código QR.'
                        }}
                    </p>
                    <div class="grid place-items-center" aria-live="polite">
                        <LoaderCircle
                            v-if="qr.processing || secret.processing"
                            class="size-5 animate-spin"
                            aria-label="A preparar"
                        />
                        <AppButton v-else-if="failed" @click="loadDetails"
                            >Tentar novamente</AppButton
                        >
                        <code
                            v-else-if="manual"
                            class="rounded-lg bg-[var(--ui-well)] p-3 break-all"
                            >{{ secret.response?.secretKey }}</code
                        >
                        <img
                            v-else-if="qr.response?.svg"
                            class="size-44 rounded-lg bg-white p-2"
                            :src="
                                'data:image/svg+xml;charset=utf-8,' +
                                encodeURIComponent(qr.response.svg)
                            "
                            alt="Código QR de configuração da conta"
                        />
                        <AppButton
                            variant="quiet"
                            size="sm"
                            :disabled="qr.processing || secret.processing"
                            @click="manual = !manual"
                        >
                            {{
                                manual
                                    ? 'Ler o código QR'
                                    : 'Introduzir a chave manualmente'
                            }}
                        </AppButton>
                    </div>
                    <Form
                        v-bind="confirm.form()"
                        @error="codeInput?.clear()"
                        @success="newlyConfirmed = true"
                        class="space-y-4"
                        #default="{ errors, processing, submit }"
                    >
                        <OneTimeCodeInput
                            id="invite-code"
                            ref="codeInput"
                            name="code"
                            label="Código da aplicação"
                            :error="errors.code"
                            error-id="invite-code-error"
                            @complete="processing || submit()"
                        />
                        <FormError
                            id="invite-code-error"
                            :message="errors.code"
                        />
                        <AppButton
                            type="submit"
                            variant="ink"
                            size="lg"
                            class="w-full"
                            :disabled="processing"
                            >Confirmar código</AppButton
                        >
                    </Form>
                </div>
                <template v-else>
                    <div
                        class="flex items-center gap-2 font-medium text-[var(--ui-positive)]"
                    >
                        <ShieldCheck
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />Autenticação em dois passos activa
                    </div>
                    <div v-if="newlyConfirmed" class="space-y-2">
                        <p>
                            Guarde os códigos de recuperação num local seguro
                            para o caso de perder o telemóvel.
                        </p>
                        <AppButton size="sm" @click="showCodes = !showCodes">{{
                            showCodes
                                ? 'Ocultar códigos'
                                : 'Ver códigos de recuperação'
                        }}</AppButton>
                        <template v-if="showCodes">
                            <AppButton v-if="failed" @click="loadDetails"
                                >Tentar novamente</AppButton
                            >
                            <ul
                                v-else
                                class="grid grid-cols-2 gap-1 font-mono text-xs"
                            >
                                <li v-for="code in codes.response" :key="code">
                                    {{ code }}
                                </li>
                            </ul>
                        </template>
                    </div>
                    <Form
                        v-bind="accept.form(invitation.id)"
                        #default="{ errors, processing }"
                        class="space-y-4"
                    >
                        <p>
                            Ao aceitar, passa a trabalhar nesta empresa em todos
                            os dispositivos ligados à conta
                            <strong class="font-medium wrap-anywhere">{{
                                page.props.auth.user?.email
                            }}</strong
                            >.
                        </p>
                        <FormError id="access-error" :message="errors.access" />
                        <AppButton
                            variant="ink"
                            size="lg"
                            type="submit"
                            :disabled="processing"
                            class="w-full"
                            >Aceitar e entrar na empresa
                            <ArrowRight class="size-4" aria-hidden="true"
                        /></AppButton>
                    </Form>
                </template>
                <p class="text-xs text-[var(--ui-ink-3)]">
                    Válido até {{ invitation.expires }} · Luanda
                </p>
            </template>
            <p v-else>
                Este convite expirou, já foi utilizado ou destina-se a outro
                email. Confira a conta com que entrou ou peça um novo convite ao
                proprietário da empresa.
            </p>
        </div>
        <template #footer>
            <div class="flex flex-wrap justify-between gap-3">
                <Link
                    :href="dashboard.url()"
                    class="rounded font-medium focus-ring hover:underline"
                    >{{ invitation ? 'Agora não' : 'Continuar' }}</Link
                >
                <Link
                    :href="logout.url()"
                    method="post"
                    as="button"
                    class="rounded font-medium focus-ring hover:underline"
                    >Sair da conta</Link
                >
            </div>
        </template>
    </AuthLayout>
</template>
