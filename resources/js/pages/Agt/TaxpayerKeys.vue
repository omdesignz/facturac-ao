<script setup lang="ts">
import { Head, useHttp } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    CircleCheck,
    Fingerprint,
    LoaderCircle,
    LockKeyhole,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { KeyInputError, proveTaxpayerKey } from '@/lib/taxpayer-key';
import type { CompanyIdentity, KeyChallenge } from '@/lib/taxpayer-key';
import { onboarding } from '@/routes';
import { challenge, show, store } from '@/routes/agt/taxpayer-keys';

interface Registration {
    fingerprint: string | null;
    proved_at: string | null;
    confirmed_at: string | null;
}

const props = defineProps<{
    company: CompanyIdentity & { legal_name: string };
    registration: Registration;
    canCheckAgt: boolean;
    seriesYears: number[];
}>();

const saved = ref(props.registration);
const editing = ref(
    !props.registration.fingerprint ||
        (props.canCheckAgt && !props.registration.confirmed_at),
);
const replaceKey = ref(false);
const reuseKey = computed(
    () => Boolean(saved.value.fingerprint) && !replaceKey.value,
);
const confirmed = ref(false);
const busy = ref(false);
const message = ref('');
const refresh = ref(false);
const unsupported = ref(false);
const year = ref(props.seriesYears[0]);
const setupKey = shallowRef<CryptoKey | null>(null);
let timer: number | undefined;
function forget() {
    setupKey.value = null;
    window.clearTimeout(timer);
}
const privateField = ref<HTMLInputElement | null>(null);
const begin = useHttp<Record<string, never>, KeyChallenge>({});
const finish = useHttp<Record<string, never>, Registration>({});
let attempt = 0;

const checkedAt = computed(() => {
    const date = saved.value.confirmed_at ?? saved.value.proved_at;

    return date
        ? new Intl.DateTimeFormat('pt-AO', {
              dateStyle: 'short',
              timeStyle: 'short',
              timeZone: 'Africa/Luanda',
          }).format(new Date(date))
        : '';
});

function clearInputs(): void {
    if (privateField.value) {
        privateField.value.value = '';
    }

    confirmed.value = false;
}

function leave(): void {
    forget();
    attempt++;
    begin.cancel();
    finish.cancel();
    clearInputs();
    busy.value = false;
}

onMounted(() => {
    unsupported.value = !window.isSecureContext || !window.crypto?.subtle;
    window.addEventListener('pagehide', leave);
});
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', leave);
    leave();
});

function invalid(errors: Record<string, unknown>): void {
    if ('check_agt' in errors) {
        message.value =
            'A AGT não confirmou a consulta. Confira o NIF e as chaves de produção e tente novamente.';
    } else if ('public_key' in errors || 'proof' in errors) {
        message.value = saved.value.confirmed_at
            ? 'Use a chave já confirmada. Para a substituir, contacte o apoio.'
            : 'A assinatura não foi aceite. Copie a chave privada da empresa indicada.';
    } else {
        refresh.value = true;
        message.value =
            'A empresa ou o pedido de verificação mudou. Actualize a página antes de tentar novamente.';
    }
}

function failed({ status }: { status: number }): boolean {
    refresh.value = status !== 429;
    message.value =
        status === 423
            ? 'Confirme novamente a sua identidade antes de continuar.'
            : status === 429
              ? 'Aguarde um minuto antes de voltar a tentar.'
              : 'Não foi possível concluir a verificação. Actualize a página e confira o acesso à empresa.';

    return false;
}

async function verify(): Promise<void> {
    if (busy.value || !confirmed.value || unsupported.value) {
        return;
    }

    const privateText = privateField.value?.value.trim();
    clearInputs();
    forget();

    if (!privateText) {
        message.value = 'Cole a chave privada da adesão para continuar.';

        return;
    }

    const current = ++attempt;
    busy.value = true;
    message.value = '';
    refresh.value = false;
    const intent = {
        company: props.company.public_id,
        nif: props.company.nif,
        confirmed: true,
        previous: saved.value.fingerprint,
        check_agt: props.canCheckAgt,
    };
    const options = { onError: invalid, onHttpException: failed };

    try {
        const proof = await proveTaxpayerKey(
            props.company,
            null,
            privateText,
            props.canCheckAgt,
            async () => {
                if (current !== attempt) {
                    throw new Error();
                }

                return begin
                    .transform(() => intent)
                    .submit(challenge(), options);
            },
            {
                derivePublic: !reuseKey.value,
                onVerified: (key) => {
                    if (current === attempt && props.seriesYears.length) {
                        setupKey.value = key;
                        timer = window.setTimeout(forget, 180000);
                    }
                },
            },
        );

        if (current !== attempt) {
            return;
        }

        const result = await finish
            .transform(() => ({ ...intent, ...proof }))
            .submit(store(), options);

        if (!result?.fingerprint || !result.proved_at) {
            throw new Error();
        }

        if (current === attempt) {
            saved.value = result;
            replaceKey.value = false;
            editing.value = false;
        }
    } catch (error) {
        forget();

        if (current === attempt && !message.value) {
            message.value =
                error instanceof KeyInputError
                    ? error.message
                    : 'A verificação foi interrompida. Confira a ligação e volte a tentar.';
        }
    } finally {
        begin.response = null;
        finish.response = null;
        finish.transform(() => ({}));

        if (current === attempt) {
            busy.value = false;
        }
    }
}
</script>

<template>
    <AppLayout>
        <Head title="Chaves do contribuinte" />
        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Configuração · AGT"
                    title="Chaves do contribuinte"
                    description="Verifique as chaves de produção da sua empresa. Este passo não emite facturas nem activa a emissão."
                >
                    <template #actions>
                        <AppButton :href="onboarding.url()"
                            >Voltar à configuração</AppButton
                        >
                    </template>
                </PageHeader>
                <div
                    class="grid items-start gap-5 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]"
                >
                    <section
                        class="min-w-0 rounded-xl surface p-5 sm:p-6"
                        aria-labelledby="portal-steps"
                    >
                        <h2 id="portal-steps" class="text-base font-semibold">
                            Como obter as chaves
                        </h2>
                        <ol
                            class="mt-4 list-decimal space-y-4 pl-5 text-sm/6 text-[var(--ui-ink-2)] marker:font-semibold"
                        >
                            <li>
                                Entre no
                                <strong>Portal do Contribuinte</strong> com o
                                NIF do representante e seleccione a empresa com
                                o NIF
                                <strong class="[overflow-wrap:anywhere]">{{
                                    company.nif
                                }}</strong
                                >.
                            </li>
                            <li>
                                Abra
                                <strong
                                    >Serviços gerais → Facturação Electrónica →
                                    Acessar</strong
                                >.
                            </li>
                            <li>
                                <strong>Primeira adesão?</strong> Escolha
                                <strong>Aderir à Facturação Electrónica</strong
                                >, confira o NIF, seleccione
                                <strong>Software</strong> e confirme a adesão no
                                Portal. Se já tem adesão activa por software,
                                passe ao passo seguinte.
                                <details class="mt-2">
                                    <summary
                                        class="cursor-pointer rounded font-medium focus-ring"
                                    >
                                        O Portal pede um endereço de retorno ou
                                        mostra outra modalidade?
                                    </summary>
                                    <p class="mt-2">
                                        Confirme o endereço de retorno (Callback
                                        URL) com o apoio antes de aderir. Se já
                                        emite por outra modalidade, fale com a
                                        AGT antes de a alterar.
                                    </p>
                                </details>
                            </li>
                            <li>
                                Escolha
                                <strong>Consultar → Detalhes da adesão</strong>.
                                Confirme que a adesão está activa na modalidade
                                <strong>Software</strong>.
                            </li>
                            <li>
                                Em <strong>Chaves criptografadas</strong>, use o
                                ícone de copiar. Copie apenas a
                                <strong>Chave Privada</strong>. A Facturac
                                identifica a chave pública neste dispositivo.
                            </li>
                        </ol>
                        <AppButton
                            external
                            target="_blank"
                            rel="noopener noreferrer"
                            href="https://portaldocontribuinte.minfin.gov.ao/"
                            class="mt-5"
                        >
                            Abrir Portal do Contribuinte
                            <ArrowUpRight aria-hidden="true" class="size-4" />
                        </AppButton>
                    </section>
                    <section
                        class="min-w-0 rounded-xl surface p-5 sm:p-6"
                        aria-labelledby="business-name"
                        :aria-busy="busy"
                    >
                        <h2
                            id="business-name"
                            class="text-base font-semibold [overflow-wrap:anywhere]"
                        >
                            {{ company.legal_name }}
                        </h2>
                        <p
                            class="mt-1 text-sm [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                        >
                            NIF {{ company.nif }}
                        </p>
                        <div
                            v-if="saved.fingerprint"
                            class="mt-4 space-y-2 border-t border-[var(--ui-line)] pt-4 text-sm/6"
                            role="status"
                        >
                            <StatusBadge
                                v-if="saved.confirmed_at"
                                label="Confirmada pela AGT"
                                tone="success"
                            />
                            <StatusBadge
                                v-else
                                label="Par de chaves verificado"
                                tone="info"
                            />
                            <p
                                class="flex items-center gap-2 text-xs text-[var(--ui-ink-3)]"
                            >
                                <Fingerprint
                                    class="size-4"
                                    aria-hidden="true"
                                />SHA-256 ·
                                {{ saved.fingerprint.slice(0, 12) }}…{{
                                    saved.fingerprint.slice(-8)
                                }}
                            </p>
                            <p class="text-[var(--ui-ink-2)]">
                                {{ checkedAt }} · Luanda
                            </p>
                            <p v-if="!saved.confirmed_at">
                                A assinatura corresponde à chave pública
                                guardada. A confirmação do NIF pela AGT está
                                pendente.
                            </p>
                            <p v-else>
                                A AGT aceitou a consulta de séries para este
                                NIF.
                            </p>
                        </div>
                        <div v-if="!editing" class="mt-5 space-y-4">
                            <p
                                class="flex gap-2 text-sm/6 text-[var(--ui-ink-2)]"
                            >
                                <CircleCheck
                                    class="mt-1 size-4 shrink-0"
                                    aria-hidden="true"
                                />A chave privada fica consigo. Após a
                                verificação, limpe a área de transferência.
                            </p>
                            <div
                                v-if="saved.confirmed_at && seriesYears.length"
                                class="space-y-3 rounded-xl border border-[var(--ui-line)] p-4"
                            >
                                <h3 class="font-semibold">
                                    Prepare a primeira série de facturas
                                </h3>
                                <p class="text-sm/6">
                                    Escolha o ano em que vai emitir. Cada série
                                    FT só pode ser usada no respectivo ano.
                                </p>
                                <label class="block text-sm font-medium"
                                    >Ano da série
                                    <select
                                        v-model="year"
                                        class="mt-1 form-input w-full"
                                    >
                                        <option
                                            v-for="y in seriesYears"
                                            :key="y"
                                            :value="y"
                                        >
                                            {{ y }}
                                        </option>
                                    </select></label
                                >
                                <p
                                    v-if="seriesYears.length > 1"
                                    class="text-sm text-[var(--ui-ink-2)]"
                                >
                                    {{
                                        year === seriesYears[0]
                                            ? 'Escolheu o ano actual. Esta série só pode ser usada até 31 de Dezembro.'
                                            : 'Pode preparar a série agora e emitir a partir de 1 de Janeiro de ' +
                                              year +
                                              '.'
                                    }}
                                </p>
                                <div
                                    v-if="setupKey"
                                    class="flex flex-wrap items-center justify-between gap-2 text-sm"
                                >
                                    <span
                                        >A chave fica disponível nesta página
                                        por 3 minutos.</span
                                    ><AppButton size="sm" @click="forget"
                                        >Remover chave</AppButton
                                    >
                                </div>
                                <DeviceApproval
                                    :key="year"
                                    purpose="series"
                                    :context="{
                                        company: company.public_id,
                                        year,
                                    }"
                                    :device-key="setupKey"
                                    @complete="forget"
                                    @forget="forget"
                                />
                            </div>
                            <div class="flex flex-wrap gap-3">
                                <AppButton
                                    variant="outline"
                                    :href="onboarding.url()"
                                    >Continuar configuração</AppButton
                                >
                                <AppButton
                                    @click="
                                        forget();
                                        editing = true;
                                    "
                                    >Voltar a verificar</AppButton
                                >
                            </div>
                        </div>
                        <div v-else class="mt-5 space-y-4">
                            <div
                                class="flex gap-3 rounded-lg bg-[var(--ui-well)] p-3 text-sm/6"
                            >
                                <LockKeyhole
                                    class="mt-1 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <p>
                                    A chave privada só é usada neste dispositivo
                                    e é apagada do campo ao verificar. Nunca
                                    envie chaves ou palavras-passe ao apoio.
                                </p>
                            </div>
                            <p
                                v-if="unsupported"
                                role="alert"
                                class="notice notice-critical"
                            >
                                Abra a Facturac por HTTPS num navegador
                                actualizado.
                            </p>
                            <template v-else>
                                <template
                                    v-if="
                                        saved.fingerprint && !saved.confirmed_at
                                    "
                                    ><AppButton
                                        variant="outline"
                                        size="sm"
                                        :disabled="busy"
                                        @click="
                                            clearInputs();
                                            replaceKey = !replaceKey;
                                            message = '';
                                        "
                                        >{{
                                            reuseKey
                                                ? 'Usar outra chave privada'
                                                : 'Usar a chave pública guardada'
                                        }}</AppButton
                                    ></template
                                >

                                <FormField
                                    for="private-key"
                                    label="Chave privada"
                                >
                                    <input
                                        id="private-key"
                                        ref="privateField"
                                        type="password"
                                        autocomplete="off"
                                        autocapitalize="off"
                                        :spellcheck="false"
                                        data-1p-ignore
                                        data-lpignore="true"
                                        class="form-input"
                                        maxlength="10000"
                                        :disabled="busy"
                                        placeholder="Cole a chave privada"
                                    />
                                </FormField>

                                <p class="text-sm/6 text-[var(--ui-ink-2)]">
                                    {{
                                        canCheckAgt
                                            ? 'A Facturac guarda apenas a chave pública. A consulta à AGT confirma o NIF sem criar uma série. Pode reutilizar a chave privada neste dispositivo durante 3 minutos para pedir a série.'
                                            : 'A Facturac vai verificar o par e guardar a chave pública. A consulta à AGT ainda não está disponível.'
                                    }}
                                </p>
                                <label
                                    class="flex cursor-pointer items-start gap-2 text-sm/6"
                                >
                                    <input
                                        v-model="confirmed"
                                        type="checkbox"
                                        class="mt-1 size-4 shrink-0 rounded focus-ring"
                                        :disabled="busy"
                                    />
                                    <span
                                        >Confirmo que a chave pertence ao NIF
                                        <strong
                                            class="[overflow-wrap:anywhere]"
                                            >{{ company.nif }}</strong
                                        >{{
                                            replaceKey
                                                ? ' e autorizo a actualização da chave pública'
                                                : ''
                                        }}.</span
                                    >
                                </label>
                                <p
                                    v-if="message"
                                    class="notice notice-critical"
                                    role="alert"
                                >
                                    {{ message }}
                                </p>
                                <AppButton
                                    v-if="refresh"
                                    external
                                    :href="show.url()"
                                    >Actualizar e confirmar acesso</AppButton
                                >
                                <div v-else class="flex flex-wrap gap-3">
                                    <AppButton
                                        variant="ink"
                                        :disabled="!confirmed || busy"
                                        @click="verify"
                                    >
                                        <LoaderCircle
                                            v-if="busy"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        <ShieldCheck
                                            v-else
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        {{
                                            busy
                                                ? 'A verificar…'
                                                : canCheckAgt
                                                  ? 'Verificar com a AGT'
                                                  : 'Verificar e guardar'
                                        }}
                                    </AppButton>
                                    <AppButton
                                        variant="quiet"
                                        :disabled="busy"
                                        @click="clearInputs"
                                        >Limpar</AppButton
                                    >
                                </div>
                            </template>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
