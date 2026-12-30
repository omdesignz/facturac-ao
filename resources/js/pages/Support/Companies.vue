<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { Building2, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { plural } from '@/lib/plural';
import { index } from '@/routes/support/companies';
import type { SelectOption } from '@/types/select';

interface Company {
    public_id: string;
    name: string;
    trade_name: string | null;
    workspace: string;
    registrant: { name: string; email: string } | null;
    nif: string | null;
    status: keyof typeof tones;
    registered_at: string | null;
}

const props = defineProps<{
    companies: {
        data: Company[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { search: string; status: string };
    statuses: SelectOption[];
}>();

const status = ref(props.filters.status);
const filtered = computed(() =>
    Boolean(props.filters.search || props.filters.status),
);
const labels = computed(
    () => new Map(props.statuses.map((item) => [item.value, item.label])),
);
const tones = {
    pending: 'warning',
    draft: 'draft',
    configured: 'neutral',
    homologation: 'info',
    active: 'success',
    suspended: 'danger',
} as const;
const date = new Intl.DateTimeFormat('pt-AO', {
    timeZone: 'Africa/Luanda',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
});
</script>

<template>
    <AppLayout>
        <Head title="Empresas registadas" />
        <div class="px-4 pt-6 pb-10 sm:px-6 lg:px-8 lg:pt-7">
            <div class="page-shell space-y-5">
                <PageHeader
                    eyebrow="Interno"
                    title="Empresas registadas"
                    description="Inclui os negócios que ainda não preencheram o perfil fiscal. Os registos mais recentes aparecem primeiro."
                >
                    <template #meta>
                        <span
                            class="rounded-md bg-[var(--ui-well)] px-2 py-1 text-xs font-medium text-[var(--ui-ink-2)]"
                            role="status"
                        >
                            {{ plural(companies.total, 'empresa', 'empresas') }}
                        </span>
                    </template>
                </PageHeader>
                <Form
                    v-bind="index.form()"
                    role="search"
                    class="flex flex-wrap items-center gap-3"
                    #default="{ processing }"
                >
                    <label class="relative min-w-0 flex-1 max-md:basis-full">
                        <span class="sr-only">Procurar por nome ou NIF</span>
                        <Search
                            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-[var(--ui-ink-3)]"
                            aria-hidden="true"
                        />
                        <input
                            type="search"
                            name="search"
                            :value="filters.search"
                            class="form-input w-full pl-9!"
                            maxlength="255"
                            placeholder="Procurar por nome ou NIF"
                            autocomplete="off"
                        />
                    </label>
                    <SelectInput
                        v-model="status"
                        name="status"
                        aria-label="Estado do perfil"
                        class="w-56 max-sm:w-full"
                        :options="[
                            { value: '', label: 'Todos os estados' },
                            ...statuses,
                        ]"
                    />
                    <AppButton
                        type="submit"
                        variant="ink"
                        :disabled="processing"
                        >Procurar</AppButton
                    >
                    <AppButton
                        v-if="filtered"
                        :href="index.url()"
                        variant="quiet"
                        >Limpar filtros</AppButton
                    >
                </Form>
                <DataTable
                    v-if="companies.data.length"
                    edge
                    class="mx-0!"
                    caption="Empresas por data de registo"
                    table-class="max-sm:[&_td]:px-3! max-sm:[&_th]:px-3!"
                >
                    <template #head>
                        <th scope="col">Empresa</th>
                        <th scope="col" class="max-sm:hidden">Registada por</th>
                        <th scope="col" class="max-md:hidden">NIF</th>
                        <th scope="col" class="max-md:hidden">Registo</th>
                        <th scope="col" class="max-sm:hidden">
                            Estado do perfil
                        </th>
                    </template>
                    <tr
                        v-for="company in companies.data"
                        :key="company.public_id"
                    >
                        <td class="[overflow-wrap:anywhere] max-sm:block">
                            <p class="font-semibold text-[var(--ui-ink)]">
                                {{ company.name }}
                            </p>
                            <p
                                v-if="
                                    company.trade_name &&
                                    company.trade_name !== company.name
                                "
                                class="mt-1 text-xs text-[var(--ui-ink-2)]"
                            >
                                {{ company.trade_name }}
                            </p>
                            <p
                                v-if="
                                    company.workspace !== company.name &&
                                    company.workspace !== company.trade_name
                                "
                                class="mt-1 text-xs text-[var(--ui-ink-3)]"
                            >
                                Espaço · {{ company.workspace }}
                            </p>
                            <p
                                class="mt-1 text-xs text-[var(--ui-ink-3)] md:hidden"
                            >
                                {{
                                    company.nif
                                        ? 'NIF ' + company.nif
                                        : 'Sem NIF'
                                }}
                                <span v-if="company.registered_at">
                                    · Registo em
                                    {{
                                        date.format(
                                            new Date(company.registered_at),
                                        )
                                    }}</span
                                >
                            </p>
                            <StatusBadge
                                class="mt-2 sm:hidden"
                                :label="
                                    labels.get(company.status) ?? company.status
                                "
                                :tone="tones[company.status]"
                            />
                        </td>
                        <td
                            class="[overflow-wrap:anywhere] max-sm:block max-sm:pt-0!"
                        >
                            <p
                                class="mb-1 text-xs text-[var(--ui-ink-3)] sm:hidden"
                            >
                                Registada por
                            </p>
                            <template v-if="company.registrant">
                                <p class="font-medium text-[var(--ui-ink)]">
                                    {{ company.registrant.name }}
                                </p>
                                <p class="mt-1 text-xs text-[var(--ui-ink-2)]">
                                    {{ company.registrant.email }}
                                </p>
                            </template>
                            <span v-else class="text-[var(--ui-ink-3)]"
                                >Indisponível</span
                            >
                        </td>
                        <td class="numeric max-md:hidden">
                            {{ company.nif ?? '—' }}
                        </td>
                        <td class="numeric whitespace-nowrap max-md:hidden">
                            <time
                                v-if="company.registered_at"
                                :datetime="company.registered_at"
                                >{{
                                    date.format(new Date(company.registered_at))
                                }}</time
                            >
                            <span v-else>—</span>
                        </td>
                        <td class="max-sm:hidden">
                            <StatusBadge
                                :label="
                                    labels.get(company.status) ?? company.status
                                "
                                :tone="tones[company.status]"
                            />
                        </td>
                    </tr>
                </DataTable>
                <EmptyState
                    v-else
                    :icon="Building2"
                    :title="
                        filtered
                            ? 'Nenhuma empresa corresponde aos filtros.'
                            : 'Não há empresas nesta página.'
                    "
                >
                    <AppButton
                        v-if="filtered || companies.current_page > 1"
                        :href="index.url()"
                        >Ver todas as empresas</AppButton
                    >
                </EmptyState>
                <nav
                    v-if="companies.last_page > 1"
                    aria-label="Páginas de empresas"
                    class="flex flex-wrap items-center justify-between gap-3"
                >
                    <span class="text-sm text-[var(--ui-ink-2)]"
                        >Página {{ companies.current_page }} de
                        {{ companies.last_page }}</span
                    >
                    <div class="flex gap-2">
                        <AppButton
                            v-if="companies.prev_page_url"
                            :href="companies.prev_page_url"
                            size="sm"
                            >Anterior</AppButton
                        >
                        <AppButton
                            v-if="companies.next_page_url"
                            :href="companies.next_page_url"
                            size="sm"
                            >Seguinte</AppButton
                        >
                    </div>
                </nav>
            </div>
        </div>
    </AppLayout>
</template>
