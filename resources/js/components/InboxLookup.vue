<script setup lang="ts">
import {
    ArrowDownToLine,
    ArrowUpRight,
    ArrowLeft,
    FileSearch,
    QrCode,
    ShieldCheck,
    TriangleAlert,
} from '@lucide/vue';
import { computed, nextTick, ref, shallowRef, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import FormField from '@/components/FormField.vue';
import InboxSave from '@/components/InboxSave.vue';
import InboxScanner from '@/components/InboxScanner.vue';
import InboxVerification from '@/components/InboxVerification.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { correctionReasons } from '@/lib/agt-inbox';
import type { DocumentRow, DetailResult, HistoryState } from '@/lib/agt-inbox';
import { invoiceIdentifier } from '@/lib/agt-qr';
import type { InvoiceIdentifier } from '@/lib/agt-qr';
import { displayDate } from '@/lib/dates';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import { index as expenses } from '@/routes/expenses';

defineProps<{
    company: string;
    companyName: string;
    nif: string;
    outcome?: string;
}>();
const emit = defineEmits<{
    reset: [];
    period: [];
    review: [row: DocumentRow];
    received: [result: DetailResult];
    saved: [row: DocumentRow, state: HistoryState];
}>();
const issuer = ref('');
const number = ref('');
const scanned = ref(false);
const listing = shallowRef<DocumentRow>();
const listingToken = computed(() => listing.value?.listingToken);
const reader = ref<InstanceType<typeof InboxScanner>>();
const approval = ref<InstanceType<typeof DeviceApproval>>();
const heading = ref<HTMLElement | null>(null);
const result = ref<DetailResult>();
const row = computed(() => result.value?.row);
const received = computed(() => result.value?.direction === 'RECEBIDAS');
const identity = computed(() => invoiceIdentifier(issuer.value, number.value));
const reasons = computed(() => correctionReasons(row.value));
const manual = ref(false);
const acceptance = { N: 'Por confirmar', R: 'Rejeitada', V: 'Confirmada' };
function display(amount?: number | null) {
    return amount == null
        ? '—'
        : displayMoney(amount, row.value?.currency ?? 'AOA');
}
function decimals(value: string) {
    const [whole, fraction] = value.split('.');
    const digits = whole.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');

    return fraction ? digits + ',' + fraction : digits;
}
function focus() {
    void nextTick(() => {
        heading.value?.focus({ preventScroll: true });
        heading.value?.scrollIntoView({ block: 'start' });
    });
}
function clear() {
    reader.value?.stop();
    result.value = undefined;
    resetIdentifier();
}
function resetIdentifier() {
    scanned.value = false;
    issuer.value = '';
    number.value = '';
    manual.value = false;
}
function reset() {
    clear();
    emit('reset');
    focus();
}
function found(id: InvoiceIdentifier) {
    issuer.value = id.issuer;
    number.value = id.number;
    scanned.value = true;
    manual.value = false;
}
function receive(data: DetailResult) {
    result.value = data;
    emit('received', data);
    focus();
}
async function open(item: DocumentRow) {
    clear();
    issuer.value = item.supplier;
    number.value = purchaseReference(item);
    listing.value = item.listingToken ? item : undefined;
    await nextTick();
    focus();

    if (identity.value) {
        await approval.value?.start();
    }
}
function review() {
    reader.value?.stop();

    if (!identity.value) {
        manual.value = true;

        return;
    }

    void approval.value?.start();
}
watch(
    [issuer, number],
    () => {
        scanned.value = false;
        listing.value = undefined;
        manual.value = false;
    },
    { flush: 'sync' },
);
defineExpose({ open, clear, reset });
</script>

<template>
    <section class="pt-1 text-[var(--ui-ink)]">
        <template v-if="!row">
            <div class="space-y-5">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h2
                            tabindex="-1"
                            ref="heading"
                            class="scroll-mt-24 font-semibold tracking-[-0.015em]"
                        >
                            Consultar um documento
                        </h2>
                        <p
                            class="mt-1 text-[0.84375rem] wrap-anywhere text-[var(--ui-ink-2)]"
                        >
                            {{ companyName }} · NIF {{ nif }}
                        </p>
                    </div>
                    <span
                        class="inline-flex items-center gap-1.5 text-[0.8125rem] font-medium text-[var(--ui-positive)]"
                        ><ShieldCheck class="size-4" aria-hidden="true" />Só
                        leitura</span
                    >
                </div>
                <div
                    class="grid items-start gap-6 border-y border-[var(--ui-hairline)] py-6 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:gap-9 lg:py-8"
                >
                    <div class="space-y-4">
                        <div class="flex items-center gap-2">
                            <QrCode
                                class="size-[1.125rem]"
                                aria-hidden="true"
                            />
                            <h3 class="text-sm font-semibold">
                                Ler o código QR
                            </h3>
                        </div>
                        <p class="max-w-md text-sm/6 text-[var(--ui-ink-2)]">
                            Use a câmara ou escolha uma imagem da factura. A
                            imagem fica neste dispositivo.
                        </p>
                        <InboxScanner
                            ref="reader"
                            @found="found"
                            @started="resetIdentifier"
                        />
                    </div>
                    <form
                        class="min-w-0 space-y-4 border-t border-[var(--ui-hairline)] pt-6 lg:border-s lg:border-t-0 lg:ps-9 lg:pt-0"
                        @submit.prevent="review"
                    >
                        <h3 class="text-sm font-semibold">
                            {{
                                scanned
                                    ? 'Confira os dados do QR'
                                    : 'Dados do documento'
                            }}
                        </h3>
                        <div
                            class="grid min-w-0 gap-4 sm:grid-cols-2 lg:grid-cols-1 min-[90rem]:grid-cols-2"
                        >
                            <FormField
                                for="detail-issuer"
                                label="NIF do emitente"
                            >
                                <input
                                    id="detail-issuer"
                                    v-model="issuer"
                                    class="form-input uppercase tabular-nums"
                                    autocomplete="off"
                                    spellcheck="false"
                                    maxlength="15"
                                    placeholder="NIF da empresa que emitiu"
                                />
                            </FormField>
                            <FormField
                                for="detail-number"
                                label="Número completo"
                            >
                                <input
                                    id="detail-number"
                                    v-model="number"
                                    class="form-input uppercase tabular-nums"
                                    autocomplete="off"
                                    spellcheck="false"
                                    maxlength="60"
                                    placeholder="FT SERIE/123"
                                />
                            </FormField>
                        </div>
                        <p
                            v-if="manual"
                            role="alert"
                            class="text-[0.8125rem]/5 text-[var(--ui-warning)]"
                        >
                            Confira o NIF e indique o tipo, a série e o número.
                            Exemplo: FT SERIE/123.
                        </p>
                        <p
                            v-else-if="identity"
                            role="status"
                            class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                        >
                            {{ scanned ? 'Código lido. ' : ''
                            }}{{
                                identity.issuer === nif
                                    ? 'O NIF coincide com o da sua empresa.'
                                    : 'Confirme que a factura é para a sua empresa.'
                            }}
                        </p>
                        <p
                            v-else
                            class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                        >
                            Pode preencher à mão. Inclua o tipo antes da série,
                            tal como aparece na factura.
                        </p>
                        <div class="flex flex-wrap items-center gap-2">
                            <AppButton variant="ink" type="submit"
                                ><FileSearch
                                    class="size-4"
                                    aria-hidden="true"
                                />Consultar documento</AppButton
                            >
                            <AppButton
                                v-if="number || issuer"
                                variant="quiet"
                                @click="reset"
                                >Limpar</AppButton
                            >
                        </div>
                    </form>
                </div>
                <p class="max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-2)]">
                    Só consultamos a AGT depois de aprovar no dispositivo. Ler
                    um QR não confirma a validade da factura nem regista uma
                    despesa.
                </p>
            </div>
            <DeviceApproval
                v-if="identity"
                ref="approval"
                :key="company + identity.issuer + identity.number"
                purpose="detail"
                embedded
                :expected-nif="nif"
                :expected-reference="listing?.number"
                :context="{
                    company,
                    ...identity,
                    ...(listingToken ? { listing_token: listingToken } : {}),
                }"
                @detail="receive"
                @period="emit('period')"
            >
                <template #periodSummary>
                    <div
                        v-if="listing && listingToken"
                        class="space-y-3 rounded-xl border border-[var(--ui-hairline)] px-4 py-3.5"
                    >
                        <div>
                            <p class="text-[0.8125rem] text-[var(--ui-ink-2)]">
                                Resumo da consulta por período
                            </p>
                            <p class="mt-1 font-semibold wrap-anywhere">
                                {{ purchaseReference(listing) }}
                            </p>
                            <p
                                class="mt-0.5 text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-2)]"
                            >
                                {{
                                    listing.supplierName ||
                                    'NIF ' + listing.supplier
                                }}
                                · {{ displayDate(listing.date) }}
                            </p>
                        </div>
                        <dl
                            class="space-y-1.5 border-t border-[var(--ui-hairline)] pt-3 tabular-nums"
                        >
                            <div
                                v-for="[label, amount] in [
                                    ['Líquido', listing.net],
                                    ['Impostos', listing.tax],
                                    ['Total', listing.gross],
                                ] as const"
                                :key="label"
                                class="flex flex-wrap items-baseline justify-between gap-x-3"
                                :class="{ 'font-semibold': label === 'Total' }"
                            >
                                <dt>{{ label }}</dt>
                                <dd class="ms-auto">
                                    {{
                                        amount == null
                                            ? '—'
                                            : displayMoney(
                                                  amount,
                                                  listing.currency,
                                              )
                                    }}
                                </dd>
                            </div>
                        </dl>
                    </div>
                    <InboxVerification :row="listing" />
                </template>
            </DeviceApproval>
        </template>
        <template v-else>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[0.8125rem] text-[var(--ui-ink-2)]">
                        {{ received ? 'Recebida' : 'Emitida' }} ·
                        {{ displayDate(row.date) }}
                    </p>
                    <h2
                        ref="heading"
                        tabindex="-1"
                        class="mt-1 scroll-mt-28 text-lg font-semibold tracking-[-0.025em] wrap-anywhere"
                    >
                        {{ purchaseReference(row) }}
                    </h2>
                </div>
                <AppButton size="sm" @click="reset"
                    ><ArrowLeft class="size-4" aria-hidden="true" />Nova
                    consulta</AppButton
                >
            </div>
            <div
                class="mt-4 flex flex-wrap items-center gap-x-6 gap-y-3 border-y border-[var(--ui-hairline)] py-4"
            >
                <div class="min-w-0 flex-1 basis-52">
                    <div class="text-xs text-[var(--ui-ink-3)]">Emitente</div>
                    <p class="mt-1 text-sm font-medium wrap-anywhere">
                        {{
                            received
                                ? row.supplierName || 'NIF ' + row.supplier
                                : companyName
                        }}
                    </p>
                    <p
                        v-if="row.supplierName || !received"
                        class="mt-0.5 text-[0.8125rem] text-[var(--ui-ink-2)]"
                    >
                        NIF {{ row.supplier }}
                    </p>
                </div>
                <div class="min-w-0 flex-1 basis-52">
                    <div class="text-xs text-[var(--ui-ink-3)]">Adquirente</div>
                    <p class="mt-1 text-sm font-medium wrap-anywhere">
                        {{
                            received
                                ? companyName
                                : row.buyerName || row.buyer || 'Não indicado'
                        }}
                    </p>
                    <p
                        v-if="row.buyer && (row.buyerName || received)"
                        class="mt-0.5 text-[0.8125rem] text-[var(--ui-ink-2)]"
                    >
                        NIF {{ row.buyer }}
                    </p>
                </div>
                <div class="space-y-1 text-[0.8125rem]">
                    <StatusBadge
                        :tone="
                            row.status === 'N' && row.validation === 'V'
                                ? 'success'
                                : 'neutral'
                        "
                        :label="
                            row.status === 'A'
                                ? 'Anulado'
                                : row.status === 'C'
                                  ? 'Correcção'
                                  : row.validation === 'V'
                                    ? 'Válida na AGT'
                                    : row.validation === 'P'
                                      ? 'Válida com penalização'
                                      : row.status === 'N'
                                        ? 'Normal'
                                        : 'Estado indisponível'
                        "
                    />
                    <p class="text-[var(--ui-ink-2)]">
                        Adquirente ·
                        {{
                            row.acceptance
                                ? acceptance[row.acceptance]
                                : 'Sem indicação'
                        }}
                    </p>
                </div>
            </div>
            <div
                v-if="
                    reasons.length ||
                    row.expense?.state === 'conflict' ||
                    row.acceptance === 'R'
                "
                class="mt-4 flex items-start gap-2.5 rounded-lg bg-[var(--ui-gold-wash)] p-3.5 text-[0.84375rem]/5 text-[var(--ui-warning)]"
                role="status"
            >
                <TriangleAlert
                    class="mt-0.5 size-4 shrink-0"
                    aria-hidden="true"
                />
                <div class="wrap-anywhere">
                    <p class="font-semibold">
                        {{ reasons.join(' · ') || 'Reveja o documento' }}
                    </p>
                    <p v-if="row.history?.changes.length">
                        Mudou · {{ row.history.changes.join(' · ') }}
                    </p>
                    <p v-if="row.expense?.state === 'conflict'">
                        {{ row.expense.reason }}
                    </p>
                    <p v-if="row.acceptance === 'R'">
                        O adquirente rejeitou o documento.
                    </p>
                </div>
            </div>
            <div
                v-if="row.references?.length || row.payments?.length"
                class="mt-4 space-y-1 text-sm wrap-anywhere"
            >
                <p v-if="row.references?.length">
                    Notas associadas · {{ row.references.join(' · ') }}
                </p>
                <p v-if="row.payments?.length">
                    Recibos associados · {{ row.payments.join(' · ') }}
                </p>
            </div>
            <div class="mt-6">
                <div
                    class="flex justify-between gap-3 border-b border-[var(--ui-hairline)] pb-2.5 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                >
                    <span>Artigos e serviços</span><span>Líquido</span>
                </div>
                <div
                    v-for="(line, index) in row.lines"
                    :key="index"
                    class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-2 border-b border-[var(--ui-hairline)] py-3.5 text-sm wrap-anywhere"
                >
                    <div>
                        <p class="font-semibold">
                            {{
                                line.description ||
                                line.code ||
                                'Linha ' + (index + 1)
                            }}
                        </p>
                        <p
                            class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)] tabular-nums"
                        >
                            <template v-if="line.quantity"
                                >{{ decimals(line.quantity) }}
                                {{ line.unit }}</template
                            >
                            <template v-if="line.price"
                                >{{ line.quantity ? ' × ' : ''
                                }}{{ decimals(line.price) }}
                                {{
                                    row.currency === 'AOA' ? 'Kz' : row.currency
                                }}</template
                            >
                        </p>
                        <p v-if="line.reference" class="text-[0.8125rem]">
                            Referência · {{ line.reference }}
                        </p>
                        <p
                            v-for="(tax, i) in line.taxes"
                            :key="i"
                            class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)]"
                        >
                            {{ tax.type || 'Imposto' }}
                            {{ tax.rate ? decimals(tax.rate) + '%' : tax.code }}
                            {{ tax.exemption
                            }}<template v-if="tax.amount != null">
                                · {{ display(tax.amount) }}</template
                            >
                        </p>
                    </div>
                    <span
                        class="max-w-[8rem] text-end font-medium tabular-nums sm:max-w-48"
                        >{{ display(line.net) }}</span
                    >
                </div>
                <div v-if="!row.lines?.length" class="space-y-3 py-4">
                    <p class="text-[0.84375rem] text-[var(--ui-ink-2)]">
                        A consulta por número não devolveu as linhas deste
                        documento.
                    </p>
                    <InboxVerification :row="row" />
                </div>
                <dl
                    class="ms-auto max-w-xs space-y-2 py-4 text-sm tabular-nums"
                >
                    <div class="flex items-center justify-between gap-3">
                        <dt>Líquido</dt>
                        <dd>{{ display(row.net) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt>Impostos</dt>
                        <dd>{{ display(row.tax) }}</dd>
                    </div>
                    <div
                        class="flex items-center justify-between gap-3 border-t border-[var(--ui-hairline)] pt-2 text-base font-semibold"
                    >
                        <dt>Total</dt>
                        <dd>{{ display(row.gross) }}</dd>
                    </div>
                </dl>
            </div>
            <p
                v-if="outcome"
                role="status"
                class="my-3 text-sm text-[var(--ui-positive)]"
            >
                {{ outcome }}
            </p>
            <p
                v-if="row.expense?.state === 'unavailable'"
                class="my-3 text-[0.8125rem] text-[var(--ui-warning)]"
            >
                {{ row.expense.reason }}
            </p>
            <div
                class="flex flex-wrap items-center gap-3 border-t border-[var(--ui-hairline)] pt-4"
            >
                <AppButton
                    v-if="row.expense?.state === 'ready'"
                    variant="ink"
                    @click="emit('review', row)"
                    ><ArrowDownToLine class="size-4" />Rever despesa</AppButton
                >
                <AppButton
                    v-else-if="
                        row.expense?.state === 'imported' ||
                        row.expense?.state === 'conflict'
                    "
                    :href="expenses.url({ query: { expense: row.expense.id } })"
                    >{{
                        row.expense.state === 'conflict'
                            ? 'Rever despesa'
                            : 'Ver despesa'
                    }}<ArrowUpRight class="size-4"
                /></AppButton>
                <InboxSave
                    v-if="row.history"
                    :company="company"
                    :history="row.history"
                    @saved="emit('saved', row, $event)"
                />
            </div>
            <p class="mt-3 text-[0.8125rem]/5 text-[var(--ui-ink-2)]">
                Guardar mantém apenas o resumo para comparação. A consulta não
                altera documentos nem confirma compras na AGT.
            </p>
        </template>
    </section>
</template>
