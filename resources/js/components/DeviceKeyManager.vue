<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { usePasskeyRegister } from '@laravel/passkeys/vue';
import { Fingerprint, LoaderCircle } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import TaxpayerKeyGuide from '@/components/TaxpayerKeyGuide.vue';
import { confirmAction } from '@/lib/confirm';
import {
    protectKey,
    saveKey,
    forgetKey,
    deviceError,
    platformAvailable,
    savedKey,
} from '@/lib/device-key-store';
import type { StorageSettings, SavedKey } from '@/lib/device-key-store';
import { passkeyMessage } from '@/lib/passkey-message';
import { keyForStorage, KeyInputError } from '@/lib/taxpayer-key';
import { security } from '@/routes/settings';

const props = defineProps<{
    settings: StorageSettings;
    fingerprint?: string | null;
    nif: string;
    onboarding?: boolean;
    disabled?: boolean;
}>();
const emit = defineEmits<{ removed: []; reset: [] }>();
const supported = ref<boolean | null>(null);
const active = ref(false);
const stale = ref(false);
const enrolling = ref(false);
const optIn = ref(false);
const waiting = ref(false);
const entry = ref<HTMLInputElement | null>(null);
const error = ref('');
const notice = ref('');
let operation: AbortController | undefined;
let alive = true;
const { register, isLoading, errorInstance } = usePasskeyRegister({
    onSuccess: () => {
        if (alive) {
            router.reload({ only: ['deviceStorage'] });
        }
    },
});
const busy = computed(() => props.disabled || waiting.value || isLoading.value);

async function refresh() {
    try {
        const current = await savedKey(props.settings);

        if (!alive) {
            return;
        }

        active.value = !!current;
        stale.value =
            !!current &&
            (current.fingerprint !== props.fingerprint ||
                !props.settings.credentials.includes(current.credential));
        supported.value = await platformAvailable();
    } catch {
        supported.value = false;
    }
}
function reset() {
    operation?.abort();
    optIn.value = false;
    enrolling.value = false;

    if (entry.value) {
        entry.value.value = '';
    }
}

function registerHere() {
    if (busy.value) {
        return;
    }

    emit('reset');

    return register('Facturac · Este dispositivo');
}

async function prepare(value: string): Promise<SavedKey | undefined> {
    if (!optIn.value || !supported.value || active.value) {
        return;
    }

    operation?.abort();
    operation = new AbortController();

    try {
        return await protectKey(
            props.settings,
            () => keyForStorage(value),
            operation.signal,
        );
    } catch (e) {
        optIn.value = false;

        throw new KeyInputError(
            e instanceof KeyInputError ? e.message : deviceError(e),
        );
    }
}

async function save() {
    const value = entry.value?.value.trim();

    if (!props.fingerprint || busy.value) {
        return;
    }

    if (!value) {
        error.value = 'Cole a chave privada da empresa para continuar.';
        entry.value?.focus();

        return;
    }

    reset();
    waiting.value = true;
    optIn.value = true;
    error.value = '';
    notice.value = '';
    const fingerprint = props.fingerprint;

    try {
        const record = await prepare(value);

        if (!record || !alive || operation?.signal.aborted) {
            return;
        }

        await saveKey(props.settings, record, fingerprint);
        await refresh();
        notice.value =
            'Chave protegida. Pode testar a aprovação em Simular assinatura.';
    } catch (e) {
        error.value = e instanceof KeyInputError ? e.message : deviceError(e);
        enrolling.value = true;
    } finally {
        optIn.value = false;
        waiting.value = false;
    }
}

async function remove() {
    if (busy.value) {
        return;
    }

    const owner = props.settings;
    const approved = await confirmAction({
        title: 'Remover a chave deste dispositivo?',
        message:
            'Para voltar a aprovar terá de colar a chave do Portal. A adesão à AGT, a série e a passkey da conta mantêm-se.',
        confirmLabel: 'Remover deste dispositivo',
    });

    if (!alive || !approved || owner !== props.settings) {
        return;
    }

    waiting.value = true;
    error.value = '';
    notice.value = '';

    try {
        await forgetKey(owner);
        reset();
        emit('removed');
        await refresh();
        notice.value = 'Cópia local removida.';
    } catch {
        error.value = 'Não foi possível remover a chave. Volte a tentar.';
    } finally {
        waiting.value = false;
    }
}

onMounted(() => {
    window.addEventListener('pagehide', reset);
    void refresh();
});
onBeforeUnmount(() => {
    alive = false;
    window.removeEventListener('pagehide', reset);
    reset();
});
defineExpose({ prepare });
</script>

<template>
    <section
        class="space-y-3 rounded-xl border border-[var(--ui-line)] p-4 text-sm/6"
        aria-label="Chave neste dispositivo"
    >
        <h3 class="flex items-center gap-2 font-semibold">
            <Fingerprint class="size-5 shrink-0" aria-hidden="true" />Aprovar
            com Face ID ou Touch ID
        </h3>
        <p
            v-if="supported === null"
            class="text-[var(--ui-ink-2)]"
            role="status"
        >
            A verificar este dispositivo…
        </p>
        <template v-else-if="active">
            <p v-if="stale || !supported">
                A cópia deste navegador já não está disponível para aprovar.
                Remova-a antes de configurar novamente.
            </p>
            <p v-else>
                Chave guardada e cifrada neste navegador. Cada aprovação requer
                a sua passkey e uma nova confirmação no dispositivo.
            </p>
            <AppButton :disabled="busy" size="sm" @click="remove"
                >Remover deste dispositivo</AppButton
            >
        </template>
        <p v-else-if="!supported">
            Este navegador não permite guardar a chave com segurança. Pode
            continuar a colá-la em cada aprovação.
        </p>
        <template v-else-if="!settings.credentials.length">
            <p>
                Crie primeiro uma passkey para entrar na conta Facturac e
                proteger a chave da empresa. Guardar a chave da AGT é opcional.
            </p>
            <div class="flex flex-wrap gap-2">
                <AppButton :disabled="busy" size="sm" @click="registerHere"
                    ><LoaderCircle
                        v-if="isLoading"
                        class="size-4 animate-spin"
                    />Criar passkey da conta</AppButton
                >
                <AppButton :href="security.url()" size="sm"
                    >Segurança da conta</AppButton
                >
            </div>
            <p v-if="errorInstance" role="alert">
                {{ passkeyMessage(errorInstance, 'register') }}
            </p>
        </template>
        <template v-else>
            <p class="text-[var(--ui-ink-2)]">
                Guarde uma cópia cifrada só neste navegador. Para aprovar, use
                Face ID, Touch ID ou o código do dispositivo. Use apenas um
                dispositivo pessoal. Se limpar os dados do site, terá de voltar
                a colar a chave.
            </p>
            <label v-if="onboarding" class="flex items-start gap-2 font-medium">
                <input
                    v-model="optIn"
                    type="checkbox"
                    class="mt-1 size-4 rounded focus-ring"
                    :disabled="busy"
                />
                Guardar neste dispositivo após confirmação da AGT
            </label>
            <AppButton
                v-else-if="!enrolling"
                variant="ink"
                size="sm"
                :disabled="busy || !fingerprint"
                @click="
                    enrolling = true;
                    error = '';
                    notice = '';
                "
            >
                <LoaderCircle v-if="waiting" class="size-4 animate-spin" />{{
                    waiting ? 'A proteger…' : 'Guardar chave neste dispositivo'
                }}
            </AppButton>
            <div v-else class="space-y-3">
                <details>
                    <summary
                        class="cursor-pointer rounded font-medium focus-ring"
                    >
                        Onde encontro a chave no Portal?
                    </summary>
                    <TaxpayerKeyGuide class="mt-3" :nif="nif" />
                </details>
                <label class="block font-medium"
                    >Chave privada do representante · NIF {{ nif }}
                    <input
                        type="password"
                        ref="entry"
                        autocomplete="off"
                        :spellcheck="false"
                        autocapitalize="off"
                        data-1p-ignore
                        data-lpignore="true"
                        maxlength="10000"
                        :disabled="busy"
                        placeholder="Cole a chave privada"
                        class="mt-2 form-input w-full"
                    />
                </label>
                <p>
                    A chave privada fica no dispositivo. Guardá-la não emite
                    facturas. Limpe a área de transferência depois de colar.
                </p>
                <div class="flex flex-wrap gap-2">
                    <AppButton variant="ink" :disabled="busy" @click="save"
                        >Confirmar e guardar</AppButton
                    >
                    <AppButton
                        :disabled="busy"
                        @click="
                            reset();
                            error = '';
                        "
                        >Cancelar</AppButton
                    >
                </div>
            </div>
            <p v-if="!enrolling" class="text-xs">
                <Link
                    :href="security.url()"
                    class="rounded underline underline-offset-2 focus-ring"
                    >Gerir passkeys da conta</Link
                >
            </p>
        </template>
        <p v-if="error" role="alert" class="text-red-700 dark:text-red-300">
            {{ error }}
        </p>
        <p v-if="notice" role="status" class="text-[var(--ui-ink-2)]">
            {{ notice }}
        </p>
    </section>
</template>
