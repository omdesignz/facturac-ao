<script setup lang="ts">
import { Form, Head, Link, router } from '@inertiajs/vue3';
import {
    Building2,
    ChevronRight,
    Download,
    Eye,
    EyeOff,
    Mail,
    Phone,
    Search,
} from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CompanyReviewMenu from '@/components/CompanyReviewMenu.vue';
import type { AccountReview } from '@/components/CompanyReviewMenu.vue';
import CopyButton from '@/components/CopyButton.vue';
import DataTable from '@/components/DataTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import PageHeader from '@/components/PageHeader.vue';
import PageStat from '@/components/PageStat.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { plural } from '@/lib/plural';
import { exportExcel, index, review, series } from '@/routes/support/companies';
import type { SelectOption } from '@/types/select';

interface Company {
    public_id: string;
    workspace_public_id: string;
    name: string;
    trade_name: string | null;
    workspace: string;
    registrant: { name: string; email: string } | null;
    phone: string | null;
    email_verified: boolean;
    nif: string | null;
    invalid_nif: boolean;
    nif_label: string | null;
    review: AccountReview;
    review_label: string;
    signal: string | null;
    status: keyof typeof tones;
    registered_at: string | null;
}

type Filters = Record<'search' | 'status' | 'review' | 'nif', string>;
const props = defineProps<{
    companies: {
        data: Company[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    } | null;
    counts: {
        accounts: number;
        registrations: number;
        possible: number;
        test: number;
        invalid: number;
        generic: number;
        pending: number;
        attention: number;
    };
    filters: Filters;
    statuses: SelectOption[];
}>();

const fields = reactive({ ...props.filters });
watch(
    [
        () => props.filters.search,
        () => props.filters.status,
        () => props.filters.review,
        () => props.filters.nif,
    ],
    () => Object.assign(fields, props.filters),
);
const modified = computed(() =>
    (Object.keys(props.filters) as (keyof Filters)[]).some(
        (key) => fields[key]?.trim() !== props.filters[key],
    ),
);
const applied = computed(() =>
    Object.fromEntries(
        Object.entries(props.filters).filter(([, value]) => value),
    ),
);
const filtered = computed(() => Object.keys(applied.value).length > 0);
const saving = ref<string | null>(null);
const reviewError = ref('');
const labels = computed(
    () => new Map(props.statuses.map((item) => [item.value, item.label])),
);
const profileOptions = computed(() => [
    { value: '', label: 'Todos os estados', compactLabel: 'Estado' },
    ...props.statuses.map((item) => ({
        ...item,
        compactLabel:
            (
                {
                    pending: 'Por preencher',
                    configured: 'Configurado',
                    homologation: 'Homologação',
                } as Record<string, string>
            )[item.value] ?? item.label,
    })),
]);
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
const phoneLabel = (phone: string) =>
    phone.replace(/^\+244(\d{3})(\d{3})(\d{3})$/, '+244 $1 $2 $3');

async function decide(
    company: Company,
    decision: AccountReview,
): Promise<void> {
    if (saving.value || decision === company.review) {
        return;
    }

    const action = {
        test: 'Marcar como teste',
        regular:
            company.review === 'test'
                ? 'Retirar marca de teste'
                : 'Marcar como real',
        unreviewed: 'Repor análise automática',
    }[decision];
    const reason =
        decision === 'unreviewed'
            ? 'A conta pode voltar a aparecer como possível teste.'
            : 'O acesso, a facturação e o plano mantêm-se.';
    const approved = await confirmAction({
        title: action + '?',
        tone: 'neutral',
        message:
            'A classificação aplica-se a todas as empresas do espaço «' +
            company.workspace +
            '». ' +
            reason,
        confirmLabel: action,
    });

    if (!approved) {
        return;
    }

    saving.value = company.workspace_public_id;
    reviewError.value = '';
    router.patch(
        review.url(company.workspace_public_id),
        { expected: company.review, decision },
        {
            preserveScroll: true,
            onError: (errors) => {
                reviewError.value =
                    errors.review ||
                    'Não foi possível classificar a conta. Actualize a lista e tente novamente.';
            },
            onFinish: () => {
                saving.value = null;
            },
        },
    );
}
</script>
<template>
    <AppLayout>
        <Head title="Empresas registadas" />
        <div class="px-4 pt-6 pb-10 sm:px-6 lg:px-8 lg:pt-7">
            <div class="@container page-shell space-y-5">
                <PageHeader
                    eyebrow="Interno"
                    title="Empresas registadas"
                    :description="
                        companies
                            ? 'Consulte os contactos de registo e reveja as contas sinalizadas.'
                            : 'Resumo de todas as contas. Os dados de contacto e os nomes estão ocultos.'
                    "
                >
                    <template #actions>
                        <AppButton
                            v-if="companies"
                            variant="quiet"
                            :href="index.url({ query: { resumo: 1 } })"
                        >
                            <EyeOff class="size-4" aria-hidden="true" />Só
                            resumo
                        </AppButton>
                        <AppButton v-else :href="index.url()">
                            <Eye class="size-4" aria-hidden="true" />Mostrar
                            empresas
                        </AppButton>
                        <AppButton
                            v-if="companies"
                            external
                            variant="ink"
                            :href="
                                modified || !companies.total
                                    ? undefined
                                    : exportExcel.url({ query: applied })
                            "
                            :disabled="modified || !companies.total"
                            :title="
                                modified
                                    ? 'Aplique os filtros antes de exportar'
                                    : 'Exportar todos os resultados em Excel'
                            "
                        >
                            <Download
                                class="size-4"
                                aria-hidden="true"
                            />Exportar Excel
                        </AppButton>
                    </template>
                    <template #stats>
                        <PageStat
                            label="Contas registadas"
                            :value="counts.accounts"
                        />
                        <PageStat
                            label="Possíveis testes"
                            :value="counts.possible"
                        />
                        <PageStat
                            label="Testes confirmados"
                            :value="counts.test"
                        />
                        <PageStat
                            label="NIF a corrigir"
                            :value="counts.invalid"
                        />
                    </template>
                </PageHeader>
                <template v-if="companies">
                    <FlashBanner />
                    <FormError
                        v-if="reviewError"
                        :message="reviewError"
                        role="alert"
                    />
                    <Form
                        v-bind="index.form()"
                        role="search"
                        class="grid grid-cols-2 items-center gap-2.5 @min-[640px]:grid-cols-4 @min-[1010px]:grid-cols-[minmax(12rem,1fr)_12rem_13.75rem_11rem_auto]"
                        #default="{ processing }"
                    >
                        <label
                            class="field-adorned col-span-2 min-w-0 @min-[640px]:col-span-4 @min-[1010px]:col-span-1"
                        >
                            <span class="sr-only"
                                >Procurar por nome, NIF, email ou telefone</span
                            >
                            <Search
                                class="field-adornment-start size-4"
                                aria-hidden="true"
                            />
                            <input
                                type="search"
                                name="search"
                                v-model="fields.search"
                                class="form-input w-full"
                                maxlength="255"
                                placeholder="Nome, NIF ou contacto"
                                autocomplete="off"
                            />
                        </label>
                        <SelectInput
                            v-model="fields.status"
                            name="status"
                            aria-label="Estado do perfil"
                            class="min-w-0"
                            :options="profileOptions"
                        />
                        <SelectInput
                            v-model="fields.review"
                            name="review"
                            aria-label="Classificação da conta"
                            class="min-w-0"
                            :options="[
                                {
                                    value: '',
                                    label: 'Todas as contas',
                                    compactLabel: 'Conta',
                                },
                                {
                                    value: 'customers',
                                    label: 'Sem testes ou suspeitas',
                                    compactLabel: 'Sem testes',
                                },
                                {
                                    value: 'possible',
                                    label: 'Possíveis testes',
                                    compactLabel: 'Suspeitas',
                                },
                                {
                                    value: 'test',
                                    label: 'Testes confirmados',
                                    compactLabel: 'Testes',
                                },
                                {
                                    value: 'regular',
                                    label: 'Contas reais revistas',
                                    compactLabel: 'Reais revistas',
                                },
                            ]"
                        />
                        <SelectInput
                            v-model="fields.nif"
                            name="nif"
                            aria-label="Validação do NIF"
                            class="min-w-0"
                            :options="[
                                {
                                    value: '',
                                    label: 'Todos os NIF',
                                    compactLabel: 'NIF ou BI',
                                },
                                {
                                    value: 'invalid',
                                    label: 'NIF a corrigir',
                                    compactLabel: 'A corrigir',
                                },
                                {
                                    value: 'generic',
                                    label: 'Consumidor final',
                                    compactLabel: 'Genérico',
                                },
                                {
                                    value: 'pending',
                                    label: 'Por confirmar',
                                    compactLabel: 'Pendente',
                                },
                                {
                                    value: 'attention',
                                    label: 'Alertas da AGT',
                                    compactLabel: 'Alerta AGT',
                                },
                            ]"
                        />
                        <AppButton
                            type="submit"
                            :variant="modified ? 'ink' : 'outline'"
                            :disabled="processing"
                        >
                            {{ processing ? 'A procurar…' : 'Procurar' }}
                        </AppButton>
                    </Form>
                    <div
                        class="flex flex-wrap items-center justify-between gap-2 text-[0.8125rem] text-[var(--ui-ink-2)]"
                    >
                        <div class="flex items-center gap-3">
                            <span
                                class="font-medium text-[var(--ui-ink)] tabular-nums"
                                role="status"
                            >
                                {{
                                    plural(
                                        companies.total,
                                        'empresa',
                                        'empresas',
                                    )
                                }}
                            </span>
                            <AppButton
                                v-if="filtered || modified"
                                :href="index.url()"
                                variant="quiet"
                                size="xs"
                                >Limpar filtros</AppButton
                            >
                        </div>
                        <p v-if="modified" class="text-xs">
                            Aplique os filtros antes de exportar.
                        </p>
                        <p v-else-if="companies.total" class="text-xs">
                            O Excel inclui todos os resultados e respectivos
                            contactos.
                        </p>
                    </div>
                    <DataTable
                        v-if="companies.data.length"
                        edge
                        class="company-table mx-0!"
                        caption="Empresas por data de registo"
                        table-class="table-fixed"
                    >
                        <template #head>
                            <th scope="col" class="w-[22%]">Empresa</th>
                            <th scope="col" class="w-[16%]">Registada por</th>
                            <th scope="col">Contacto</th>
                            <th scope="col" class="w-48">Perfil</th>
                            <th scope="col" class="w-44">Classificação</th>
                        </template>
                        <tr
                            v-for="company in companies.data"
                            :key="company.public_id"
                            class="align-top text-[0.8125rem] [overflow-wrap:anywhere]"
                        >
                            <td class="company">
                                <p
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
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
                                    class="mt-1 text-xs text-[var(--ui-ink-3)] tabular-nums"
                                    :class="{
                                        'text-amber-800! dark:text-amber-300!':
                                            company.invalid_nif,
                                    }"
                                >
                                    {{
                                        company.nif
                                            ? 'NIF ' + company.nif
                                            : 'Sem NIF'
                                    }}
                                </p>
                                <Link
                                    v-if="
                                        company.public_id !==
                                        company.workspace_public_id
                                    "
                                    :href="
                                        series.url([
                                            company.workspace_public_id,
                                            company.public_id,
                                        ])
                                    "
                                    :aria-label="
                                        'Ver séries de ' + company.name
                                    "
                                    class="mt-1 inline-flex min-h-8 items-center gap-1 rounded text-xs font-medium text-blue-700 hover:underline dark:text-blue-300"
                                >
                                    Séries
                                    <ChevronRight
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </td>
                            <td class="owner text-[var(--ui-ink-2)]">
                                <p class="font-medium text-[var(--ui-ink)]">
                                    <span
                                        class="text-xs font-normal text-[var(--ui-ink-3)] @min-[950px]:hidden"
                                        >Registada por
                                    </span>
                                    {{
                                        company.registrant?.name ??
                                        'Indisponível'
                                    }}
                                </p>
                                <time
                                    v-if="company.registered_at"
                                    :datetime="company.registered_at"
                                    class="mt-1 inline-block text-xs text-[var(--ui-ink-3)] tabular-nums"
                                >
                                    {{
                                        date.format(
                                            new Date(company.registered_at),
                                        )
                                    }}
                                </time>
                            </td>
                            <td class="contacts">
                                <div
                                    v-if="company.registrant?.email"
                                    class="flex items-center gap-1"
                                >
                                    <a
                                        class="flex min-w-0 items-center gap-2 rounded-sm text-[var(--ui-ink-2)] focus-ring hover:text-brand-700 hover:underline dark:hover:text-brand-300"
                                        :href="
                                            'mailto:' +
                                            encodeURIComponent(
                                                company.registrant.email,
                                            ).replace('%40', '@')
                                        "
                                    >
                                        <Mail
                                            class="size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <span dir="ltr">{{
                                            company.registrant.email
                                        }}</span>
                                    </a>
                                    <CopyButton
                                        icon-only
                                        size="xs"
                                        class="shrink-0"
                                        :value="company.registrant.email"
                                        :label="
                                            'Copiar email de ' + company.name
                                        "
                                    />
                                </div>
                                <p
                                    v-if="
                                        company.registrant &&
                                        !company.email_verified
                                    "
                                    class="ml-[1.375rem] text-xs text-amber-800 dark:text-amber-300"
                                >
                                    Email por verificar
                                </p>
                                <div
                                    v-if="company.phone"
                                    class="flex items-center gap-1"
                                >
                                    <a
                                        :href="'tel:' + company.phone"
                                        class="flex min-w-0 items-center gap-2 rounded-sm text-[var(--ui-ink-2)] tabular-nums focus-ring hover:text-brand-700 hover:underline dark:hover:text-brand-300"
                                    >
                                        <Phone
                                            class="size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <span dir="ltr">{{
                                            phoneLabel(company.phone)
                                        }}</span>
                                    </a>
                                    <CopyButton
                                        icon-only
                                        size="xs"
                                        class="shrink-0"
                                        :value="company.phone"
                                        :label="
                                            'Copiar telefone de ' + company.name
                                        "
                                    />
                                </div>
                                <span
                                    v-if="!company.registrant && !company.phone"
                                    class="text-[var(--ui-ink-3)]"
                                    >Sem contacto</span
                                >
                            </td>
                            <td class="profile">
                                <StatusBadge
                                    :label="
                                        labels.get(company.status) ??
                                        company.status
                                    "
                                    :tone="tones[company.status]"
                                />
                                <p
                                    v-if="company.nif_label"
                                    class="mt-1.5 text-xs/4"
                                    :class="
                                        company.invalid_nif
                                            ? 'text-amber-800 dark:text-amber-300'
                                            : 'text-[var(--ui-ink-3)]'
                                    "
                                >
                                    {{ company.nif_label }}
                                </p>
                            </td>
                            <td class="review">
                                <CompanyReviewMenu
                                    :workspace="company.workspace"
                                    :decision="company.review"
                                    :reason="company.signal"
                                    :label="company.review_label"
                                    :busy="
                                        saving === company.workspace_public_id
                                    "
                                    :disabled="saving !== null"
                                    @decide="decide(company, $event)"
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
                </template>
                <section v-else aria-labelledby="nif-summary" class="space-y-4">
                    <div class="space-y-1">
                        <h2
                            id="nif-summary"
                            class="text-base font-semibold text-[var(--ui-ink)]"
                        >
                            Perfis fiscais e registos
                        </h2>
                        <p class="text-sm/6 text-[var(--ui-ink-2)]">
                            Uma conta pode ter vários perfis. As contas sem
                            perfil também entram no total de registos.
                        </p>
                    </div>
                    <dl
                        class="max-w-3xl divide-y divide-[var(--ui-hairline)] border-y border-[var(--ui-hairline)] text-sm"
                    >
                        <div
                            v-for="item in [
                                {
                                    label: 'Total de registos',
                                    value: counts.registrations,
                                },
                                {
                                    label: 'Com NIF de consumidor final',
                                    value: counts.generic,
                                },
                                {
                                    label: 'A aguardar confirmação da AGT',
                                    value: counts.pending,
                                },
                                {
                                    label: 'NIF inactivo ou IVA divergente',
                                    value: counts.attention,
                                },
                            ]"
                            :key="item.label"
                            class="flex justify-between gap-6 py-3.5"
                        >
                            <dt class="text-[var(--ui-ink-2)]">
                                {{ item.label }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                {{ item.value }}
                            </dd>
                        </div>
                    </dl>
                    <p class="text-xs/5 text-[var(--ui-ink-3)]">
                        Os NIF de consumidor final já estão incluídos nos NIF a
                        corrigir. Uma sinalização não altera o acesso à conta.
                    </p>
                </section>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
@container (width < 950px) {
    .company-table :deep(table),
    .company-table :deep(tbody) {
        display: block;
    }
    .company-table :deep(thead) {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }
    .company-table tr {
        display: grid;
        grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr);
        grid-template-areas: 'company profile' 'owner review' 'contacts contacts';
        gap: 0.625rem 1rem;
        padding-block: 1.125rem;
    }
    .company-table tr > td {
        min-width: 0;
        padding: 0 !important;
    }
    .company {
        grid-area: company;
    }
    .owner {
        grid-area: owner;
    }
    .contacts {
        grid-area: contacts;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.25rem 1rem;
    }
    .profile {
        grid-area: profile;
    }
    .review {
        grid-area: review;
    }
}
@container (width < 490px) {
    .company-table tr {
        grid-template-columns: minmax(0, 1fr);
        grid-template-areas: 'company' 'owner' 'contacts' 'profile' 'review';
        gap: 0.5rem;
    }
    .contacts {
        display: block;
    }
    .owner {
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        gap: 0.5rem;
    }
    .profile {
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        gap: 0 0.5rem;
    }
}
</style>
