<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import RevenueChange from '@/components/billing/RevenueChange.vue';
import SalesChange from '@/components/billing/SalesChange.vue';
import DataTable from '@/components/DataTable.vue';
import { formatMinor } from '@/lib/packages';
import type { SalesPeriod, SubscriptionSales } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { plan as planSales } from '@/routes/support/revenue';

const props = defineProps<{
    rows: (SubscriptionSales & { name: string })[];
    filters: SalesPeriod;
    planId?: string;
    selected?: string;
}>();

const types = { new: 'Novas subscrições', renewals: 'Renovações' };

function buyersUrl(id: string): string {
    return planSales.url(
        {
            plan: props.planId ?? id,
            period: props.planId && id !== props.planId ? id : undefined,
        },
        { query: props.filters },
    );
}
</script>

<template>
    <DataTable
        :caption="
            planId
                ? 'Compras por periodicidade'
                : 'Compras por plano de subscrição'
        "
        class="@container mx-0!"
        table-class="max-sm:[&_td]:px-2! max-sm:[&_th]:px-2!"
        edge
    >
        <template #head>
            <th scope="col">{{ planId ? 'Periodicidade' : 'Plano' }}</th>
            <th scope="col" class="text-right max-sm:hidden">Compras</th>
            <th
                v-for="(label, key) in types"
                :key="key"
                scope="col"
                class="text-right @max-[46rem]:hidden"
            >
                {{ label }}
            </th>
            <th scope="col" class="text-right">Receita bruta</th>
            <th scope="col" class="text-right">Empresas</th>
        </template>
        <template v-for="row in rows" :key="row.public_id">
            <tr
                :class="{ 'bg-[var(--ui-well)]': selected === row.public_id }"
                class="@max-[46rem]:border-b-0! @max-[46rem]:[&_td]:pb-1!"
            >
                <td>
                    <span
                        class="font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                        >{{ row.name }}</span
                    >
                    <div
                        class="mt-1 flex flex-wrap gap-x-1.5 text-xs text-[var(--ui-ink-2)] sm:hidden"
                    >
                        {{ plural(row.sales_count, 'compra', 'compras') }}
                        <SalesChange
                            v-if="row.comparison"
                            :percent="row.comparison.sales_change_percent"
                            no-previous-sales-label="Antes 0"
                        />
                    </div>
                </td>
                <td class="text-right numeric max-sm:hidden">
                    {{ row.sales_count.toLocaleString('pt-AO') }}
                    <SalesChange
                        v-if="row.comparison"
                        class="block"
                        :percent="row.comparison.sales_change_percent"
                        no-previous-sales-label="Antes 0"
                    />
                </td>
                <td
                    v-for="(_, key) in types"
                    :key="key"
                    class="text-right numeric [overflow-wrap:anywhere] @max-[46rem]:hidden"
                >
                    {{ formatMinor(row.breakdown[key].revenue_minor) }} Kz
                    <span class="block text-xs text-[var(--ui-ink-2)]">
                        {{
                            plural(
                                row.breakdown[key].sales_count,
                                'compra',
                                'compras',
                            )
                        }}
                    </span>
                    <RevenueChange
                        v-if="row.breakdown.comparison"
                        class="mt-0.5 justify-end"
                        :comparison="row.breakdown.comparison[key]"
                    />
                </td>
                <td class="text-right numeric">
                    <span class="font-semibold text-[var(--ui-ink)]"
                        >{{ formatMinor(row.revenue_minor) }} Kz</span
                    >
                    <SalesChange
                        v-if="row.comparison"
                        class="block"
                        :percent="row.comparison.revenue_change_percent"
                        no-previous-sales-label="Antes 0 Kz"
                    />
                </td>
                <td class="text-right">
                    <Link
                        :href="buyersUrl(row.public_id)"
                        :preserve-scroll="!!planId"
                        :aria-label="
                            'Ver empresas de ' +
                            row.name +
                            ' · ' +
                            plural(row.companies_count, 'empresa', 'empresas')
                        "
                        :aria-current="
                            selected === row.public_id ? 'page' : undefined
                        "
                        class="inline-flex min-h-9 min-w-11 items-center justify-end gap-1 rounded px-1.5 numeric font-medium text-[var(--ui-ink)] focus-ring hover:bg-[var(--ui-well)] aria-[current=page]:underline pointer-coarse:min-h-11"
                    >
                        {{ row.companies_count.toLocaleString('pt-AO') }}
                        <ChevronRight
                            class="size-4 text-[var(--ui-ink-2)]"
                            aria-hidden="true"
                        />
                    </Link>
                </td>
            </tr>
            <tr
                class="@min-[46rem]:hidden"
                :class="{ 'bg-[var(--ui-well)]': selected === row.public_id }"
            >
                <td colspan="4" class="pt-1!">
                    <dl class="grid grid-cols-2 gap-3 text-xs">
                        <div v-for="(label, key) in types" :key="key">
                            <dt class="text-[var(--ui-ink-2)]">{{ label }}</dt>
                            <dd
                                class="mt-0.5 numeric [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                            >
                                {{
                                    formatMinor(
                                        row.breakdown[key].revenue_minor,
                                    )
                                }}
                                Kz
                                <span
                                    class="block text-[var(--ui-ink-2)] @min-[22rem]:inline-block"
                                >
                                    <span class="@max-[22rem]:hidden">·</span>
                                    {{
                                        plural(
                                            row.breakdown[key].sales_count,
                                            'compra',
                                            'compras',
                                        )
                                    }}
                                </span>
                                <RevenueChange
                                    v-if="row.breakdown.comparison"
                                    class="mt-0.5"
                                    :comparison="row.breakdown.comparison[key]"
                                />
                            </dd>
                        </div>
                    </dl>
                </td>
            </tr>
        </template>
    </DataTable>
</template>
