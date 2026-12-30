<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    CircleCheck,
    ArrowUpRight,
    ChevronDown,
    Mail,
    MailCheck,
} from '@lucide/vue';
import { ref, useId } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import { displayMoney } from '@/lib/purchases';
import { show as customerShow } from '@/routes/customers';
import { index as debtsIndex } from '@/routes/debts';

export interface Collections {
    customers: {
        customer_public_id: string | null;
        name: string;
        outstanding_minor: number;
        overdue_minor: number;
        document_count: number;
        oldest_days_past_due: number;
        buckets: Record<string, number>;
        recently_reminded: boolean;
    }[];
    customer_count: number;
    totals: { key: string; label: string; total_minor: number }[];
    outstanding_minor: number;
}

defineProps<{
    collections?: Collections | null;
    currency: string;
    canRemind: boolean;
}>();
const emit = defineEmits<{
    remind: [customer: { public_id: string; name: string }];
}>();
const expanded = ref(false);
const detailsId = useId();
const columns = [
    { title: 'A vencer', keys: ['current'], ink: 'text-[var(--ui-ink-2)]' },
    { title: '1–30 dias', keys: ['d1_30'], ink: 'text-[var(--ui-gold-ink)]' },
    { title: '31–60 dias', keys: ['d31_60'], ink: 'text-[var(--ui-warning)]' },
    {
        title: 'Mais de 60 dias',
        keys: ['d61_90', 'd90_plus'],
        ink: 'text-[var(--ui-critical)]',
    },
];
const amount = new Intl.NumberFormat('pt-AO', {
    maximumFractionDigits: 2,
    useGrouping: 'always',
});
function balance(
    customer: Collections['customers'][number],
    keys: string[],
): string {
    const total = keys.reduce(
        (sum, key) => sum + (customer.buckets[key] ?? 0),
        0,
    );

    return total ? amount.format(total / 100) : '—';
}
</script>

<template>
    <section
        class="@container min-w-0 overflow-clip rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
        aria-label="Extracto de clientes"
    >
        <h2>
            <button
                type="button"
                class="group flex w-full items-center gap-2.5 px-5 py-4 text-start text-[0.9375rem] font-semibold tracking-[-0.02em] focus-ring transition-colors hover:bg-[var(--ui-head)] focus-visible:-outline-offset-2"
                :aria-expanded="expanded"
                :aria-controls="detailsId"
                @click="expanded = !expanded"
            >
                Extracto de clientes
                <span
                    v-if="collections?.customer_count"
                    class="rounded-md bg-[var(--ui-wash)] px-2 py-0.5 text-xs font-medium text-[var(--ui-ink-2)] tabular-nums"
                    >{{
                        collections.customer_count.toLocaleString('pt-AO')
                    }}</span
                >
                <ChevronDown
                    class="ms-auto size-4 shrink-0 text-[var(--ui-ink-2)] group-aria-expanded:rotate-180 motion-safe:transition-transform"
                    aria-hidden="true"
                />
            </button>
        </h2>
        <div :id="detailsId" v-show="expanded">
            <div
                v-if="collections === undefined"
                role="status"
                aria-label="A carregar saldos"
                class="space-y-3 px-5 pb-5 motion-safe:animate-pulse"
            >
                <div
                    v-for="row in 4"
                    :key="row"
                    class="h-10 rounded-lg bg-[var(--ui-head)]"
                />
            </div>
            <EmptyState
                v-else-if="!collections?.customer_count"
                :icon="CircleCheck"
                size="inline"
                title="Nenhum cliente em dívida neste momento."
            />
            <template v-else>
                <div
                    class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-5 pb-3.5 text-[0.8125rem]"
                >
                    <p class="text-[var(--ui-ink-2)]">
                        <span
                            v-if="
                                collections.customers.length <
                                collections.customer_count
                            "
                            >{{ collections.customers.length }} de
                            {{ collections.customer_count }} clientes</span
                        >
                        <span v-else>Quem me deve</span>
                        <span class="@max-[52rem]:hidden">
                            · Valores em
                            {{ currency === 'AOA' ? 'Kz' : currency }}</span
                        >
                    </p>
                    <Link
                        :href="debtsIndex.url()"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                        >Ver tudo<ArrowUpRight
                            class="size-3.5"
                            aria-hidden="true"
                    /></Link>
                </div>
                <table
                    class="w-full table-fixed border-collapse text-start text-[0.8125rem]"
                >
                    <caption class="sr-only">
                        Saldos de clientes em
                        {{
                            currency
                        }}
                    </caption>
                    <thead
                        class="bg-[var(--ui-head)] text-xs font-medium text-[var(--ui-ink-2)]"
                    >
                        <tr
                            class="text-end [&_th]:px-2 [&_th]:py-3 [&_th]:font-medium"
                        >
                            <th
                                scope="col"
                                class="ps-5! text-start @min-[52rem]:w-[25%]"
                            >
                                Cliente<span class="@min-[52rem]:hidden">
                                    e saldo</span
                                >
                            </th>
                            <th
                                v-for="col in columns"
                                :key="col.title"
                                scope="col"
                                class="@max-[52rem]:hidden"
                            >
                                {{ col.title }}
                            </th>
                            <th
                                scope="col"
                                class="w-[16%] @max-[52rem]:hidden"
                                :class="{ 'pe-5!': !canRemind }"
                            >
                                Total
                            </th>
                            <th v-if="canRemind" scope="col" class="w-[4.5rem]">
                                <span class="sr-only">Lembrete</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--ui-line)]">
                        <tr
                            v-for="customer in collections.customers"
                            :key="customer.customer_public_id ?? customer.name"
                            class="text-end hover:bg-[var(--ui-head)]"
                        >
                            <td
                                class="py-3 ps-4 pe-2 text-start @min-[32rem]:ps-5"
                            >
                                <component
                                    :is="
                                        customer.customer_public_id
                                            ? Link
                                            : 'span'
                                    "
                                    :href="
                                        customer.customer_public_id
                                            ? customerShow.url(
                                                  customer.customer_public_id,
                                              )
                                            : undefined
                                    "
                                    class="flex min-w-0 items-center gap-2.5 rounded focus-ring"
                                >
                                    <EntityAvatar
                                        :name="customer.name"
                                        size="sm"
                                    />
                                    <span class="min-w-0 flex-1">
                                        <span
                                            class="block truncate font-semibold"
                                            :title="customer.name"
                                            >{{ customer.name }}</span
                                        >
                                        <span
                                            class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-xs wrap-anywhere tabular-nums @min-[52rem]:hidden"
                                        >
                                            <span class="font-medium">{{
                                                displayMoney(
                                                    customer.outstanding_minor,
                                                    currency,
                                                )
                                            }}</span>
                                            <span
                                                v-if="customer.overdue_minor"
                                                class="text-[var(--ui-critical)]"
                                                >{{
                                                    displayMoney(
                                                        customer.overdue_minor,
                                                        currency,
                                                    )
                                                }}
                                                em atraso</span
                                            >
                                            <span
                                                v-else
                                                class="text-[var(--ui-ink-3)]"
                                                >A vencer</span
                                            >
                                        </span>
                                    </span>
                                </component>
                            </td>
                            <td
                                v-for="col in columns"
                                :key="col.title"
                                class="px-2 py-3 wrap-anywhere tabular-nums @max-[52rem]:hidden"
                                :class="
                                    col.keys.some(
                                        (key) => customer.buckets[key],
                                    )
                                        ? col.ink
                                        : 'text-[var(--ui-ink-3)]'
                                "
                            >
                                {{ balance(customer, col.keys) }}
                            </td>
                            <td
                                class="px-2 py-3 font-semibold wrap-anywhere tabular-nums @max-[52rem]:hidden"
                                :class="{ 'pe-5': !canRemind }"
                            >
                                {{
                                    amount.format(
                                        customer.outstanding_minor / 100,
                                    )
                                }}
                            </td>
                            <td v-if="canRemind" class="py-2 pe-4">
                                <button
                                    v-if="
                                        customer.customer_public_id &&
                                        customer.overdue_minor > 0 &&
                                        !customer.recently_reminded
                                    "
                                    type="button"
                                    class="ms-auto icon-button border border-[var(--ui-hairline)] bg-[var(--surface-raised)] text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
                                    :aria-label="
                                        'Preparar lembrete para ' +
                                        customer.name
                                    "
                                    title="Preparar lembrete"
                                    @click="
                                        emit('remind', {
                                            public_id:
                                                customer.customer_public_id,
                                            name: customer.name,
                                        })
                                    "
                                >
                                    <Mail class="size-4" aria-hidden="true" />
                                </button>
                                <span
                                    v-else-if="customer.recently_reminded"
                                    class="ms-auto inline-flex size-10 items-center justify-center text-[var(--ui-positive)]"
                                    title="Lembrete enviado"
                                >
                                    <MailCheck
                                        aria-hidden="true"
                                        class="size-4"
                                    /><span class="sr-only"
                                        >Lembrete enviado</span
                                    >
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </template>
        </div>
    </section>
</template>
