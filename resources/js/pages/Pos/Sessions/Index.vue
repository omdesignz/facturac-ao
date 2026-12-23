<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ReceiptText } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatMinor, formatSignedMinor } from '@/lib/pos';
import { currencyLabel, formatDayAndClock, wellSection } from '@/lib/pos-ui';
import { show as posShow } from '@/routes/pos';
import { index as registersIndex } from '@/routes/pos/registers';
import { show as sessionShow } from '@/routes/pos/sessions';
import type { PosPaginationLink } from '@/types/pos';

interface SessionRow {
    public_id: string;
    register_name: string;
    establishment_name: string;
    opened_by_name: string;
    opened_at: string;
    closed_at: string | null;
    status: 'open' | 'closed';
    status_label: string;
    sales_count: number;
    gross_total_minor: number;
    cash_difference_minor: number | null;
}

defineProps<{
    sessions: {
        data: SessionRow[];
        links: PosPaginationLink[];
        total: number;
        from: number | null;
        to: number | null;
    };
    currencyCode: string;
    canManage: boolean;
}>();

/** Laravel's pagination labels arrive as HTML entities (&laquo; Anterior). */
function pageLabel(label: string): string {
    return label
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&nbsp;/g, ' ')
        .trim();
}
</script>

<template>
    <AppLayout>
        <Head title="Turnos" />

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <FlashBanner />

                <PageHeader
                    eyebrow="Vender · Ponto de venda"
                    title="Turnos"
                    description="Cada turno é uma caixa aberta por alguém, do fundo de caixa ao fecho. Abra um para ver as vendas, a gaveta e a diferença contada."
                >
                    <template #actions>
                        <AppButton
                            variant="outline"
                            v-if="canManage"
                            :href="registersIndex.url()"
                        >
                            Caixas
                        </AppButton>
                        <AppButton variant="gold" :href="posShow.url()">
                            Ponto de venda
                        </AppButton>
                    </template>
                </PageHeader>

                <div :class="[wellSection, 'overflow-clip']">
                    <EmptyState
                        v-if="sessions.data.length === 0"
                        bare
                        :icon="ReceiptText"
                        title="Ainda não há turnos"
                        description="Quando abrir uma caixa no ponto de venda, o turno aparece aqui."
                    />

                    <div
                        v-else
                        class="relative overflow-x-auto overscroll-x-contain"
                    >
                        <DataTable
                            ><template #head>
                                <th scope="col" class="text-start">Caixa</th>
                                <th
                                    scope="col"
                                    class="hidden text-start sm:table-cell"
                                >
                                    Operador
                                </th>
                                <th
                                    scope="col"
                                    class="hidden text-start md:table-cell"
                                >
                                    Aberto
                                </th>
                                <th
                                    scope="col"
                                    class="hidden text-start lg:table-cell"
                                >
                                    Fechado
                                </th>
                                <th
                                    scope="col"
                                    class="hidden text-start md:table-cell"
                                >
                                    Estado
                                </th>
                                <th
                                    scope="col"
                                    class="hidden text-end sm:table-cell"
                                >
                                    Vendas
                                </th>
                                <th scope="col" class="text-end">
                                    Total
                                    <span class="font-normal normal-case"
                                        >({{
                                            currencyLabel(currencyCode)
                                        }})</span
                                    >
                                </th>
                                <th
                                    scope="col"
                                    class="hidden text-end lg:table-cell"
                                >
                                    Diferença
                                </th>
                            </template>
                            <tr
                                v-for="row in sessions.data"
                                :key="row.public_id"
                                class="align-top hover:bg-[var(--ui-wash)]"
                            >
                                <td>
                                    <Link
                                        data-nav-row
                                        :href="sessionShow.url(row.public_id)"
                                        class="rounded font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)] underline-offset-4 focus-ring hover:underline"
                                    >
                                        {{ row.register_name }}
                                    </Link>
                                    <p
                                        class="mt-0.5 text-xs [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                                    >
                                        {{ row.establishment_name }}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs [overflow-wrap:anywhere] text-[var(--ui-ink-2)] sm:hidden"
                                    >
                                        {{ row.opened_by_name }}
                                    </p>
                                    <p
                                        class="mt-0.5 numeric text-xs text-[var(--ui-ink-2)] md:hidden"
                                    >
                                        {{ formatDayAndClock(row.opened_at)
                                        }}<template v-if="row.closed_at">
                                            →
                                            {{
                                                formatDayAndClock(row.closed_at)
                                            }}
                                        </template>
                                    </p>
                                    <StatusBadge
                                        class="mt-1.5 md:hidden"
                                        :label="row.status_label"
                                        :tone="
                                            row.status === 'open'
                                                ? 'info'
                                                : 'neutral'
                                        "
                                    />
                                    <p
                                        class="mt-1 numeric text-xs text-[var(--ui-ink-2)] sm:hidden"
                                    >
                                        {{ row.sales_count }}
                                        {{
                                            row.sales_count === 1
                                                ? 'venda'
                                                : 'vendas'
                                        }}
                                        <template
                                            v-if="
                                                row.cash_difference_minor !==
                                                    null &&
                                                row.cash_difference_minor !== 0
                                            "
                                        >
                                            ·
                                            <span
                                                class="font-semibold text-[var(--ui-critical)]"
                                                >{{
                                                    formatSignedMinor(
                                                        row.cash_difference_minor,
                                                    )
                                                }}</span
                                            >
                                        </template>
                                    </p>
                                </td>
                                <td
                                    class="hidden [overflow-wrap:anywhere] text-[var(--ui-ink-2)] sm:table-cell"
                                >
                                    {{ row.opened_by_name }}
                                </td>
                                <td
                                    class="hidden numeric text-[var(--ui-ink-2)] md:table-cell"
                                >
                                    {{ formatDayAndClock(row.opened_at) }}
                                </td>
                                <td
                                    class="hidden numeric text-[var(--ui-ink-2)] lg:table-cell"
                                >
                                    {{ formatDayAndClock(row.closed_at) }}
                                </td>
                                <td class="hidden md:table-cell">
                                    <StatusBadge
                                        :label="row.status_label"
                                        :tone="
                                            row.status === 'open'
                                                ? 'info'
                                                : 'neutral'
                                        "
                                    />
                                </td>
                                <td
                                    class="hidden text-end numeric text-[var(--ui-ink-2)] sm:table-cell"
                                >
                                    {{ row.sales_count }}
                                </td>
                                <td
                                    class="text-end numeric font-semibold whitespace-nowrap text-[var(--ui-ink)]"
                                >
                                    {{ formatMinor(row.gross_total_minor) }}
                                </td>
                                <td
                                    class="hidden text-end numeric whitespace-nowrap lg:table-cell"
                                    :class="
                                        row.cash_difference_minor !== null &&
                                        row.cash_difference_minor !== 0
                                            ? 'font-semibold text-[var(--ui-critical)]'
                                            : 'text-[var(--ui-ink-2)]'
                                    "
                                >
                                    <template
                                        v-if="
                                            row.cash_difference_minor === null
                                        "
                                        >—</template
                                    >
                                    <template v-else>{{
                                        formatSignedMinor(
                                            row.cash_difference_minor,
                                        )
                                    }}</template>
                                </td>
                            </tr>
                        </DataTable>
                    </div>

                    <nav
                        v-if="sessions.data.length > 0"
                        aria-label="Paginação"
                        class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] px-4 py-3"
                    >
                        <p class="text-xs text-[var(--ui-ink-2)]">
                            <span class="numeric"
                                >{{ sessions.from }}–{{ sessions.to }}</span
                            >
                            de
                            <span class="numeric">{{ sessions.total }}</span>
                        </p>
                        <div
                            v-if="sessions.links.length > 3"
                            class="flex flex-wrap gap-1"
                        >
                            <template
                                v-for="link in sessions.links"
                                :key="link.label"
                            >
                                <Link
                                    v-if="link.url"
                                    :href="link.url"
                                    preserve-scroll
                                    :aria-current="
                                        link.active ? 'page' : undefined
                                    "
                                    class="inline-flex h-9 min-w-9 items-center justify-center rounded-lg px-2.5 text-xs font-medium focus-ring transition pointer-coarse:h-11 pointer-coarse:min-w-11"
                                    :class="
                                        link.active
                                            ? 'bg-brand-950 text-white dark:bg-zinc-100 dark:text-brand-950'
                                            : 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)]'
                                    "
                                    >{{ pageLabel(link.label) }}</Link
                                >
                                <span
                                    v-else
                                    aria-disabled="true"
                                    class="inline-flex h-9 min-w-9 items-center justify-center rounded-lg px-2.5 text-xs font-medium text-[var(--ui-ink-3)] pointer-coarse:h-11"
                                    >{{ pageLabel(link.label) }}</span
                                >
                            </template>
                        </div>
                    </nav>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
