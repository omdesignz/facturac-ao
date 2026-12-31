<script setup lang="ts">
import {
    Building2,
    CreditCard,
    ChevronDown,
    Files,
    ReceiptText,
} from '@lucide/vue';
import EmptyState from '@/components/EmptyState.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { billingDate, billingTone } from '@/lib/billing';
import { formatPrice } from '@/lib/packages';
import { currencyLabel } from '@/lib/pos-ui';
import type { SubscriptionCharge } from '@/types/billing';

defineProps<{ charges: SubscriptionCharge[] }>();
</script>
<template>
    <section aria-labelledby="history-heading" class="history">
        <h2 id="history-heading">Histórico de cobranças</h2>
        <EmptyState
            v-if="!charges.length"
            :icon="CreditCard"
            size="inline"
            title="Sem cobranças até agora."
        />
        <template v-else>
            <div class="columns" aria-hidden="true">
                <span>Descrição</span><span>Data do pedido</span
                ><span>Estado</span><span class="text-end">Valor</span>
            </div>
            <details v-for="charge in charges" :key="charge.public_id">
                <summary class="focus-ring">
                    <span class="subject">
                        <component
                            :is="
                                charge.is_establishment
                                    ? Building2
                                    : charge.extra_documents
                                      ? Files
                                      : ReceiptText
                            "
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        {{ charge.plan_name }}
                    </span>
                    <time
                        v-if="charge.created_at"
                        :datetime="charge.created_at"
                        class="date"
                        >{{ billingDate(charge.created_at) }}</time
                    >
                    <span v-else class="date">—</span>
                    <StatusBadge
                        class="state"
                        :label="
                            charge.amount_minor === 0 &&
                            charge.coupon &&
                            charge.status === 'paid'
                                ? 'Grátis'
                                : (charge.payment?.status_label ??
                                  charge.status_label)
                        "
                        :tone="
                            billingTone(charge.payment?.status ?? charge.status)
                        "
                    />
                    <span class="value">{{
                        formatPrice(
                            charge.amount_minor,
                            currencyLabel(charge.currency_code),
                        )
                    }}</span>
                    <ChevronDown class="indicator size-4" aria-hidden="true" />
                </summary>
                <dl>
                    <div
                        v-if="
                            charge.is_establishment &&
                            charge.payment?.establishment_name
                        "
                    >
                        <dt>Estabelecimento</dt>
                        <dd>{{ charge.payment.establishment_name }}</dd>
                    </div>
                    <div
                        v-else-if="
                            charge.establishment_count &&
                            charge.unit_amount_minor &&
                            charge.amount_minor > 0
                        "
                    >
                        <dt>Preço antes de descontos</dt>
                        <dd>
                            {{ charge.establishment_count }} ×
                            {{
                                formatPrice(
                                    charge.unit_amount_minor,
                                    currencyLabel(charge.currency_code),
                                )
                            }}
                        </dd>
                    </div>
                    <div v-if="charge.coupon">
                        <dt>
                            {{
                                charge.amount_minor === 0
                                    ? 'Grátis com código'
                                    : 'Código de desconto'
                            }}
                        </dt>
                        <dd>{{ charge.coupon.code }}</dd>
                    </div>
                    <div
                        v-if="charge.coupon && charge.coupon.discount_minor > 0"
                    >
                        <dt>Desconto</dt>
                        <dd>
                            {{
                                formatPrice(
                                    charge.coupon.discount_minor,
                                    currencyLabel(charge.currency_code),
                                )
                            }}
                        </dd>
                    </div>
                    <div v-if="charge.paid_at">
                        <dt>
                            {{
                                charge.amount_minor === 0
                                    ? 'Activação'
                                    : 'Pagamento'
                            }}
                        </dt>
                        <dd>
                            <time :datetime="charge.paid_at">{{
                                billingDate(charge.paid_at, true)
                            }}</time>
                        </dd>
                    </div>
                    <div v-if="charge.reference">
                        <dt>Entidade</dt>
                        <dd>{{ charge.reference.entity }}</dd>
                    </div>
                    <div v-if="charge.reference">
                        <dt>Referência</dt>
                        <dd>{{ charge.reference.reference }}</dd>
                    </div>
                    <div v-if="charge.payment">
                        <dt>Pagamento WiPay</dt>
                        <dd class="font-mono">
                            {{ charge.payment.public_id }}
                        </dd>
                    </div>
                    <div>
                        <dt>ID da cobrança</dt>
                        <dd class="font-mono">{{ charge.public_id }}</dd>
                    </div>
                </dl>
                <p
                    v-if="charge.payment?.status === 'rejected'"
                    class="pb-4 text-sm"
                >
                    Se houve débito, não volte a pagar. Contacte o apoio com a
                    referência do pagamento WiPay.
                </p>
            </details>
        </template>
    </section>
</template>
<style scoped>
.history {
    font-size: 0.875rem;
    line-height: 1.55;
    color: var(--ui-ink-2);
}
h2 {
    font-size: 1.25rem;
    font-weight: 625;
    color: var(--ui-ink);
    letter-spacing: -0.025em;
    line-height: 1.3;
    margin-block-end: 1rem;
}
.columns,
summary {
    display: grid;
    align-items: center;
    gap: 1rem;
    grid-template-columns:
        minmax(0, 1.8fr) minmax(0, 1fr) minmax(0, 1.2fr)
        minmax(0, 1fr) 1rem;
    padding-block: 1rem;
}
.columns {
    padding-block: 0.5rem;
    font-size: 0.8125rem;
    font-weight: 500;
    border-block-end: 1px solid var(--ui-line);
}
details {
    border-block-end: 1px solid var(--ui-line);
}
summary {
    cursor: pointer;
    list-style: none;
    border-radius: 0.375rem;
}
summary:hover .subject {
    text-decoration: underline;
    text-underline-offset: 0.2em;
}
.subject,
.value {
    font-weight: 550;
    color: var(--ui-ink);
}
.subject {
    display: flex;
    align-items: center;
    gap: 0.75rem;
}
.subject svg {
    color: var(--ui-ink-2);
}
.state {
    justify-self: start;
}
.value {
    text-align: end;
}
.indicator {
    justify-self: end;
}
details[open] .indicator {
    transform: rotate(180deg);
}
dl {
    background: var(--ui-wash);
    border-radius: 0.5rem;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
    gap: 1rem;
    padding: 1rem 1.25rem;
    margin-block-end: 1rem;
    font-size: 0.8125rem;
}
dd {
    color: var(--ui-ink);
    margin-block-start: 0.25rem;
    font-weight: 500;
}
@container billing (max-width:44rem) {
    .columns,
    .subject svg {
        display: none;
    }
    summary {
        grid-template-columns: minmax(0, 1fr) minmax(0, auto) 1rem;
        grid-template-areas: 'subject amount icon' 'date state icon';
        gap: 0.375rem 0.625rem;
    }
    .subject {
        grid-area: subject;
    }
    .date {
        grid-area: date;
        font-size: 0.8125rem;
    }
    .value {
        grid-area: amount;
    }
    .state {
        grid-area: state;
        justify-self: end;
    }
    .indicator {
        grid-area: icon;
    }
}
</style>
