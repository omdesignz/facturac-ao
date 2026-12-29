<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import SearchField from '@/components/SearchField.vue';
import { formatMinor } from '@/lib/packages';
import type { SalesCompanies } from '@/lib/packages';
import { plural } from '@/lib/plural';
import { useRegisterSearch } from '@/lib/use-register-search';

const props = defineProps<{
    companies: SalesCompanies;
    pageUrl: (page: number, search?: string) => string;
    showDocuments?: boolean;
    periodLabel?: string;
}>();

const term = ref(props.companies.search ?? '');
const loading = ref(false);

useRegisterSearch(term, () => {
    const search = term.value.trim().slice(0, 120);
    router.get(
        props.pageUrl(1, search),
        {},
        {
            only: ['companies'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
            onStart: () => {
                loading.value = true;
            },
            onFinish: () => {
                loading.value = false;
            },
        },
    );
});

async function backToBuyers(): Promise<void> {
    await nextTick();
    const buyers = document.getElementById('empresas');
    buyers?.scrollIntoView({ block: 'start' });
    buyers?.focus({ preventScroll: true });
}

const date = new Intl.DateTimeFormat('pt-AO', {
    timeZone: 'Africa/Luanda',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
});
</script>

<template>
    <section
        id="empresas"
        tabindex="-1"
        class="scroll-mt-6"
        aria-labelledby="buyers"
        :aria-busy="loading"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2
                id="buyers"
                class="text-base font-semibold text-[var(--ui-ink)]"
            >
                Empresas compradoras
                <span v-if="periodLabel"> · {{ periodLabel }}</span>
                <span
                    v-if="companies.total !== undefined"
                    class="ms-1.5 inline-flex rounded-md bg-[var(--ui-well)] px-2 py-0.5 align-middle text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] tabular-nums"
                    aria-live="polite"
                    >{{ companies.total.toLocaleString('pt-AO') }}</span
                >
            </h2>
            <SearchField
                v-model="term"
                label="Procurar uma empresa compradora"
                placeholder="Nome ou ID da empresa"
            />
        </div>
        <p v-if="term" class="mt-2 text-xs/5 text-[var(--ui-ink-2)]">
            A pesquisa filtra apenas esta lista. Os totais e o Excel continuam a
            abranger o período completo.
        </p>
        <DataTable
            v-if="companies.data.length"
            caption="Compras por empresa, da mais recente à mais antiga"
            class="mx-0!"
            table-class="max-sm:[&_td]:px-3! max-sm:[&_th]:px-3!"
            edge
        >
            <template #head>
                <th scope="col">Empresa</th>
                <th scope="col" class="max-md:hidden">Última compra</th>
                <th scope="col" class="text-right max-md:hidden">Compras</th>
                <th
                    v-if="showDocuments"
                    scope="col"
                    class="text-right max-md:hidden"
                >
                    Documentos
                </th>
                <th scope="col" class="text-right">Total pago</th>
            </template>
            <tr v-for="company in companies.data" :key="company.public_id">
                <td>
                    <div class="flex min-w-0 items-center gap-3">
                        <EntityAvatar
                            size="sm"
                            :name="company.name"
                            class="max-[26rem]:hidden"
                        />
                        <div class="min-w-0">
                            <p
                                class="font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                            >
                                {{ company.name }}
                            </p>
                            <p class="mt-0.5 text-xs text-[var(--ui-ink-3)]">
                                <span :title="company.public_id"
                                    >ID ·
                                    {{ company.public_id.slice(-8) }}</span
                                >
                                <span class="block md:hidden">
                                    Última compra
                                    <time :datetime="company.last_paid_at">{{
                                        date.format(
                                            new Date(company.last_paid_at),
                                        )
                                    }}</time>
                                </span>
                            </p>
                        </div>
                    </div>
                </td>
                <td class="numeric whitespace-nowrap max-md:hidden">
                    <time :datetime="company.last_paid_at">{{
                        date.format(new Date(company.last_paid_at))
                    }}</time>
                </td>
                <td class="text-right numeric max-md:hidden">
                    {{ company.sales_count.toLocaleString('pt-AO') }}
                </td>
                <td
                    v-if="showDocuments"
                    class="text-right numeric max-md:hidden"
                >
                    {{ company.documents_count?.toLocaleString('pt-AO') }}
                </td>
                <td class="text-right numeric">
                    <span
                        class="font-semibold whitespace-nowrap text-[var(--ui-ink)]"
                        >{{ formatMinor(company.revenue_minor) }} Kz</span
                    >
                    <span
                        class="mt-0.5 block text-xs whitespace-nowrap text-[var(--ui-ink-2)] md:hidden"
                    >
                        {{ plural(company.sales_count, 'compra', 'compras') }}
                        <span
                            v-if="
                                showDocuments &&
                                company.documents_count !== undefined
                            "
                            class="block"
                            >{{
                                plural(
                                    company.documents_count,
                                    'documento',
                                    'documentos',
                                )
                            }}</span
                        >
                    </span>
                </td>
            </tr>
        </DataTable>
        <div
            v-else-if="companies.search && companies.total === 0"
            class="mt-4 rounded-xl border border-[var(--ui-hairline)] px-4 py-8 text-center"
            role="status"
        >
            <p class="text-sm font-semibold">Nenhuma empresa encontrada</p>
            <p class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]">
                Procure por outro nome ou ID neste período.
            </p>
            <AppButton class="mt-4" size="sm" @click="term = ''"
                >Limpar pesquisa</AppButton
            >
        </div>
        <p v-else class="mt-4 text-sm text-[var(--ui-ink-2)]">
            Não há empresas nesta página.
            <Link
                :href="pageUrl(1)"
                class="rounded font-semibold underline focus-ring"
                >Voltar à primeira página</Link
            >
        </p>
        <nav
            v-if="companies.last_page > 1 && companies.data.length"
            class="flex flex-wrap items-center justify-between gap-2"
            aria-label="Páginas de empresas"
        >
            <span class="numeric text-sm text-[var(--ui-ink-2)]">
                Página {{ companies.current_page }} de
                {{ companies.last_page }}
            </span>
            <div class="flex items-center gap-2">
                <AppButton
                    v-if="companies.current_page > 1"
                    size="sm"
                    :only="['companies']"
                    preserve-state
                    preserve-scroll
                    @success="backToBuyers"
                    :href="pageUrl(companies.current_page - 1) + '#empresas'"
                    >Anterior</AppButton
                >
                <AppButton
                    v-if="companies.current_page < companies.last_page"
                    size="sm"
                    :only="['companies']"
                    preserve-state
                    preserve-scroll
                    @success="backToBuyers"
                    :href="pageUrl(companies.current_page + 1) + '#empresas'"
                    >Seguinte</AppButton
                >
            </div>
        </nav>
    </section>
</template>
