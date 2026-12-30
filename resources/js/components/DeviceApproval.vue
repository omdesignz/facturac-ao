<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    CheckCircle2,
    ChevronDown,
    Clock3,
    Eye,
    Fingerprint,
    FlaskConical,
    KeyRound,
    LoaderCircle,
    LockKeyhole,
    ShieldCheck,
    TriangleAlert,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceReviewSummary from '@/components/DeviceReviewSummary.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import TaxpayerKeyGuide from '@/components/TaxpayerKeyGuide.vue';
import type { InboxResult, DetailResult } from '@/lib/agt-inbox';
import { deviceError, savedKey, unlockForReview } from '@/lib/device-key-store';
import type { SavedKey } from '@/lib/device-key-store';
import { announceSeries } from '@/lib/production-series';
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
import type { PosSaleResponse } from '@/types/pos';

interface Result {
    checkout?: string;
    number?: string;
    pos?: PosSaleResponse | null;
    establishment?: string;
    office_name?: string;
    inbox?: InboxResult;
    detail?: DetailResult;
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
    expectedCheckout?: { site: string; total: number; code: string };
    expectedOffice?: string;
    expectedNif?: string;
    expectedReference?: string;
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
    checkout: [number: string, sale: PosSaleResponse | null];
    cancelled: [uncertain: boolean];
    complete: [];
    forget: [];
    inbox: [result: InboxResult];
    detail: [result: DetailResult];
    period: [];
}>();
const title = computed(
    () =>
        ({
            detail: 'Consultar documento',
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
            detail: 'Aprovar consulta',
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
const detailFormat = ref('');
const detailReason = ref<'unavailable' | 'not_found'>();
const detailUnavailable = computed(() => Boolean(detailReason.value));
const keyField = ref<HTMLInputElement | null>(null),
    password = ref<HTMLInputElement | null>(null);
const review = ref<DeviceReview | null>(null),
    result = ref<Result | null>(null);
const begin = useHttp<Record<string, never>, DeviceReview>({});
const finish = useHttp<Record<string, never>, Result>({});
let attempt = 0;
let expiry: number | undefined;
let reviewContext: Record<string, string | number> = {};
function clearFields() {
    if (keyField.value) {
        keyField.value.value = '';
    }

    if (password.value) {
        password.value.value = '';
    }
}
let checkoutSubmitted = false;
function reset() {
    checkoutSubmitted = false;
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
    detailFormat.value = '';
    detailReason.value = undefined;
    passwordNeeded.value = false;
}
function close() {
    if (busy.value) {
        return;
    }

    const complete = result.value;
    const uncertain = checkoutSubmitted;
    reset();

    if (!complete && props.context.checkout) {
        emit('cancelled', uncertain);
    }

    if (complete?.series) {
        router.visit(
            connection.url({
                query: { estabelecimento: complete.establishment },
            }),
            { fresh: true },
        );
    }

    if (complete?.status) {
        router.reload();
    }
}
function onError(errors: Record<string, unknown>) {
    detailReason.value =
        props.purpose === 'detail' &&
        (errors.detail === 'unavailable' ||
            (errors.detail === 'not_found' && reviewContext.listing_token))
            ? errors.detail
            : undefined;
    detailFormat.value =
        props.purpose === 'detail' && typeof errors.format === 'string'
            ? errors.format
            : '';
    passwordNeeded.value = 'password' in errors;
    error.value = passwordNeeded.value
        ? 'Confirme a sua palavra-passe da Facturac.'
        : String(
              errors.passkey_id ??
                  errors.approval ??
                  errors.expected_total_minor ??
                  errors.tv_basis ??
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
            : status === 410 && props.context.checkout
              ? 'O pedido expirou. Consulte o resultado antes de voltar a preparar a operação.'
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
    detailFormat.value = '';
    detailReason.value = undefined;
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
                    data.draft !==
                        (reviewContext.checkout ?? reviewContext.draft) ||
                    data.revision !==
                        (reviewContext.checkout ? 1 : reviewContext.revision) ||
                    (reviewContext.checkout &&
                        (!props.expectedCheckout ||
                            data.checkout?.id !== reviewContext.checkout ||
                            data.establishment !==
                                props.expectedCheckout.site ||
                            data.series !== props.expectedCheckout.code ||
                            data.gross !== props.expectedCheckout.total ||
                            data.checkout?.total !== data.gross)))) ||
            (data.purpose === 'detail' &&
                (data.nif !== props.expectedNif ||
                    data.issuer !== reviewContext.issuer ||
                    data.number !== reviewContext.number ||
                    (data.listing?.documentNo ?? data.number) !==
                        (props.expectedReference ?? reviewContext.number) ||
                    (data.listing?.documentNo !== undefined &&
                        !reviewContext.listing_token) ||
                    data.direction !==
                        (reviewContext.issuer === props.expectedNif
                            ? 'EMITIDAS'
                            : 'RECEBIDAS'))) ||
            (data.purpose === 'inbox' &&
                (data.nif !== props.expectedNif ||
                    data.start !== reviewContext.start ||
                    data.end !== reviewContext.end ||
                    data.page !== reviewContext.page ||
                    data.direction !== reviewContext.direction)) ||
            (data.purpose === 'series' &&
                (data.year !== reviewContext.year ||
                    (reviewContext.establishment !== undefined &&
                        reviewContext.establishment !== data.establishment) ||
                    (props.expectedOffice !== undefined &&
                        data.office !== props.expectedOffice) ||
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
    detailFormat.value = '';
    detailReason.value = undefined;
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
        checkoutSubmitted = Boolean(reviewContext.checkout);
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

        if (props.purpose === 'detail') {
            if (
                !data?.detail ||
                data.detail.direction !== snapshot.direction ||
                data.detail.row.supplier !== snapshot.issuer ||
                ![snapshot.number, snapshot.number?.slice(3)].includes(
                    data.detail.row.number,
                ) ||
                JSON.stringify(reviewContext) !== JSON.stringify(context.value)
            ) {
                throw new Error();
            }

            reset();
            emit('detail', data.detail);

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

        if (reviewContext.checkout) {
            if (
                !data.issued ||
                !data.number ||
                data.checkout !== reviewContext.checkout ||
                JSON.stringify(reviewContext) !== JSON.stringify(context.value)
            ) {
                throw new Error();
            }

            reset();
            router.flushAll();
            emit('checkout', data.number, data.pos ?? null);

            return;
        }

        if (data.series) {
            router.flushAll();

            if (props.purpose === 'series') {
                announceSeries(account.value.company);
            }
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
            window.clearTimeout(expiry);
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
function hideApproval() {
    const pending = visible.value && props.context.checkout && !result.value;
    const uncertain = checkoutSubmitted;
    reset();

    if (pending) {
        emit('cancelled', uncertain);
    }
}
onMounted(() => window.addEventListener('pagehide', hideApproval));
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', hideApproval);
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
            class="mb-4 flex items-start gap-2.5 text-[0.84375rem]/5"
        >
            <input
                v-model="migrating"
                type="checkbox"
                class="form-checkbox mt-0.5 shrink-0 self-start"
                :disabled="visible"
            />
            Já emiti documentos {{ context.document_type ?? 'FT' }} neste
            estabelecimento e nesse ano noutro programa e quero uma série nova
            no Facturac. Os documentos anteriores ficam no programa de origem.
        </label>
        <AppButton
            v-if="!embedded && !seriesBlocked"
            :variant="
                purpose === 'series' ||
                purpose === 'inbox' ||
                purpose === 'detail'
                    ? 'ink'
                    : 'outline'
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
            <template #context>
                <div
                    class="flex flex-wrap items-center gap-x-2 gap-y-1 pe-10 text-[0.8125rem]/5 font-medium text-[var(--ui-ink-2)]"
                >
                    <template v-if="purpose === 'simulation'">
                        <FlaskConical
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        Simulação · Sem valor fiscal
                    </template>
                    <template
                        v-else-if="
                            purpose === 'inbox' ||
                            purpose === 'detail' ||
                            purpose === 'status'
                        "
                    >
                        <Eye class="size-4 shrink-0" aria-hidden="true" />
                        AGT · Produção · Só leitura
                    </template>
                    <template v-else>
                        <ShieldCheck
                            class="size-4 shrink-0 text-[var(--ui-gold-ink)]"
                            aria-hidden="true"
                        />
                        AGT · Produção
                    </template>
                </div>
            </template>
            <div
                class="space-y-4 text-sm/5 text-[var(--ui-ink)]"
                :aria-busy="busy"
            >
                <template v-if="result">
                    <div
                        role="status"
                        class="flex items-start gap-3 rounded-xl bg-[var(--ui-positive-wash)] p-4 text-[var(--ui-positive)]"
                    >
                        <CheckCircle2
                            class="size-5 shrink-0"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 space-y-1 [overflow-wrap:anywhere]">
                            <template v-if="result.simulation">
                                <p class="font-semibold">
                                    Assinatura verificada
                                </p>
                                <p>
                                    Nenhum documento foi emitido ou enviado à
                                    AGT. O próximo número continua a ser
                                    <strong>{{ result.next }}</strong
                                    >.
                                </p>
                            </template>
                            <template v-else-if="result.series">
                                <p class="font-semibold">
                                    Série confirmada pela AGT
                                </p>
                                <p>
                                    A série
                                    <strong>{{ result.series }}</strong>
                                    <span v-if="result.office_name">
                                        de {{ result.office_name }}</span
                                    >
                                    é de {{ result.year }}. O próximo número é
                                    <strong>{{ result.next }}</strong
                                    >.
                                </p>
                            </template>
                            <template v-else-if="result.issued">
                                <p class="font-semibold">Documento emitido</p>
                                <p>
                                    A entrega à AGT prossegue em segundo plano.
                                </p>
                            </template>
                            <template v-else>
                                <p class="font-semibold">Consulta concluída</p>
                                <p>
                                    Consulte o resultado actualizado na lista de
                                    pedidos.
                                </p>
                            </template>
                        </div>
                    </div>
                    <div
                        class="flex flex-wrap items-center justify-end gap-2.5"
                    >
                        <AppButton
                            :variant="
                                result.series && result.live ? 'outline' : 'ink'
                            "
                            @click="close"
                            >Concluir</AppButton
                        >
                        <AppButton
                            v-if="result.series && result.live"
                            variant="ink"
                            :href="
                                createInvoice.url({
                                    query: {
                                        type: result.document_type ?? 'FT',
                                        estabelecimento: result.establishment,
                                    },
                                })
                            "
                        >
                            Preparar {{ result.document_type ?? 'FT' }}
                            <ArrowRight class="size-4" aria-hidden="true" />
                        </AppButton>
                    </div>
                </template>
                <template v-else-if="review">
                    <DeviceReviewSummary :review="review" />
                    <div
                        v-if="deviceKey"
                        class="flex flex-wrap items-center justify-between gap-2.5 border-t border-[var(--ui-line)] pt-4"
                    >
                        <p
                            class="flex items-center gap-2 text-[0.8125rem] font-semibold"
                        >
                            <KeyRound
                                class="size-4 shrink-0 text-[var(--ui-ink-2)]"
                                aria-hidden="true"
                            />
                            Chave temporária para este pedido de série.
                        </p>
                        <AppButton
                            size="sm"
                            :disabled="busy"
                            @click="emit('forget')"
                            >Esquecer chave temporária</AppButton
                        >
                    </div>
                    <div
                        v-else-if="stored"
                        class="flex items-start gap-3 rounded-xl bg-[var(--ui-head)] p-4"
                    >
                        <Fingerprint
                            class="size-5 shrink-0"
                            aria-hidden="true"
                        />
                        <div>
                            <p class="font-semibold">
                                Chave guardada neste dispositivo
                            </p>
                            <p
                                class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                            >
                                Ao aprovar, confirme com Face ID, Touch ID ou o
                                desbloqueio do dispositivo. A confirmação vale
                                só para esta operação.
                            </p>
                        </div>
                    </div>
                    <div
                        v-else
                        class="space-y-1 border-t border-[var(--ui-line)] pt-4"
                    >
                        <label class="block text-[0.8125rem] font-semibold">
                            Chave privada do representante
                            <input
                                ref="keyField"
                                type="password"
                                class="mt-2 form-input w-full font-normal"
                                autocomplete="off"
                                :spellcheck="false"
                                autocapitalize="off"
                                data-1p-ignore
                                data-lpignore="true"
                                maxlength="10000"
                                :disabled="busy"
                                placeholder="Cole a chave do Portal do Contribuinte"
                            />
                        </label>
                        <details class="group text-[0.8125rem]">
                            <summary
                                class="flex min-h-9 w-fit cursor-pointer items-center gap-1.5 rounded font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                            >
                                Onde encontro a chave no Portal?
                                <ChevronDown
                                    class="size-3.5 shrink-0 group-open:rotate-180"
                                    aria-hidden="true"
                                />
                            </summary>
                            <TaxpayerKeyGuide class="mt-2" :nif="review.nif" />
                        </details>
                    </div>
                    <p
                        class="flex items-start gap-2 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                    >
                        <Clock3
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span
                            >A aprovação expira em 3 minutos. A chave privada
                            fica neste dispositivo.
                            <template v-if="!stored && purpose !== 'series'">
                                Pode guardá-la em Ligação à AGT para evitar
                                colá-la em cada aprovação.</template
                            ></span
                        >
                    </p>
                </template>
                <div v-else-if="passwordNeeded">
                    <label class="block text-[0.8125rem] font-semibold">
                        Palavra-passe da Facturac
                        <input
                            ref="password"
                            class="mt-2 form-input w-full font-normal"
                            type="password"
                            autocomplete="current-password"
                            :disabled="busy"
                            @keydown.enter.prevent="start"
                        />
                    </label>
                    <p
                        class="mt-2 flex items-center gap-2 text-[0.8125rem] text-[var(--ui-ink-2)]"
                    >
                        <LockKeyhole
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />Use a palavra-passe com que entra na Facturac.
                    </p>
                </div>
                <div
                    v-else-if="busy"
                    role="status"
                    class="flex items-center gap-2.5 rounded-xl bg-[var(--ui-head)] px-4 py-5 text-[var(--ui-ink-2)]"
                >
                    <LoaderCircle
                        class="size-4 motion-safe:animate-spin"
                        aria-hidden="true"
                    />A preparar os dados para revisão…
                </div>
                <div
                    v-if="error && detailUnavailable"
                    role="status"
                    class="space-y-4"
                >
                    <p class="text-sm/6 text-[var(--ui-ink-2)]">
                        <template v-if="detailReason === 'not_found'"
                            >A factura consta da lista da AGT. A consulta por
                            número não a encontrou (E93).</template
                        >
                        <template v-else
                            >A consulta por número não devolveu as linhas desta
                            factura.</template
                        >
                    </p>
                    <slot name="periodSummary" />
                </div>
                <p
                    v-else-if="error"
                    role="alert"
                    class="flex items-start gap-2.5 rounded-xl bg-[var(--ui-critical-wash)] p-3.5 text-[0.8125rem]/5 [overflow-wrap:anywhere] text-[var(--ui-critical)]"
                >
                    <TriangleAlert
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    {{ error }}
                </p>
                <details
                    v-if="error && detailFormat"
                    class="text-xs/5 text-[var(--ui-ink-2)]"
                >
                    <summary class="cursor-pointer font-medium focus-ring">
                        Formato da resposta AGT
                    </summary>
                    <p class="mt-2 wrap-anywhere">{{ detailFormat }}</p>
                </details>
                <div
                    v-if="detailUnavailable"
                    class="flex flex-wrap justify-end gap-2.5 border-t border-[var(--ui-line)] pt-4"
                >
                    <AppButton :disabled="busy" @click="close"
                        >Fechar</AppButton
                    >
                    <AppButton
                        :disabled="busy"
                        variant="ink"
                        @click="
                            close();
                            emit('period');
                        "
                    >
                        {{
                            context.listing_token
                                ? 'Voltar à lista'
                                : 'Consultar por período'
                        }}
                    </AppButton>
                </div>
                <div
                    v-else-if="!result"
                    class="flex flex-col-reverse gap-2.5 border-t border-[var(--ui-line)] pt-4 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end"
                >
                    <AppButton
                        v-if="stored"
                        class="sm:me-auto"
                        variant="quiet"
                        :disabled="busy"
                        @click="pasteInstead"
                        >Colar chave em alternativa</AppButton
                    >
                    <AppButton :disabled="busy" @click="close"
                        >Cancelar</AppButton
                    >
                    <AppButton
                        variant="ink"
                        class="min-h-11 whitespace-normal"
                        :disabled="busy"
                        @click="review ? confirm() : start()"
                    >
                        <LoaderCircle
                            v-if="busy"
                            class="size-4 motion-safe:animate-spin"
                            aria-hidden="true"
                        />
                        <Fingerprint
                            v-else-if="review"
                            class="size-4"
                            aria-hidden="true"
                        />
                        {{
                            busy
                                ? 'A verificar…'
                                : review
                                  ? action
                                  : 'Continuar'
                        }}
                    </AppButton>
                </div>
            </div>
        </RecordDialog>
    </div>
</template>
