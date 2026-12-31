<script setup lang="ts">
import { Head, Link, router, useHttp } from '@inertiajs/vue3';
import {
    CircleCheck,
    Fingerprint,
    LoaderCircle,
    LockKeyhole,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import DeviceKeyManager from '@/components/DeviceKeyManager.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import SeriesFields from '@/components/SeriesFields.vue';
import SeriesOfficeSelect from '@/components/SeriesOfficeSelect.vue';
import type { SeriesOffice } from '@/components/SeriesOfficeSelect.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TaxpayerKeyGuide from '@/components/TaxpayerKeyGuide.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import type { StorageSettings } from '@/lib/device-key-store';
import { deviceError, saveKey } from '@/lib/device-key-store';
import { KeyInputError, proveTaxpayerKey } from '@/lib/taxpayer-key';
import type { CompanyIdentity, KeyChallenge } from '@/lib/taxpayer-key';
import { onboarding } from '@/routes';
import { challenge, show, store } from '@/routes/agt/taxpayer-keys';
import { index as establishments } from '@/routes/establishments';

interface Registration {
    fingerprint: string | null;
    proved_at: string | null;
    confirmed_at: string | null;
}

const props = defineProps<{
    company: CompanyIdentity & { legal_name: string };
    registration: Registration;
    deviceStorage?: StorageSettings | null;
    canCheckAgt: boolean;
    seriesYears: number[];
    seriesTypes?: { value: string; label: string }[];
    seriesOffices?: SeriesOffice[];
    initialOffice?: string | null;
}>();

const manager = ref<InstanceType<typeof DeviceKeyManager> | null>(null);
const storageMessage = ref('');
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
const site = ref(
    props.initialOffice ??
        props.seriesOffices?.find(
            (office) => office.number && !office.representative_required,
        )?.id ??
        props.seriesOffices?.find((office) => !office.representative_required)
            ?.id ??
        props.seriesOffices?.[0]?.id ??
        '',
);
const selectedSite = computed(() =>
    props.seriesOffices?.find((office) => office.id === site.value),
);
const documentType = ref('FT');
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
            'A AGT não confirmou a consulta. Confira o NIF e a chave privada de produção e tente novamente.';
    } else if ('public_key' in errors || 'proof' in errors) {
        message.value = saved.value.confirmed_at
            ? 'Cole a chave privada da adesão já confirmada. Para alterar a adesão, contacte o apoio.'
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
        storageMessage.value = '';
        const protectedEntry = await manager.value?.prepare(privateText);

        if (current !== attempt) {
            return;
        }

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
            if (protectedEntry && result.confirmed_at && props.deviceStorage) {
                try {
                    await saveKey(
                        props.deviceStorage,
                        protectedEntry,
                        result.fingerprint,
                    );
                    storageMessage.value =
                        'Chave protegida neste navegador. As facturas exigem confirmação individual.';
                } catch (e) {
                    storageMessage.value =
                        'A AGT confirmou a chave, mas a cópia local não foi guardada. ' +
                        deviceError(e);
                }

                if (current !== attempt) {
                    return;
                }
            }

            router.flushAll();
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
        <div class="px-4 pt-6 pb-10 sm:px-6 lg:px-8 lg:pt-7">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Configuração · AGT"
                    title="Chaves do contribuinte"
                    :description="
                        !editing && saved.confirmed_at && seriesYears.length
                            ? 'Chave confirmada. Escolha o ano e reveja o pedido antes de o aprovar. Pedir uma série não emite facturas.'
                            : 'Confirme o NIF com a chave da empresa. A verificação não pede uma série nem emite facturas.'
                    "
                >
                    <template #actions>
                        <AppButton :href="onboarding.url()"
                            >Voltar à configuração</AppButton
                        >
                    </template>
                </PageHeader>
                <div
                    class="grid items-start gap-5"
                    :class="
                        editing
                            ? 'lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]'
                            : 'mx-auto max-w-2xl'
                    "
                >
                    <section
                        v-if="editing"
                        class="min-w-0 rounded-2xl surface p-5 sm:p-6"
                        aria-labelledby="portal-steps"
                    >
                        <h2 id="portal-steps" class="text-base font-semibold">
                            Como obter a chave privada
                        </h2>
                        <TaxpayerKeyGuide
                            class="mt-4"
                            :nif="company.nif"
                            onboarding
                        />
                    </section>
                    <section
                        class="min-w-0 rounded-2xl surface p-5 sm:p-6"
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
                            <p
                                v-if="storageMessage"
                                role="status"
                                class="text-sm/6"
                            >
                                {{ storageMessage }}
                            </p>
                            <DeviceKeyManager
                                v-if="deviceStorage && saved.confirmed_at"
                                :settings="deviceStorage"
                                :nif="company.nif"
                                :fingerprint="saved.fingerprint"
                                @removed="
                                    forget();
                                    storageMessage = '';
                                "
                            />
                            <div
                                v-if="saved.confirmed_at && seriesYears.length"
                                class="space-y-3 rounded-xl border border-[var(--ui-line)] p-4"
                            >
                                <h3 class="font-semibold">
                                    Prepare a primeira série
                                </h3>
                                <p class="text-sm/6">
                                    Para a primeira factura, escolha FT. Cada
                                    tipo de documento tem numeração própria e
                                    cada série só é válida no respectivo ano.
                                </p>
                                <SeriesOfficeSelect
                                    v-if="seriesOffices"
                                    v-model="site"
                                    :offices="seriesOffices"
                                />
                                <p
                                    v-if="selectedSite?.representative_required"
                                    class="text-sm/6 text-[var(--ui-ink-2)]"
                                >
                                    Só um representante seleccionado para este
                                    estabelecimento pode pedir uma série.
                                </p>
                                <template v-else>
                                    <SeriesFields
                                        v-if="
                                            !seriesOffices ||
                                            selectedSite?.number
                                        "
                                        v-model:document-type="documentType"
                                        v-model:year="year"
                                        :types="seriesTypes"
                                        :years="seriesYears"
                                    />
                                    <p
                                        v-if="documentType !== 'FT'"
                                        class="text-sm/6"
                                    >
                                        Este pedido cria uma série para
                                        {{ documentType }}. Cada emissão exige
                                        uma nova aprovação do representante.
                                    </p>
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
                                            >A chave fica disponível nesta
                                            página por 3 minutos.</span
                                        ><AppButton size="sm" @click="forget"
                                            >Terminar utilização
                                            temporária</AppButton
                                        >
                                    </div>
                                    <DeviceApproval
                                        v-if="
                                            !seriesOffices ||
                                            selectedSite?.number
                                        "
                                        :key="site + documentType + year"
                                        purpose="series"
                                        :expected-office="
                                            selectedSite?.number ?? undefined
                                        "
                                        :context="{
                                            company: company.public_id,
                                            ...(site
                                                ? { establishment: site }
                                                : {}),
                                            document_type: documentType,
                                            year,
                                        }"
                                        :device-key="setupKey"
                                        @complete="forget"
                                        @forget="forget"
                                    />
                                </template>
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
                        <div
                            v-else-if="
                                canCheckAgt &&
                                seriesOffices &&
                                !seriesOffices.some((office) => office.number)
                            "
                            class="mt-5 space-y-2 text-sm/6"
                        >
                            <p>
                                Para verificar a chave, indique o número de pelo
                                menos uma agência registada no Portal do
                                Contribuinte.
                            </p>
                            <Link
                                :href="
                                    establishments.url({
                                        query: { editar: site || undefined },
                                    })
                                "
                                class="font-medium text-[var(--ui-ink)] underline underline-offset-2 focus-ring"
                                >Configurar estabelecimento</Link
                            >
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
                                    <strong
                                        >Cole apenas a chave privada desta
                                        empresa.</strong
                                    >
                                    O navegador usa-a para assinar a
                                    verificação. A chave privada não é enviada
                                    ao servidor. Nunca a envie ao apoio.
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
                                                : 'Voltar à adesão anterior'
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
                                        aria-describedby="private-key-help"
                                        placeholder="Cole a chave privada"
                                    />
                                </FormField>

                                <p
                                    id="private-key-help"
                                    class="text-sm/6 text-[var(--ui-ink-2)]"
                                >
                                    {{
                                        reuseKey
                                            ? 'A Facturac verifica a assinatura com a chave pública já registada para esta empresa.'
                                            : 'O navegador obtém automaticamente a chave pública a partir da chave privada. O servidor guarda apenas a chave pública para verificar a assinatura.'
                                    }}
                                </p>
                                <p class="text-sm/6 text-[var(--ui-ink-2)]">
                                    <template v-if="canCheckAgt">
                                        A consulta à AGT confirma o NIF sem
                                        criar uma série.
                                        <template v-if="seriesYears.length"
                                            >Depois da confirmação, tem 3
                                            minutos para pedir a série nesta
                                            página sem voltar a colar a chave
                                            privada.</template
                                        >
                                    </template>
                                    <template v-else
                                        >A consulta à AGT ainda não está
                                        disponível. Pode verificar a assinatura
                                        sem confirmar o NIF.</template
                                    >
                                </p>
                                <DeviceKeyManager
                                    v-if="deviceStorage && canCheckAgt"
                                    ref="manager"
                                    :key="
                                        deviceStorage.company +
                                        deviceStorage.account
                                    "
                                    onboarding
                                    :disabled="busy"
                                    :settings="deviceStorage"
                                    :nif="company.nif"
                                    :fingerprint="saved.fingerprint"
                                    @reset="clearInputs"
                                    @removed="
                                        forget();
                                        storageMessage = '';
                                    "
                                />
                                <label
                                    class="flex cursor-pointer items-start gap-2 text-sm/6"
                                >
                                    <input
                                        v-model="confirmed"
                                        type="checkbox"
                                        class="form-checkbox mt-0.5"
                                        :disabled="busy"
                                    />
                                    <span
                                        >Confirmo que a chave privada pertence
                                        ao NIF
                                        <strong
                                            class="[overflow-wrap:anywhere]"
                                            >{{ company.nif }}</strong
                                        >{{
                                            replaceKey
                                                ? ' e autorizo a substituição da chave pública registada pela correspondente a esta chave privada'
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
                                                  : 'Verificar chave'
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
