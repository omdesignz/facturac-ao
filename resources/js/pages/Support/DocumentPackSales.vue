<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Building2 } from '@lucide/vue';
import SalesBuyers from '@/components/billing/SalesBuyers.vue';
import SalesChart from '@/components/billing/SalesChart.vue';
import SalesComparisonPanel from '@/components/billing/SalesComparisonPanel.vue';
import SalesFilters from '@/components/billing/SalesFilters.vue';
import EmptyState from '@/components/EmptyState.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatMinor } from '@/lib/packages';
import type {
    PackComparison,
    SalesCompanies,
    SalesPeriod,
    SalesTrend,
    StaffDocumentPack,
} from '@/lib/packages';
import { plural } from '@/lib/plural';
import { exportSales, index, sales } from '@/routes/support/document-packs';

const props = defineProps<{
    pack: StaffDocumentPack;
    filters: SalesPeriod;
    recentPeriod: SalesPeriod;
    comparison: PackComparison | null;
    trend: SalesTrend | null;
    companies: SalesCompanies;
}>();

function pageUrl(page: number, search = props.companies.search): string {
    return sales.url(props.pack.public_id, {
        query: { ...props.filters, empresa: search || undefined, page },
    });
}
</script>

<template>
    <AppLayout>
        <Head title="Vendas do pacote" />
        <div class="mx-auto max-w-[90rem] px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="space-y-5">
                <Link
                    :href="index.url({ query: filters })"
                    class="inline-flex items-center gap-1.5 rounded text-sm font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    Documentos extra
                </Link>
                <SalesFilters
                    title="Vendas do pacote"
                    :description="
                        plural(pack.quantity, 'documento', 'documentos') +
                        ' · ' +
                        formatMinor(pack.amount_minor) +
                        ' Kz por pacote'
                    "
                    :filters="filters"
                    :base-url="sales.url(pack.public_id)"
                    :recent-url="
                        sales.url(pack.public_id, { query: recentPeriod })
                    "
                    :export-url="
                        exportSales.url(pack.public_id, { query: filters })
                    "
                >
                    <template #meta>
                        <StatusBadge
                            :label="pack.is_active ? 'Activo' : 'Inactivo'"
                            :tone="pack.is_active ? 'success' : 'neutral'"
                        />
                    </template>
                </SalesFilters>
                <SalesChart
                    v-if="trend"
                    :total="pack"
                    :trend="trend"
                    :comparison="comparison"
                    :buyers="pack.companies_count"
                    :documents="pack.documents_count"
                />
                <SalesComparisonPanel
                    v-else
                    :total="pack"
                    :comparison="comparison"
                    :buyers="pack.companies_count"
                    :documents="pack.documents_count"
                />
                <EmptyState
                    v-if="!pack.sales_count && (filters.from || filters.to)"
                    :icon="Building2"
                    title="Sem vendas neste período."
                    description="Altere as datas ou limpe o filtro para ver todo o histórico deste pacote."
                />
                <EmptyState
                    v-else-if="!pack.sales_count"
                    :icon="Building2"
                    title="Este pacote ainda não tem vendas."
                    description="As empresas aparecerão aqui após a confirmação do pagamento."
                />
                <SalesBuyers
                    v-else
                    :companies="companies"
                    :page-url="pageUrl"
                    show-documents
                />
            </div>
        </div>
    </AppLayout>
</template>
