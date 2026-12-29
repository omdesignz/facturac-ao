<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Fingerprint, LoaderCircle } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import AppButton from '@/components/AppButton.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import TaxpayerKeyGuide from '@/components/TaxpayerKeyGuide.vue';
import type { InboxResult } from '@/lib/agt-inbox';
import { deviceError, savedKey, unlockForReview } from '@/lib/device-key-store';
import type { SavedKey } from '@/lib/device-key-store';
import {
    verifySigningInput,
    signDeviceApproval,
    KeyInputError,
} from '@/lib/taxpayer-key';
import type { DevicePurpose, DeviceReview } from '@/lib/taxpayer-key';
import { show as connection } from '@/routes/agt/connection';
import { challenge, approve } from '@/routes/agt/device';
import { show as billing } from '@/routes/billing';
import { create as createInvoice } from '@/routes/invoices';

interface Result {
    inbox?: InboxResult;
    document_type?: string;
    issued?: boolean;
    live?: boolean;
    redirect?: string;
    simulation?: boolean;
    series?: string;
    year?: number;
    status?: string;
    next?: number;
}
const props = defineProps<{
    purpose: DevicePurpose;
    context: Record<string, string | number>;
    deviceKey?: CryptoKey | null;
    expectedType?: string;
    expectedNif?: string;
    embedded?: boolean;
    allowSavedSeries?: boolean;
}>();
const page = usePage();
const subscriptionDenied = ref(false);
const seriesBlocked = computed(
    () =>
        props.purpose === 'series' &&
        (subscriptionDenied.value ||
            page.props.subscriptionAccess?.features.invoicing === false),
);
const account = computed(() => ({
    account: page.props.auth.user?.id ?? 0,
    company: String(props.context.company),
}));
const stored = shallowRef<SavedKey>();
const migrating = ref(false);
const context = computed(() =>
    props.purpose === 'series' && migrating.value
        ? { ...props.context, migration: 1 }
        : props.context,
);
let manual = false;
let operation: AbortController | undefined;
const emit = defineEmits<{
    complete: [];
    forget: [];
    inbox: [result: InboxResult];
}>();
const title = computed(
    () =>
        ({
            inbox: context.value.page
                ? 'Consultar página ' + (Number(context.value.page) + 1)
                : 'Consultar facturas',
            simulation: 'Simular assinatura',
            series: 'Pedir série ' + (context.value.document_type ?? 'FT'),
            issue: 'Aprovar ' + (props.expectedType ?? 'documento'),
            status: 'Consultar estado na AGT',
        })[props.purpose],
);
const action = computed(
    () =>
        ({
            inbox: 'Aprovar consulta',
            simulation: 'Aprovar simulação',
            series: review.value?.resume
                ? 'Confirmar série existente'
                : 'Aprovar e pedir série',
            issue:
                'Aprovar e emitir ' +
                (review.value?.document_type ?? 'documento'),
            status: 'Aprovar consulta',
        })[props.purpose],
);
const visible = ref(false),
    busy = ref(false),
    passwordNeeded = ref(false),
    error = ref('');
const keyField = ref<HTMLInputElement | null>(null),
    password = ref<HTMLInputElement | null>(null);
const review = ref<DeviceReview | null>(null),
    result = ref<Result | null>(null);
const begin = useHttp<Record<string, never>, DeviceReview>({});
const finish = useHttp<Record<string, never>, Result>({});
let attempt = 0;
let expiry: number | undefined;
let reviewContext: Record<string, string | number> = {};
const amount = (minor: number) =>
    new Intl.NumberFormat('pt-AO', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(minor / 100) + ' Kz';
function clearFields() {
    if (keyField.value) {
        keyField.value.value = '';
    }

    if (password.value) {
        password.value.value = '';
    }
}
function reset() {
    attempt++;
    operation?.abort();
    manual = false;
    stored.value = undefined;
    window.clearTimeout(expiry);
    clearFields();
    visible.value = false;
    begin.cancel();
    finish.cancel();
    busy.value = false;
    review.value = null;
    result.value = null;
    error.value = '';
    passwordNeeded.value = false;
}
function close() {
    if (busy.value) {
        return;
    }

    const complete = result.value;
    reset();

    if (complete?.series) {
        router.visit(connection.url(), { fresh: true });
    }

    if (complete?.status) {
        router.reload();
    }
}
function onError(errors: Record<string, unknown>) {
    passwordNeeded.value = 'password' in errors;
    error.value = passwordNeeded.value
        ? 'Confirme a sua palavra-passe da Facturac.'
        : String(
              errors.passkey_id ??
                  errors.approval ??
                  'Actualize os dados e volte a tentar.',
          );
}
function onHttpException({ status, data }: { status: number; data: string }) {
    if (status === 403 && props.purpose === 'series') {
        try {
            if (JSON.parse(data)?.code === 'SUBSCRIPTION_REQUIRED') {
                reset();
                subscriptionDenied.value = true;

                return false;
            }
        } catch {
            // A non-JSON denial still uses the access message below.
        }
    }

    error.value =
        status === 429
            ? 'Aguarde um minuto antes de voltar a tentar.'
            : status === 403
              ? 'Confirme o acesso à empresa e a autenticação de dois factores.'
              : 'Consulte o estado da operação antes de repetir.';

    return false;
}
function pasteInstead() {
    if (busy.value) {
        return;
    }

    manual = true;
    stored.value = undefined;
    void start();
}
async function start() {
    if (busy.value || seriesBlocked.value) {
        return;
    }

    const current = ++attempt;
    window.clearTimeout(expiry);
    visible.value = true;
    busy.value = true;
    error.value = '';
    review.value = null;
    reviewContext = { ...context.value };
    const pw = password.value?.value;
    clearFields();

    try {
        if (
            (props.purpose !== 'series' || props.allowSavedSeries) &&
            !props.deviceKey &&
            !manual &&
            account.value.account
        ) {
            const entry = await savedKey(account.value).catch(() => undefined);

            if (current !== attempt) {
                return;
            }

            stored.value = entry;
        }

        const data = await begin
            .transform(() => ({
                ...reviewContext,
                ...(stored.value
                    ? { passkey_id: stored.value.credential }
                    : pw
                      ? { password: pw }
                      : {}),
            }))
            .submit(challenge(props.purpose), { onError, onHttpException });

        if (current !== attempt) {
            return;
        }

        if (
            !data ||
            data.purpose !== props.purpose ||
            data.passkey?.credential !== stored.value?.credential ||
            (stored.value &&
                data.passkey?.fingerprint !== stored.value.fingerprint) ||
            ((data.purpose === 'issue' ||
                (data.purpose === 'simulation' && reviewContext.draft)) &&
                (!props.expectedType ||
                    data.document_type !== props.expectedType ||
                    data.draft !== reviewContext.draft ||
                    data.revision !== reviewContext.revision)) ||
            (data.purpose === 'inbox' &&
                (data.nif !== props.expectedNif ||
                    data.start !== reviewContext.start ||
                    data.end !== reviewContext.end ||
                    data.page !== reviewContext.page ||
                    data.direction !== reviewContext.direction)) ||
            (data.purpose === 'series' &&
                (data.year !== reviewContext.year ||
                    (data.document_type ?? 'FT') !==
                        (reviewContext.document_type ?? 'FT') ||
                    Boolean(data.migration) !==
                        Boolean(reviewContext.migration)))
        ) {
            throw new Error();
        }

        review.value = data;
        passwordNeeded.value = false;
        expiry = window.setTimeout(() => {
            operation?.abort();

            if (!busy.value) {
                clearFields();
                review.value = null;
                error.value = 'A aprovação expirou. Volte a rever os dados.';
            }
        }, 180000);
    } catch {
        if (current === attempt && !error.value) {
            error.value =
                'Não foi possível preparar a aprovação. Confirme a ligação.';
        }
    } finally {
        begin.response = null;
        begin.transform(() => ({}));

        if (current === attempt) {
            busy.value = false;
        }
    }
}
async function confirm() {
    const snapshot = review.value;

    if (!snapshot || busy.value) {
        return;
    }

    const source = props.deviceKey ?? keyField.value?.value.trim();
    clearFields();

    if (!source && !stored.value) {
        error.value = 'Cole a chave privada da empresa para aprovar.';

        return;
    }

    const current = attempt;
    busy.value = true;
    error.value = '';
    let submitted = false;

    try {
        verifySigningInput(snapshot);
        operation = new AbortController();
        const unlocked = stored.value
            ? await unlockForReview(
                  account.value,
                  stored.value,
                  snapshot,
                  operation.signal,
              )
            : null;

        if (
            current !== attempt ||
            operation.signal.aborted ||
            JSON.stringify(reviewContext) !== JSON.stringify(context.value)
        ) {
            throw new Error();
        }

        const signed = await signDeviceApproval(
            snapshot,
            unlocked?.signer ?? source!,
        );
        const verification = unlocked
            ? {
                  passkey_id: snapshot.passkey!.credential,
                  assertion: unlocked.assertion,
              }
            : {};

        if (
            current !== attempt ||
            operation.signal.aborted ||
            JSON.stringify(reviewContext) !== JSON.stringify(context.value)
        ) {
            throw new Error();
        }

        submitted = true;
        const data = await finish
            .transform(() => ({
                ...reviewContext,
                ...signed,
                ...verification,
                confirmed: true,
            }))
            .submit(approve(props.purpose), { onError, onHttpException });

        if (current !== attempt) {
            return;
        }

        if (props.purpose === 'inbox') {
            if (
                !data?.inbox ||
                JSON.stringify(reviewContext) !== JSON.stringify(context.value)
            ) {
                throw new Error();
            }

            reset();
            emit('inbox', data.inbox);

            return;
        }

        if (
            !data ||
            !(data.simulation || data.issued || data.series || data.status)
        ) {
            throw new Error();
        }

        window.clearTimeout(expiry);

        if (data.series) {
            router.flushAll();
        }

        result.value = data;
        review.value = null;
        emit('complete');

        if (data.issued && data.redirect) {
            router.visit(data.redirect);
        }
    } catch (e) {
        if (current !== attempt) {
            return;
        }

        if (submitted || operation?.signal.aborted) {
            review.value = null;
        }

        if (!error.value) {
            error.value =
                e instanceof KeyInputError
                    ? e.message
                    : stored.value && !submitted
                      ? deviceError(e)
                      : 'Confirme o estado da operação antes de repetir.';
        }
    } finally {
        finish.response = null;
        finish.transform(() => ({}));

        if (current === attempt) {
            busy.value = false;
        }
    }
}
onMounted(() => window.addEventListener('pagehide', reset));
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', reset);
    reset();
});
defineExpose({ start });
</script>

<template>
    <div>
        <div v-if="seriesBlocked" role="status" class="space-y-3 text-sm/6">
            <p>
                Para pedir a série {{ context.document_type ?? 'FT' }} de
                {{ context.year }}, active um plano com facturação. Pode usar um
                código de dias grátis em «Plano e cobrança».
            </p>
            <AppButton variant="ink" :href="billing.url()"
                >Ver planos e códigos</AppButton
            >
        </div>
        <label
            v-else-if="purpose === 'series'"
            class="mb-3 flex items-start gap-2 text-sm/6"
        >
            <input
                v-model="migrating"
                type="checkbox"
                class="mt-1 size-4 rounded focus-ring"
                :disabled="visible"
            />
            Já emiti documentos {{ context.document_type ?? 'FT' }} nesse ano
            noutro programa e quero uma série nova no Facturac. Os documentos
            anteriores ficam no programa de origem.
        </label>
        <AppButton
            v-if="!embedded && !seriesBlocked"
            :variant="
                purpose === 'series' || purpose === 'inbox' ? 'ink' : 'outline'
            "
            @click="start"
            ><Fingerprint class="size-4" aria-hidden="true" />{{
                purpose === 'series'
                    ? 'Rever pedido de série ' +
                      (context.document_type ?? 'FT') +
                      ' · ' +
                      context.year
                    : title
            }}</AppButton
        >
        <RecordDialog
            :open="visible"
            :title="result ? 'Resultado da aprovação' : title"
            :eyebrow="
                purpose === 'simulation'
                    ? 'Simulação · Sem valor fiscal'
                    : 'AGT · Produção'
            "
            @close="close"
        >
            <div class="mt-4 space-y-4 text-sm/6" :aria-busy="busy">
                <div v-if="result" role="status" class="space-y-4">
                    <CheckCircle2
                        class="size-7 text-emerald-600"
                        aria-hidden="true"
                    />
                    <p v-if="result.simulation">
                        Assinatura verificada. Nenhum documento foi emitido ou
                        enviado à AGT. O próximo número continua a ser
                        {{ result.next }}.
                    </p>
                    <p v-else-if="result.series">
                        A série <strong>{{ result.series }}</strong> foi
                        confirmada pela AGT para {{ result.year }}. A numeração
                        começa em {{ result.next }}.
                    </p>
                    <p v-else-if="result.issued">
                        Documento emitido. A entrega à AGT prossegue em segundo
                        plano.
                    </p>
                    <p v-else>
                        Consulta concluída. Consulte o resultado actualizado na
                        lista de pedidos.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <AppButton
                            v-if="result.series && result.live"
                            variant="ink"
                            :href="
                                createInvoice.url({
                                    query: {
                                        type: result.document_type ?? 'FT',
                                    },
                                })
                            "
                            >Preparar
                            {{ result.document_type ?? 'FT' }}</AppButton
                        ><AppButton @click="close">Concluir</AppButton>
                    </div>
                </div>
                <template v-else-if="review">
                    <div class="rounded-xl bg-[var(--ui-well)] p-4">
                        <p class="font-semibold break-words">
                            {{ review.company }}
                        </p>
                        <p>NIF {{ review.nif }}</p>
                        <template v-if="purpose === 'inbox'">
                            <p class="mt-3 font-semibold">
                                {{
                                    review.direction === 'BOTH'
                                        ? 'Facturas emitidas e recebidas'
                                        : review.direction === 'EMITIDAS'
                                          ? 'Facturas emitidas'
                                          : 'Facturas recebidas'
                                }}
                            </p>
                            <p>
                                {{ review.start }} a {{ review.end }} · Página
                                {{ (review.page ?? 0) + 1 }}
                            </p>
                            <p class="mt-3">
                                Apenas leitura. A consulta não emite, confirma,
                                rejeita nem altera documentos. Os resultados
                                ficam nesta página.
                            </p>
                            <p
                                v-if="review.direction !== 'EMITIDAS'"
                                class="mt-2"
                            >
                                Nas recebidas, a Facturac consulta os NIF dos
                                fornecedores na AGT para mostrar os nomes
                                registados.
                            </p>
                        </template>
                        <template v-else-if="purpose === 'series'">
                            <p class="mt-3 font-semibold">
                                {{ review.document_label ?? 'Factura' }} ·
                                {{ review.document_type ?? 'FT' }} ·
                                {{ review.year }} ·
                                {{ review.office }}
                            </p>
                            <p v-if="review.migration" class="mt-2 font-medium">
                                Mudança de programa. A nova série terá numeração
                                própria. Os documentos anteriores ficam no
                                programa de origem.
                            </p>
                            <p>
                                {{
                                    review.resume
                                        ? 'A AGT já recebeu este pedido. Vamos confirmar o resultado sem pedir outra série.'
                                        : 'Vai consultar as séries, pedir uma série normal à AGT e confirmar a autorização. O pedido não emite documentos.'
                                }}
                            </p>
                        </template>
                        <template v-else-if="purpose === 'status'"
                            ><p class="mt-3 font-semibold">
                                {{ review.number }}
                            </p>
                            <p>
                                Apenas consulta do pedido {{ review.request }}.
                            </p></template
                        >
                        <template v-else>
                            <p class="mt-3 font-semibold">
                                {{ review.document_label }} ·
                                {{ review.office }}
                            </p>
                            <p>{{ review.number }} · {{ review.date }}</p>
                            <p>
                                {{ review.customer }} ·
                                {{ review.customer_nif }} · {{ review.country }}
                            </p>
                            <p v-if="review.payment" class="mt-2">
                                Pagamento · {{ review.payment.method }} ·
                                {{ review.payment.date }}
                            </p>
                            <p v-if="review.reference" class="mt-2 break-words">
                                Original · {{ review.reference }}<br />{{
                                    review.reason
                                }}
                            </p>
                            <ul
                                v-if="review.settlements?.length"
                                class="mt-2 space-y-1"
                            >
                                <li
                                    v-for="row in review.settlements"
                                    :key="row.number"
                                    class="flex flex-wrap justify-between gap-2"
                                >
                                    <span>{{ row.number }}</span
                                    ><span>{{ amount(row.amount) }}</span>
                                </li>
                            </ul>
                            <div
                                class="mt-3 flex flex-wrap justify-between gap-2 border-t border-[var(--ui-line)] pt-3 tabular-nums"
                            >
                                <span v-if="review.net !== undefined"
                                    >Líquido {{ amount(review.net) }}</span
                                >
                                <span>IVA {{ amount(review.tax ?? 0) }}</span
                                ><strong
                                    >Total
                                    {{ amount(review.gross ?? 0) }}</strong
                                >
                            </div>
                        </template>
                    </div>
                    <p v-if="purpose === 'issue'" class="font-medium">
                        Ao aprovar, emite um documento real e autoriza o envio à
                        AGT. Esta acção é definitiva.
                    </p>
                    <p v-if="purpose === 'simulation'">
                        Apenas uma prova de assinatura. Não emite documentos,
                        não reserva número e não contacta a AGT.
                    </p>
                    <div
                        v-if="deviceKey"
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span>Chave temporária para este pedido de série.</span
                        ><AppButton size="sm" @click="emit('forget')"
                            >Esquecer chave temporária</AppButton
                        >
                    </div>
                    <div
                        v-else-if="stored"
                        class="rounded-xl border border-[var(--ui-line)] p-3"
                    >
                        <p class="flex items-center gap-2 font-semibold">
                            <Fingerprint
                                class="size-5"
                                aria-hidden="true"
                            />Chave guardada neste dispositivo
                        </p>
                        <p class="mt-1 text-[var(--ui-ink-2)]">
                            Ao aprovar, confirme com Face ID, Touch ID ou o
                            desbloqueio do dispositivo. A confirmação vale só
                            para esta operação.
                        </p>
                    </div>
                    <label v-else class="block font-medium"
                        >Chave privada do representante
                        <input
                            ref="keyField"
                            type="password"
                            class="mt-2 form-input w-full"
                            autocomplete="off"
                            :spellcheck="false"
                            autocapitalize="off"
                            data-1p-ignore
                            data-lpignore="true"
                            maxlength="10000"
                            :disabled="busy"
                            placeholder="Cole a chave do Portal do Contribuinte"
                    /></label>
                    <details v-if="!deviceKey && !stored" class="text-sm">
                        <summary
                            class="cursor-pointer rounded font-medium focus-ring"
                        >
                            Onde encontro a chave no Portal?
                        </summary>
                        <TaxpayerKeyGuide class="mt-3" :nif="review.nif" />
                    </details>
                    <p class="text-xs text-zinc-600 dark:text-zinc-400">
                        A chave privada fica neste dispositivo. A aprovação
                        expira em 3 minutos.
                        <template v-if="!stored && purpose !== 'series'"
                            >Para evitar colar a chave em cada aprovação, pode
                            guardá-la em Ligação à AGT.</template
                        >
                    </p>
                </template>
                <label v-else-if="passwordNeeded" class="block font-medium"
                    >Palavra-passe da Facturac
                    <input
                        ref="password"
                        class="mt-2 form-input w-full"
                        type="password"
                        autocomplete="current-password"
                        @keydown.enter.prevent="start"
                    />
                </label>
                <p
                    v-if="error"
                    role="alert"
                    class="text-red-700 dark:text-red-300"
                >
                    {{ error }}
                </p>
                <div v-if="!result" class="flex flex-wrap justify-end gap-2">
                    <AppButton
                        v-if="stored"
                        :disabled="busy"
                        @click="pasteInstead"
                        >Colar chave em alternativa</AppButton
                    >
                    <AppButton :disabled="busy" @click="close"
                        >Cancelar</AppButton
                    >
                    <AppButton
                        variant="ink"
                        :disabled="busy"
                        @click="review ? confirm() : start()"
                        ><LoaderCircle
                            v-if="busy"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />{{
                            busy
                                ? 'A verificar…'
                                : review
                                  ? action
                                  : 'Continuar'
                        }}</AppButton
                    >
                </div>
            </div>
        </RecordDialog>
    </div>
</template>
