<script setup lang="ts">
import { FlaskConical, Info, TriangleAlert } from '@lucide/vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import { displayDate } from '@/lib/dates';
import { formatMinor } from '@/lib/pos';
import type { DeviceReview } from '@/lib/taxpayer-key';

defineProps<{ review: DeviceReview }>();

function amount(minor: number): string {
    return formatMinor(minor) + ' Kz';
}

function day(date?: string): string {
    return date && /^\d{4}-\d{2}-\d{2}$/.test(date)
        ? displayDate(date)
        : (date ?? '—');
}

const row = 'flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5';
const label = 'text-[var(--ui-ink-2)]';
const note =
    'flex items-start gap-2.5 text-[0.8125rem]/5 text-[var(--ui-ink-2)]';
</script>

<template>
    <div
        class="space-y-4 text-[0.84375rem]/5 [overflow-wrap:anywhere] text-[var(--ui-ink)]"
    >
        <section
            class="overflow-hidden rounded-xl border border-[var(--ui-hairline)]"
        >
            <div
                class="flex items-center gap-3 border-b border-[var(--ui-line)] bg-[var(--ui-head)] px-4 py-3.5"
            >
                <EntityAvatar :name="review.company" />
                <div class="min-w-0">
                    <p class="text-sm font-semibold">{{ review.company }}</p>
                    <p
                        class="text-[0.8125rem] text-[var(--ui-ink-2)] tabular-nums"
                    >
                        NIF {{ review.nif }}
                    </p>
                </div>
            </div>

            <dl class="space-y-2.5 p-4 tabular-nums">
                <template v-if="review.purpose === 'detail'">
                    <div :class="row">
                        <dt :class="label">
                            Documento
                            {{
                                review.direction === 'EMITIDAS'
                                    ? 'emitido'
                                    : 'recebido'
                            }}
                        </dt>
                        <dd class="font-semibold">{{ review.number }}</dd>
                    </div>
                    <div
                        v-if="
                            review.listing?.documentNo &&
                            review.listing.documentNo !== review.number
                        "
                        :class="row"
                    >
                        <dt :class="label">Referência na AGT</dt>
                        <dd class="font-medium">
                            {{ review.listing.documentNo }}
                        </dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">NIF do emitente</dt>
                        <dd class="font-medium">{{ review.issuer }}</dd>
                    </div>
                </template>
                <template v-else-if="review.purpose === 'inbox'">
                    <div :class="row">
                        <dt :class="label">Facturas</dt>
                        <dd class="font-semibold">
                            {{
                                review.direction === 'BOTH'
                                    ? 'Emitidas e recebidas'
                                    : review.direction === 'EMITIDAS'
                                      ? 'Emitidas'
                                      : 'Recebidas'
                            }}
                        </dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Período</dt>
                        <dd class="font-medium">
                            {{ day(review.start)
                            }}<template v-if="review.end !== review.start">
                                a {{ day(review.end) }}</template
                            >
                        </dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Página</dt>
                        <dd class="font-medium">
                            {{ (review.page ?? 0) + 1 }}
                        </dd>
                    </div>
                </template>

                <template v-else-if="review.purpose === 'series'">
                    <div :class="row">
                        <dt :class="label">Documento</dt>
                        <dd class="font-semibold">
                            {{ review.document_label ?? 'Factura' }} ·
                            {{ review.document_type ?? 'FT' }}
                        </dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Estabelecimento</dt>
                        <dd class="font-medium wrap-anywhere">
                            <span v-if="review.office_name"
                                >{{ review.office_name }} ·
                            </span>
                            {{ review.office }}
                        </dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Ano da série</dt>
                        <dd class="text-sm font-semibold">{{ review.year }}</dd>
                    </div>
                </template>

                <template v-else-if="review.purpose === 'status'">
                    <div :class="row">
                        <dt :class="label">Documento</dt>
                        <dd class="font-semibold">{{ review.number }}</dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Pedido</dt>
                        <dd class="font-medium">{{ review.request }}</dd>
                    </div>
                </template>

                <template v-else>
                    <div :class="row">
                        <dt :class="label">
                            {{ review.document_label }} ·
                            <span v-if="review.office_name"
                                >{{ review.office_name }} ·
                            </span>
                            {{ review.office }}
                        </dt>
                        <dd class="font-semibold">{{ review.number }}</dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Data</dt>
                        <dd class="font-medium">{{ day(review.date) }}</dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">Cliente</dt>
                        <dd class="min-w-0 sm:text-end">
                            <p class="font-medium">{{ review.customer }}</p>
                            <p class="text-xs text-[var(--ui-ink-2)]">
                                NIF {{ review.customer_nif }} ·
                                {{ review.country }}
                            </p>
                        </dd>
                    </div>
                    <template v-if="review.checkout">
                        <div v-if="review.checkout.register" :class="row">
                            <dt :class="label">Caixa</dt>
                            <dd class="font-medium">
                                {{ review.checkout.register }}
                            </dd>
                        </div>
                        <div v-if="review.checkout.basis" :class="row">
                            <dt :class="label">Condição do talão</dt>
                            <dd>{{ review.checkout.basis }}</dd>
                        </div>
                        <div>
                            <dt :class="label">
                                Artigos · {{ review.checkout.lines.length }}
                            </dt>
                            <dd class="mt-1 divide-y divide-[var(--ui-line)]">
                                <div
                                    v-for="(line, index) in review.checkout
                                        .lines"
                                    :key="index"
                                    class="flex items-start justify-between gap-3 py-1.5"
                                >
                                    <span class="min-w-0"
                                        >{{ line.name
                                        }}<span
                                            class="block text-xs text-[var(--ui-ink-3)]"
                                            >{{
                                                (
                                                    line.quantity /
                                                    10 ** line.scale
                                                ).toLocaleString('pt-AO', {
                                                    maximumFractionDigits: 4,
                                                })
                                            }}
                                            {{ line.unit }}</span
                                        ></span
                                    >
                                    <span class="shrink-0">{{
                                        amount(line.gross)
                                    }}</span>
                                </div>
                            </dd>
                        </div>
                        <div v-if="review.checkout.payment" :class="row">
                            <dt :class="label">Pagamento</dt>
                            <dd>{{ review.checkout.payment }}</dd>
                        </div>
                        <template v-if="review.checkout.tendered !== null">
                            <div :class="row">
                                <dt :class="label">Recebido</dt>
                                <dd>{{ amount(review.checkout.tendered) }}</dd>
                            </div>
                            <div :class="row">
                                <dt :class="label">Troco</dt>
                                <dd>
                                    {{
                                        amount(
                                            review.checkout.tendered -
                                                review.checkout.total,
                                        )
                                    }}
                                </dd>
                            </div>
                        </template>
                    </template>
                    <div v-if="review.payment" :class="row">
                        <dt :class="label">Pagamento</dt>
                        <dd class="font-medium">
                            {{ review.payment.method }} ·
                            {{ day(review.payment.date) }}
                        </dd>
                    </div>
                    <div v-if="review.reference" :class="row">
                        <dt :class="label">Original</dt>
                        <dd class="min-w-0 sm:text-end">
                            <p class="font-medium">{{ review.reference }}</p>
                            <p :class="label">{{ review.reason }}</p>
                        </dd>
                    </div>
                    <div v-if="review.settlements?.length">
                        <dt :class="label">Documentos a liquidar</dt>
                        <dd class="mt-1.5 space-y-1">
                            <div
                                v-for="line in review.settlements"
                                :key="line.number"
                                :class="row"
                            >
                                <span>{{ line.number }}</span
                                ><span class="font-medium">{{
                                    amount(line.amount)
                                }}</span>
                            </div>
                        </dd>
                    </div>
                    <div
                        v-if="review.net !== undefined"
                        :class="row"
                        class="border-t border-dashed border-[var(--ui-line-strong)] pt-3"
                    >
                        <dt :class="label">Líquido</dt>
                        <dd>{{ amount(review.net) }}</dd>
                    </div>
                    <div :class="row">
                        <dt :class="label">IVA</dt>
                        <dd>{{ amount(review.tax ?? 0) }}</dd>
                    </div>
                    <div :class="row" class="font-semibold">
                        <dt>Total</dt>
                        <dd class="text-xl/6 tracking-[-0.035em]">
                            {{ amount(review.gross ?? 0) }}
                        </dd>
                    </div>
                </template>
            </dl>
        </section>

        <div
            v-if="review.purpose === 'issue'"
            class="flex items-start gap-2.5 rounded-xl bg-[var(--ui-gold-wash)] p-3.5 text-[var(--ui-gold-ink)]"
        >
            <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <p>
                <strong>A emissão é definitiva.</strong> Ao aprovar, emite um
                documento real e autoriza o envio à AGT.
            </p>
        </div>
        <div v-else-if="review.purpose === 'simulation'" :class="note">
            <FlaskConical class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <p>
                Esta prova de assinatura não emite documentos, não reserva um
                número e não contacta a AGT.
            </p>
        </div>
        <div v-else :class="note">
            <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <p v-if="review.purpose === 'inbox' || review.purpose === 'detail'">
                A consulta não emite, confirma, rejeita nem altera documentos.
                Guardar um resumo ou importar uma despesa é uma escolha
                separada.
                <template v-if="review.direction !== 'EMITIDAS'">
                    Nas recebidas, a Facturac consulta os NIF dos fornecedores
                    na AGT para mostrar os nomes registados.</template
                >
            </p>
            <div v-else-if="review.purpose === 'series'" class="space-y-2">
                <p v-if="review.migration">
                    <strong>Mudança de programa.</strong> A nova série terá
                    numeração própria. Os documentos anteriores ficam no
                    programa de origem.
                </p>
                <p>
                    {{
                        review.resume
                            ? 'A AGT já recebeu este pedido. Vamos confirmar o resultado sem pedir outra série.'
                            : 'A Facturac vai consultar as séries, pedir uma série normal à AGT e confirmar a autorização. O pedido não emite documentos.'
                    }}
                </p>
            </div>
            <p v-else>
                Esta consulta apenas verifica o estado do pedido na AGT.
            </p>
        </div>
    </div>
</template>
