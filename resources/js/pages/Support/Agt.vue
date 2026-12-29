<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import {
    Activity,
    ArrowUpRight,
    BadgeCheck,
    BookOpen,
    ChevronDown,
    CircleDashed,
    Clock3,
    DatabaseZap,
    Fingerprint,
    FilePlus2,
    KeyRound,
    Landmark,
    LoaderCircle,
    LockKeyhole,
    Network,
    RefreshCw,
    ServerCog,
    ShieldCheck,
} from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, ref, nextTick, onMounted } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DataTable from '@/components/DataTable.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import type { SetupProgress } from '@/components/HomologationProgress.vue';
import HomologationProgress from '@/components/HomologationProgress.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { connectionRecovery } from '@/lib/connection-recovery';
import { plural } from '@/lib/plural';
import { update, associate } from '@/routes/agt/connection';
import { store as runConnectionCheck } from '@/routes/agt/connection-checks';
import {
    store as requestSeries,
    sync as syncSeries,
} from '@/routes/agt/series';
import { security } from '@/routes/settings';
import { show } from '@/routes/support/agt';

interface LegalEntity {
    legal_name: string;
    tax_identification_number: string | null;
    establishment_name: string | null;
}

interface AgtConnection {
    public_id: string | null;
    environment: string;
    environment_label: string;
    endpoint_host: string | null;
    schema_version: string;
    status: string;
    status_label: string;
    has_basic_credentials: boolean;
    credential_identity: string | null;
    product_id: string;
    product_version: string;
    software_validation_number: string;
    establishment_number: string;
    software_key_reference: string;
    software_key_fingerprint: string | null;
    taxpayer_key_reference: string;
    taxpayer_key_fingerprint: string | null;
    configured_at: string | null;
    verified_at: string | null;
}

interface ReadinessItem {
    key: string;
    label: string;
    detail: string;
    done: boolean;
}

interface ConnectionCheck {
    public_id: string;
    operation_label: string;
    status: 'running' | 'passed' | 'failed';
    status_label: string;
    http_status: number | null;
    result_code: string | null;
    error_codes: string[];
    safe_message: string;
    duration_ms: number | null;
    request_fingerprint: string | null;
    started_at: string;
}

interface FiscalSeries {
    public_id: string;
    series_code: string;
    series_year: number;
    document_type: string;
    document_type_label: string;
    status: 'A' | 'U' | 'F';
    status_label: string;
    contingency: string;
    contingency_label: string;
    invoicing_method: string;
    next_number: number;
    last_authorized_number: number;
    remaining_numbers: number;
    synchronized_at: string;
}

interface SeriesRequestOptions {
    document_types: Array<{ value: string; label: string }>;
    years: number[];
    default_document_type: string;
}

const props = defineProps<{
    setupProgress: SetupProgress;
    associationAvailable: boolean;
    legalEntity: LegalEntity;
    connection: AgtConnection;
    readiness: { complete: boolean; items: ReadinessItem[] };
    checks: ConnectionCheck[];
    series: FiscalSeries[];
    seriesRequest: SeriesRequestOptions;
    permissions: {
        manage: boolean;
        manual_setup: boolean;
        test: boolean;
        request_series: boolean;
        sync_series: boolean;
    };
    guardrails: {
        production_enabled: boolean;
        mfa_enabled: boolean;
        private_keys_in_database: boolean;
    };
}>();

const associationError = ref('');
function requireAssociation(event: Event): void {
    associationError.value = 'Confirme a associação antes de continuar.';
    (event.currentTarget as HTMLInputElement).focus();
}
const technicalOpen = ref(false);
const seriesDocumentType = ref(props.seriesRequest.default_document_type);
const seriesYear = ref<number>(props.seriesRequest.years[0] ?? 0);

const seriesDocumentTypeOptions = computed(() =>
    props.seriesRequest.document_types.map((documentType) => ({
        value: documentType.value,
        label: `${documentType.value} · ${documentType.label}`,
    })),
);
const seriesYearOptions = computed(() =>
    props.seriesRequest.years.map((year) => ({
        value: year,
        label: String(year),
    })),
);

const completedRequirements = computed(
    () => props.readiness.items.filter((item) => item.done).length,
);

function statusTone(
    status: string,
): 'success' | 'warning' | 'danger' | 'info' | 'neutral' {
    if (status === 'verified' || status === 'passed') {
        return 'success';
    }

    if (status === 'failed') {
        return 'danger';
    }

    if (status === 'ready' || status === 'running') {
        return 'info';
    }

    return 'warning';
}

function seriesTone(
    status: FiscalSeries['status'],
): 'success' | 'warning' | 'neutral' {
    if (status === 'U') {
        return 'success';
    }

    return status === 'A' ? 'warning' : 'neutral';
}

function formatDate(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('pt-AO', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Africa/Luanda',
    }).format(new Date(value));
}
type Area =
    | 'connection-check'
    | 'taxpayer-association'
    | 'authorized-series'
    | 'connection-history';

const areas = computed<{ value: Area; label: string; count?: number }[]>(() => [
    { value: 'connection-check', label: 'Ligação' },
    { value: 'taxpayer-association', label: 'Acesso' },
    { value: 'authorized-series', label: 'Séries', count: props.series.length },
    {
        value: 'connection-history',
        label: 'Histórico',
        count: props.checks.length,
    },
]);
const area = ref<Area>('connection-check');
const pendingOnly = ref(false);
const pending = computed(() =>
    props.readiness.items.filter((item) => !item.done),
);
const items = computed(() =>
    pendingOnly.value && pending.value.length
        ? pending.value
        : props.readiness.items,
);
const setupDescriptions: Record<string, string> = {
    schema: 'Usar o contrato AGT 2.0 na ligação de testes.',
    company: 'Concluir o perfil fiscal e confirmar o NIF.',
    establishment:
        'Confirmar a sede activa e o número de estabelecimento atribuído pela AGT.',
    credentials: 'Associar o acesso do produtor à API de homologação.',
    software: 'Confirmar o produto, a versão e o número de validação.',
    software_key: 'Confirmar o acesso à chave de testes do software no cofre.',
    taxpayer_key: 'Verificar a referência da chave de testes do contribuinte.',
    mfa: 'Activar a autenticação em dois passos nesta conta.',
    environment:
        'Confirmar que a ligação usa o ambiente de homologação activo.',
};
const newestCheck = computed(() => props.checks[0]);
const running = computed(() => newestCheck.value?.status === 'running');

function selectArea(key: Area): void {
    area.value = key;
    window.history.replaceState(window.history.state, '', '#' + key);
}

function showLinkedArea(): void {
    const target = areas.value.find(
        (item) => '#' + item.value === window.location.hash,
    );

    if (!target) {
        return;
    }

    area.value = target.value;
    void nextTick(() => {
        const panel = document.getElementById(target.value);
        panel?.focus({ preventScroll: true });
        panel?.scrollIntoView({ block: 'start' });
    });
}
onMounted(showLinkedArea);
useEventListener('hashchange', showLinkedArea);
</script>
<template>
    <AppLayout>
        <Head title="Homologação AGT" />
        <div class="page-shell">
            <TitleBar section="Plataforma" title="Homologação AGT" register>
                <template #meta
                    ><span class="max-sm:hidden">
                        <StatusBadge
                            :label="connection.status_label"
                            :tone="statusTone(connection.status)"
                            :pulse="connection.status === 'ready'"
                        /> </span
                ></template>
                <template #actions>
                    <AppButton
                        aria-label="Documentação oficial da AGT"
                        class="max-sm:w-10! max-sm:p-0!"
                        title="Documentação oficial da AGT"
                        href="https://portaldoparceiro.minfin.gov.ao/doc-agt/faturacao-electronica/1/index.html"
                        external
                        rel="noreferrer"
                        target="_blank"
                        ><span class="max-sm:sr-only">Documentação</span
                        ><BookOpen
                            class="size-4 sm:hidden"
                            aria-hidden="true"
                        /><ArrowUpRight
                            class="hidden size-4 sm:block"
                            aria-hidden="true"
                        />
                    </AppButton>
                </template>
            </TitleBar>
            <div class="min-w-0 px-4 pb-8 sm:px-6 lg:px-8">
                <div
                    class="-mt-1 mb-3 flex flex-wrap items-baseline gap-x-3 gap-y-1 text-[0.84375rem] text-[var(--ui-ink-3)]"
                >
                    <span class="basis-full sm:hidden"
                        ><StatusBadge
                            :label="connection.status_label"
                            :tone="statusTone(connection.status)"
                    /></span>
                    <strong
                        class="font-[550] [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                        >{{ legalEntity.legal_name }}</strong
                    >
                    <span
                        v-if="legalEntity.tax_identification_number"
                        class="tabular-nums"
                        >NIF {{ legalEntity.tax_identification_number }}</span
                    >
                    <span v-if="legalEntity.establishment_name">{{
                        legalEntity.establishment_name
                    }}</span>
                </div>
                <FilterTabs
                    label="Homologação AGT"
                    compact-counts
                    :options="areas"
                    :model-value="area"
                    @update:model-value="selectArea"
                    class="mb-5 border-b border-[var(--ui-hairline)]"
                />
                <FlashBanner class="mb-4" />
                <div
                    v-show="area === 'connection-check'"
                    id="connection-check"
                    tabindex="-1"
                    class="grid min-w-0 scroll-mt-24 items-start gap-5 outline-none xl:grid-cols-[minmax(0,1.65fr)_minmax(19rem,1fr)]"
                >
                    <section
                        class="min-w-0 rounded-xl surface"
                        aria-labelledby="localchecks"
                    >
                        <div class="px-4 pt-5 sm:px-5">
                            <div
                                class="flex flex-wrap items-center justify-between gap-3"
                            >
                                <h2
                                    id="localchecks"
                                    class="text-base font-semibold"
                                >
                                    Verificação local
                                </h2>
                                <span
                                    class="text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] tabular-nums"
                                    >{{ completedRequirements }} de
                                    {{ readiness.items.length }}
                                    requisitos</span
                                >
                            </div>
                            <div class="mt-4 flex gap-1" aria-hidden="true">
                                <span
                                    v-for="(item, index) in readiness.items"
                                    :key="item.key"
                                    class="h-1.5 flex-1 rounded-full"
                                    :class="
                                        index < completedRequirements
                                            ? 'bg-[var(--ui-positive)]'
                                            : 'bg-[var(--ui-line)]'
                                    "
                                ></span>
                            </div>
                            <div
                                v-if="pending.length && completedRequirements"
                                class="mt-4 flex flex-wrap items-center justify-between gap-3"
                            >
                                <span
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                    >{{
                                        plural(
                                            pending.length,
                                            'requisito em falta',
                                            'requisitos em falta',
                                        )
                                    }}</span
                                >
                                <button
                                    type="button"
                                    class="rounded-md text-[0.8125rem] font-medium focus-ring hover:underline"
                                    :aria-pressed="pendingOnly"
                                    @click="pendingOnly = !pendingOnly"
                                >
                                    {{
                                        pendingOnly
                                            ? 'Mostrar todos'
                                            : 'Ver só pendentes'
                                    }}
                                </button>
                            </div>
                        </div>
                        <ul
                            role="list"
                            class="mt-2 divide-y divide-[var(--ui-hairline)] px-4 pb-1 sm:px-5"
                        >
                            <li
                                v-for="item in items"
                                :key="item.key"
                                class="flex items-start gap-3 py-3"
                            >
                                <BadgeCheck
                                    v-if="item.done"
                                    class="mt-0.5 size-[1.125rem] shrink-0 text-[var(--ui-positive)]"
                                    aria-hidden="true"
                                />
                                <CircleDashed
                                    v-else
                                    class="mt-0.5 size-[1.125rem] shrink-0 text-[var(--ui-gold-ink)]"
                                    aria-hidden="true"
                                />
                                <div class="min-w-0">
                                    <p class="text-[0.84375rem]/5 font-[550]">
                                        {{ item.label
                                        }}<span class="sr-only">{{
                                            item.done
                                                ? ', concluído'
                                                : ', pendente'
                                        }}</span>
                                    </p>
                                    <p
                                        v-if="!item.done"
                                        class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                    >
                                        {{
                                            setupDescriptions[item.key] ??
                                            item.detail
                                        }}
                                    </p>
                                </div>
                            </li>
                        </ul>
                    </section>
                    <aside class="min-w-0 max-xl:contents xl:space-y-5">
                        <HomologationProgress
                            class="max-xl:order-first"
                            :progress="setupProgress"
                            on-connection-page
                        />
                        <section class="rounded-xl surface p-5">
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <h2 class="text-[0.9375rem] font-semibold">
                                    Última verificação
                                </h2>
                                <StatusBadge
                                    v-if="newestCheck"
                                    :label="newestCheck.status_label"
                                    :tone="statusTone(newestCheck.status)"
                                    :pulse="running"
                                />
                            </div>
                            <p
                                class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                {{
                                    newestCheck
                                        ? formatDate(newestCheck.started_at)
                                        : connection.verified_at
                                          ? formatDate(connection.verified_at)
                                          : 'Sem verificações registadas'
                                }}
                            </p>
                            <p
                                class="mt-4 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                role="status"
                            >
                                {{ connectionRecovery(newestCheck) }}
                            </p>
                            <Form
                                v-if="
                                    permissions.test && guardrails.mfa_enabled
                                "
                                v-bind="runConnectionCheck.form()"
                                :options="{ preserveScroll: true }"
                                class="mt-4"
                                #default="{ processing }"
                            >
                                <AppButton
                                    variant="ink"
                                    type="submit"
                                    :disabled="
                                        !readiness.complete ||
                                        processing ||
                                        running
                                    "
                                    class="w-full"
                                >
                                    <LoaderCircle
                                        v-if="processing || running"
                                        class="size-4 motion-safe:animate-spin"
                                        aria-hidden="true"
                                    />
                                    <RefreshCw
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    {{
                                        running || processing
                                            ? 'A verificar…'
                                            : 'Verificar ligação AGT'
                                    }}
                                </AppButton>
                            </Form>
                            <AppButton
                                v-if="running"
                                :href="show.url()"
                                class="mt-2 w-full"
                                >Actualizar estado</AppButton
                            >
                            <p
                                v-if="!permissions.test"
                                class="mt-3 text-xs/5 text-[var(--ui-ink-3)]"
                            >
                                O seu perfil permite apenas consultar esta
                                ligação.
                            </p>
                            <AppButton
                                v-else-if="
                                    !guardrails.mfa_enabled &&
                                    setupProgress.next_step !== 'security'
                                "
                                :href="security.url()"
                                class="mt-4 w-full"
                                ><LockKeyhole
                                    class="size-4"
                                    aria-hidden="true"
                                />Activar MFA</AppButton
                            >
                            <AppButton
                                v-else-if="
                                    !connection.public_id &&
                                    setupProgress.next_step !== 'association'
                                "
                                class="mt-4 w-full"
                                @click="selectArea('taxpayer-association')"
                                >Rever acesso</AppButton
                            >
                        </section>
                    </aside>
                </div>
                <div
                    v-show="area === 'taxpayer-association'"
                    id="taxpayer-association"
                    tabindex="-1"
                    class="grid min-w-0 scroll-mt-24 items-start gap-5 outline-none xl:grid-cols-[minmax(0,1.65fr)_minmax(19rem,1fr)]"
                >
                    <div class="min-w-0 space-y-5">
                        <section
                            class="rounded-xl surface p-5"
                            aria-labelledby="association-heading"
                        >
                            <h2
                                class="text-base font-semibold"
                                id="association-heading"
                            >
                                Associação ao NIF
                            </h2>
                            <p
                                class="mt-1 text-[0.84375rem]/6 text-[var(--ui-ink-3)]"
                            >
                                Este acesso serve apenas para a homologação. Não
                                use a palavra-passe do Portal do Contribuinte.
                                Nunca envie chaves por email ou por mensagem.
                            </p>
                            <p
                                v-if="connection.public_id"
                                class="mt-4 flex gap-2 text-sm font-medium"
                            >
                                <BadgeCheck
                                    class="size-5 shrink-0 text-[var(--ui-positive)]"
                                    aria-hidden="true"
                                />Ligação guardada a
                                {{ formatDate(connection.configured_at) }}.
                            </p>
                            <p
                                v-else-if="!permissions.manage"
                                class="mt-4 text-sm"
                            >
                                Só o proprietário ou um administrador pode
                                confirmar a associação.
                            </p>
                            <AppButton
                                variant="ink"
                                v-else-if="!guardrails.mfa_enabled"
                                :href="security.url()"
                                class="mt-4"
                                ><LockKeyhole
                                    class="size-4"
                                    aria-hidden="true"
                                />Activar dois factores</AppButton
                            >
                            <Form
                                v-else-if="associationAvailable"
                                v-bind="associate.form()"
                                :options="{ preserveScroll: true }"
                                class="mt-5 space-y-4"
                                #default="{ errors, processing }"
                            >
                                <input
                                    type="hidden"
                                    name="tax_identification_number"
                                    :value="
                                        legalEntity.tax_identification_number ??
                                        ''
                                    "
                                />
                                <label
                                    for="association-confirmed"
                                    class="flex items-start gap-3 text-sm/6"
                                >
                                    <input
                                        id="association-confirmed"
                                        type="checkbox"
                                        name="association_confirmed"
                                        value="1"
                                        required
                                        @invalid.prevent="requireAssociation"
                                        @change="associationError = ''"
                                        class="form-checkbox mt-1"
                                        :disabled="processing"
                                        :aria-invalid="
                                            !!(
                                                associationError ||
                                                errors.association_confirmed
                                            )
                                        "
                                        :aria-describedby="
                                            associationError ||
                                            errors.association_confirmed
                                                ? 'association-error'
                                                : undefined
                                        "
                                    />
                                    Autorizo a associação do acesso preparado
                                    para esta empresa, em ambiente de testes.
                                </label>
                                <FormError
                                    id="association-error"
                                    :message="
                                        associationError ||
                                        errors.association_confirmed
                                    "
                                />
                                <FormError
                                    :message="errors.tax_identification_number"
                                />
                                <AppButton
                                    variant="ink"
                                    size="lg"
                                    type="submit"
                                    :disabled="processing"
                                >
                                    {{
                                        processing
                                            ? 'A associar…'
                                            : 'Associar acesso de testes'
                                    }}
                                </AppButton>
                                <p
                                    class="text-xs/5 text-zinc-500 dark:text-zinc-400"
                                >
                                    Poderá ser pedida a palavra-passe da sua
                                    conta Facturac para confirmar esta operação.
                                    Não é emitida nenhuma factura.
                                </p>
                            </Form>
                            <p
                                v-else
                                class="mt-4 border-s-2 border-accent-400 ps-3 text-[0.84375rem]/6 text-[var(--ui-ink-2)]"
                            >
                                Ainda não existe uma associação preparada para
                                este NIF no ambiente de homologação. Actualize
                                após a configuração do acesso.
                            </p>
                            <div
                                v-if="
                                    connection.public_id ||
                                    (guardrails.mfa_enabled &&
                                        permissions.manage &&
                                        !associationAvailable)
                                "
                                class="mt-4 flex flex-wrap gap-2"
                            >
                                <AppButton
                                    v-if="!connection.public_id"
                                    :href="show.url() + '#taxpayer-association'"
                                    ><RefreshCw
                                        class="size-4"
                                        aria-hidden="true"
                                    />Actualizar preparação</AppButton
                                >
                                <AppButton
                                    v-else
                                    @click="selectArea('connection-check')"
                                    ><BadgeCheck
                                        class="size-4"
                                        aria-hidden="true"
                                    />Consultar requisitos</AppButton
                                >
                            </div>
                        </section>
                        <div v-if="permissions.manual_setup">
                            <button
                                type="button"
                                class="flex w-full items-center gap-3 rounded-xl surface p-4 text-start text-sm font-semibold focus-ring"
                                aria-controls="technical-settings"
                                :aria-expanded="technicalOpen"
                                @click="technicalOpen = !technicalOpen"
                            >
                                <ServerCog
                                    class="size-5 shrink-0 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />Configuração técnica
                                <ChevronDown
                                    class="ms-auto size-4 shrink-0 motion-safe:transition-transform"
                                    :class="{ 'rotate-180': technicalOpen }"
                                    aria-hidden="true"
                                />
                            </button>
                            <div
                                id="technical-settings"
                                v-show="technicalOpen"
                                class="mt-5"
                            >
                                <Form
                                    v-bind="update.form()"
                                    :options="{ preserveScroll: true }"
                                    :reset-on-success="[
                                        'basic_auth_username',
                                        'basic_auth_password',
                                    ]"
                                    :reset-on-error="['basic_auth_password']"
                                    class="space-y-5"
                                    #default="{
                                        errors,
                                        processing,
                                        recentlySuccessful,
                                    }"
                                >
                                    <section class="rounded-xl surface">
                                        <div
                                            class="flex gap-4 border-b border-[var(--ui-hairline)] p-5 sm:p-5"
                                        >
                                            <span
                                                class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-100 text-brand-700 dark:bg-brand-400/10 dark:text-brand-300"
                                            >
                                                <LockKeyhole
                                                    class="size-5"
                                                    aria-hidden="true"
                                                />
                                            </span>
                                            <div>
                                                <h2
                                                    class="font-semibold text-zinc-950 dark:text-white"
                                                >
                                                    Credenciais API do produtor
                                                </h2>
                                                <p
                                                    class="mt-1 text-sm/6 text-[var(--ui-ink-3)]"
                                                >
                                                    A palavra-passe nunca
                                                    regressa ao navegador. Deixe
                                                    os campos em branco para
                                                    conservar as credenciais
                                                    existentes.
                                                </p>
                                            </div>
                                        </div>
                                        <fieldset
                                            :disabled="
                                                !permissions.manage ||
                                                processing
                                            "
                                            class="grid grid-cols-1 gap-x-6 gap-y-4 p-5 disabled:opacity-65 sm:grid-cols-6 sm:p-5"
                                        >
                                            <FormField
                                                class="sm:col-span-3"
                                                for="agt-username"
                                                label="Utilizador AGT"
                                                :error="
                                                    errors.basic_auth_username
                                                "
                                                #default="{ validation }"
                                                ><input
                                                    v-bind="validation"
                                                    id="agt-username"
                                                    name="basic_auth_username"
                                                    type="text"
                                                    autocomplete="off"
                                                    :required="
                                                        !connection.has_basic_credentials
                                                    "
                                                    :placeholder="
                                                        connection.credential_identity ??
                                                        'Utilizador API do produtor'
                                                    "
                                                    class="block form-input"
                                            /></FormField>
                                            <FormField
                                                class="sm:col-span-3"
                                                for="agt-password"
                                                label="Palavra-passe / token"
                                                :error="
                                                    errors.basic_auth_password
                                                "
                                                #default="{ validation }"
                                                ><input
                                                    v-bind="validation"
                                                    id="agt-password"
                                                    name="basic_auth_password"
                                                    type="password"
                                                    autocomplete="new-password"
                                                    :required="
                                                        !connection.has_basic_credentials
                                                    "
                                                    :placeholder="
                                                        connection.has_basic_credentials
                                                            ? '••••••••••••••••'
                                                            : 'Credencial fornecida pela AGT'
                                                    "
                                                    class="block form-input"
                                            /></FormField>
                                        </fieldset>
                                    </section>

                                    <section class="rounded-xl surface">
                                        <div
                                            class="flex gap-4 border-b border-[var(--ui-hairline)] p-5 sm:p-5"
                                        >
                                            <span
                                                class="grid size-10 shrink-0 place-items-center rounded-xl bg-sky-100 text-sky-700 dark:bg-sky-400/10 dark:text-sky-300"
                                            >
                                                <ServerCog
                                                    class="size-5"
                                                    aria-hidden="true"
                                                />
                                            </span>
                                            <div>
                                                <h2
                                                    class="font-semibold text-zinc-950 dark:text-white"
                                                >
                                                    Identidade do software
                                                </h2>
                                                <p
                                                    class="mt-1 text-sm/6 text-[var(--ui-ink-3)]"
                                                >
                                                    Dados assinados no contrato
                                                    AGT e identificador do
                                                    estabelecimento emissor.
                                                </p>
                                            </div>
                                        </div>
                                        <fieldset
                                            :disabled="
                                                !permissions.manage ||
                                                processing
                                            "
                                            class="grid grid-cols-1 gap-x-6 gap-y-4 p-5 disabled:opacity-65 sm:grid-cols-6 sm:p-5"
                                        >
                                            <FormField
                                                class="sm:col-span-3"
                                                for="product-id"
                                                label="Nome do produto"
                                                :error="errors.product_id"
                                                #default="{ validation }"
                                                ><input
                                                    v-bind="validation"
                                                    id="product-id"
                                                    name="product_id"
                                                    type="text"
                                                    required
                                                    :value="
                                                        connection.product_id
                                                    "
                                                    placeholder="facturac.ao"
                                                    class="block form-input"
                                            /></FormField>
                                            <FormField
                                                class="sm:col-span-3"
                                                for="product-version"
                                                label="Versão"
                                                :error="errors.product_version"
                                                #default="{ validation }"
                                                ><input
                                                    v-bind="validation"
                                                    id="product-version"
                                                    name="product_version"
                                                    type="text"
                                                    required
                                                    :value="
                                                        connection.product_version
                                                    "
                                                    placeholder="1.0.0"
                                                    class="block form-input font-mono"
                                            /></FormField>
                                            <FormField
                                                class="sm:col-span-3"
                                                for="validation-number"
                                                label="Número de validação"
                                                :error="
                                                    errors.software_validation_number
                                                "
                                                #default="{ validation }"
                                                ><input
                                                    v-bind="validation"
                                                    id="validation-number"
                                                    name="software_validation_number"
                                                    type="text"
                                                    required
                                                    :value="
                                                        connection.software_validation_number
                                                    "
                                                    placeholder="Número atribuído ao software"
                                                    class="block form-input font-mono"
                                            /></FormField>
                                            <FormField
                                                class="sm:col-span-3"
                                                for="establishment-number"
                                                label="Número do estabelecimento AGT"
                                                :error="
                                                    errors.establishment_number
                                                "
                                                #default="{ validation }"
                                                ><input
                                                    v-bind="validation"
                                                    id="establishment-number"
                                                    name="establishment_number"
                                                    type="text"
                                                    required
                                                    :value="
                                                        connection.establishment_number
                                                    "
                                                    placeholder="Identificador da sede na AGT"
                                                    class="block form-input font-mono"
                                            /></FormField>
                                        </fieldset>
                                    </section>

                                    <section class="rounded-xl surface">
                                        <div
                                            class="flex gap-4 border-b border-[var(--ui-hairline)] p-5 sm:p-5"
                                        >
                                            <span
                                                class="grid size-10 shrink-0 place-items-center rounded-xl bg-amber-100 text-amber-800 dark:bg-amber-400/10 dark:text-amber-300"
                                            >
                                                <Fingerprint
                                                    class="size-5"
                                                    aria-hidden="true"
                                                />
                                            </span>
                                            <div>
                                                <h2
                                                    class="font-semibold text-zinc-950 dark:text-white"
                                                >
                                                    Referências das chaves
                                                </h2>
                                                <p
                                                    class="mt-1 text-sm/6 text-[var(--ui-ink-3)]"
                                                >
                                                    Indique nomes relativos no
                                                    cofre. Não cole PEM,
                                                    conteúdo de chave ou
                                                    caminhos absolutos.
                                                </p>
                                            </div>
                                        </div>
                                        <fieldset
                                            :disabled="
                                                !permissions.manage ||
                                                processing
                                            "
                                            class="grid grid-cols-1 gap-x-6 gap-y-4 p-5 disabled:opacity-65 sm:grid-cols-6 sm:p-5"
                                        >
                                            <div class="sm:col-span-3">
                                                <FormField
                                                    for="software-key"
                                                    label="Chave privada do software"
                                                    :error="
                                                        errors.software_key_reference
                                                    "
                                                    #default="{ validation }"
                                                    ><input
                                                        v-bind="validation"
                                                        id="software-key"
                                                        name="software_key_reference"
                                                        type="text"
                                                        required
                                                        :value="
                                                            connection.software_key_reference
                                                        "
                                                        placeholder="software/vap-hml"
                                                        class="block form-input font-mono"
                                                    />
                                                </FormField>
                                                <p
                                                    v-if="
                                                        connection.software_key_fingerprint
                                                    "
                                                    class="mt-2 font-mono text-xs text-[var(--ui-ink-3)]"
                                                >
                                                    SHA-256
                                                    {{
                                                        connection.software_key_fingerprint
                                                    }}
                                                </p>
                                            </div>
                                            <div class="sm:col-span-3">
                                                <FormField
                                                    for="taxpayer-key"
                                                    label="Chave privada do contribuinte"
                                                    :error="
                                                        errors.taxpayer_key_reference
                                                    "
                                                    #default="{ validation }"
                                                    ><input
                                                        v-bind="validation"
                                                        id="taxpayer-key"
                                                        name="taxpayer_key_reference"
                                                        type="text"
                                                        required
                                                        :value="
                                                            connection.taxpayer_key_reference
                                                        "
                                                        placeholder="taxpayer/nif-hml"
                                                        class="block form-input font-mono"
                                                    />
                                                </FormField>
                                                <p
                                                    v-if="
                                                        connection.taxpayer_key_fingerprint
                                                    "
                                                    class="mt-2 font-mono text-xs text-[var(--ui-ink-3)]"
                                                >
                                                    SHA-256
                                                    {{
                                                        connection.taxpayer_key_fingerprint
                                                    }}
                                                </p>
                                            </div>
                                        </fieldset>
                                    </section>

                                    <div
                                        class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-end"
                                    >
                                        <span
                                            v-if="recentlySuccessful"
                                            class="inline-flex items-center gap-2 text-sm font-medium text-emerald-700 dark:text-emerald-300"
                                        >
                                            <BadgeCheck
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                            Guardado
                                        </span>
                                        <AppButton
                                            variant="ink"
                                            size="lg"
                                            type="submit"
                                            :disabled="
                                                !permissions.manage ||
                                                processing
                                            "
                                        >
                                            <LoaderCircle
                                                v-if="processing"
                                                class="size-4 animate-spin"
                                                aria-hidden="true"
                                            />
                                            <ShieldCheck
                                                v-else
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                            Guardar configuração
                                        </AppButton>
                                    </div>
                                </Form>
                            </div>
                        </div>
                    </div>
                    <aside class="min-w-0 space-y-5">
                        <section class="rounded-xl surface p-5">
                            <h2
                                class="flex items-center gap-2 text-[0.9375rem] font-semibold"
                            >
                                <Network
                                    class="size-[1.125rem] text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />Ambiente de testes
                            </h2>
                            <dl
                                class="mt-4 divide-y divide-[var(--ui-hairline)] text-[0.8125rem]/5"
                            >
                                <div
                                    v-for="field in [
                                        {
                                            label: 'Servidor AGT',
                                            value:
                                                connection.endpoint_host ||
                                                'Por configurar',
                                        },
                                        {
                                            label: 'Contrato',
                                            value:
                                                connection.schema_version ||
                                                '—',
                                        },
                                        {
                                            label: 'Utilizador da API',
                                            value:
                                                connection.credential_identity ||
                                                (connection.has_basic_credentials
                                                    ? 'Configurado'
                                                    : 'Por configurar'),
                                        },
                                        {
                                            label: 'Estabelecimento',
                                            value:
                                                connection.establishment_number ||
                                                '—',
                                        },
                                    ]"
                                    :key="field.label"
                                    class="flex flex-wrap justify-between gap-x-4 gap-y-1 py-3 last:pb-0"
                                >
                                    <dt class="text-[var(--ui-ink-3)]">
                                        {{ field.label }}
                                    </dt>
                                    <dd
                                        class="font-[550] [overflow-wrap:anywhere]"
                                    >
                                        {{ field.value }}
                                    </dd>
                                </div>
                            </dl>
                        </section>
                        <section class="rounded-xl surface p-5">
                            <h2
                                class="flex items-center gap-2 text-[0.9375rem] font-semibold"
                            >
                                <KeyRound
                                    class="size-[1.125rem] text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />Custódia das chaves
                            </h2>
                            <p
                                class="mt-3 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                            >
                                As chaves ficam no cofre. A ficha guarda as
                                referências e as impressões digitais SHA-256.
                            </p>
                            <dl class="mt-4 space-y-3 text-[0.8125rem]/5">
                                <div
                                    v-for="field in [
                                        {
                                            label: 'Software',
                                            value: connection.software_key_fingerprint,
                                        },
                                        {
                                            label: 'Contribuinte',
                                            value: connection.taxpayer_key_fingerprint,
                                        },
                                    ]"
                                    :key="field.label"
                                >
                                    <dt class="text-[var(--ui-ink-3)]">
                                        {{ field.label }}
                                    </dt>
                                    <dd
                                        class="font-medium [overflow-wrap:anywhere]"
                                        :class="{ 'font-mono': field.value }"
                                    >
                                        {{
                                            field.value ||
                                            'Sem impressão digital'
                                        }}
                                    </dd>
                                </div>
                            </dl>
                        </section>
                    </aside>
                </div>
                <section
                    id="authorized-series"
                    v-show="area === 'authorized-series'"
                    tabindex="-1"
                    class="scroll-mt-24 overflow-hidden rounded-xl surface outline-none"
                >
                    <div
                        class="flex flex-col gap-4 border-b border-[var(--ui-hairline)] px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-7"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <DatabaseZap
                                    class="size-5 text-brand-700 dark:text-brand-300"
                                    aria-hidden="true"
                                />
                                <h2
                                    class="font-semibold text-zinc-950 dark:text-white"
                                >
                                    Séries autorizadas
                                </h2>
                            </div>
                            <p class="mt-1 text-sm/6 text-[var(--ui-ink-3)]">
                                Importe as séries de homologação antes de pedir
                                uma nova. Se não receber a confirmação, volte a
                                importar antes de repetir o pedido.
                            </p>
                        </div>
                        <Form
                            v-if="
                                permissions.sync_series &&
                                guardrails.mfa_enabled
                            "
                            v-bind="syncSeries.form()"
                            :options="{ preserveScroll: true }"
                            #default="{ processing }"
                        >
                            <AppButton
                                variant="ink"
                                type="submit"
                                :disabled="processing"
                            >
                                <LoaderCircle
                                    v-if="processing"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                />
                                <RefreshCw
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                Importar séries autorizadas
                            </AppButton>
                        </Form>
                        <AppButton
                            variant="gold"
                            v-else-if="permissions.sync_series"
                            :href="security.url()"
                        >
                            <LockKeyhole class="size-4" aria-hidden="true" />
                            Activar MFA
                        </AppButton>
                    </div>

                    <Form
                        v-if="
                            permissions.request_series && guardrails.mfa_enabled
                        "
                        v-bind="requestSeries.form()"
                        :options="{ preserveScroll: true }"
                        class="border-b border-[var(--ui-hairline)] bg-[var(--ui-head)] px-5 py-5 sm:px-7 dark:bg-white/[0.025]"
                        #default="{ errors, processing }"
                    >
                        <div
                            class="grid gap-5 xl:grid-cols-[minmax(14rem,1fr)_minmax(11rem,16rem)_minmax(7rem,9rem)_auto] xl:items-end"
                        >
                            <div class="flex gap-3">
                                <span
                                    class="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-100 text-brand-800 dark:bg-accent-300/10 dark:text-accent-300"
                                >
                                    <FilePlus2
                                        class="size-5"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div>
                                    <p
                                        class="text-sm font-semibold text-zinc-950 dark:text-white"
                                    >
                                        Pedir uma nova série
                                    </p>
                                    <p
                                        class="mt-1 text-xs/5 text-[var(--ui-ink-3)]"
                                    >
                                        Cria uma série na AGT de homologação e
                                        importa-a de seguida.
                                    </p>
                                </div>
                            </div>
                            <div>
                                <label
                                    for="series-document-type"
                                    class="block text-xs font-semibold text-zinc-600 dark:text-zinc-300"
                                >
                                    Tipo de documento
                                </label>
                                <SelectInput
                                    id="series-document-type"
                                    v-model="seriesDocumentType"
                                    name="document_type"
                                    required
                                    class="mt-2"
                                    :options="seriesDocumentTypeOptions"
                                    :disabled="processing"
                                    :invalid="!!errors.document_type"
                                />
                                <FormError :message="errors.document_type" />
                            </div>
                            <div>
                                <label
                                    for="series-year"
                                    class="block text-xs font-semibold text-zinc-600 dark:text-zinc-300"
                                >
                                    Ano
                                </label>
                                <SelectInput
                                    id="series-year"
                                    v-model="seriesYear"
                                    name="series_year"
                                    required
                                    class="mt-2"
                                    :options="seriesYearOptions"
                                    :disabled="processing"
                                    :invalid="!!errors.series_year"
                                />
                                <FormError :message="errors.series_year" />
                            </div>
                            <AppButton
                                variant="gold"
                                type="submit"
                                :disabled="processing"
                            >
                                <LoaderCircle
                                    v-if="processing"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                />
                                <FilePlus2
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                Pedir série de testes
                            </AppButton>
                        </div>
                    </Form>

                    <div v-if="series.length > 0" class="flow-root">
                        <ul
                            role="list"
                            aria-label="Séries autorizadas"
                            class="divide-y divide-[var(--ui-hairline)] md:hidden"
                        >
                            <li
                                v-for="item in series"
                                :key="item.public_id"
                                class="space-y-3 p-4 text-[0.8125rem]"
                            >
                                <div
                                    class="flex flex-wrap items-start justify-between gap-2"
                                >
                                    <div class="min-w-0">
                                        <h3
                                            class="text-sm font-semibold [overflow-wrap:anywhere]"
                                        >
                                            {{ item.series_code }}
                                        </h3>
                                        <p class="mt-1 text-[var(--ui-ink-3)]">
                                            {{ item.document_type_label }} ·
                                            {{ item.series_year }}
                                        </p>
                                    </div>
                                    <StatusBadge
                                        :label="item.status_label"
                                        :tone="seriesTone(item.status)"
                                    />
                                </div>
                                <dl class="grid grid-cols-2 gap-3 tabular-nums">
                                    <div>
                                        <dt
                                            class="text-xs text-[var(--ui-ink-3)]"
                                        >
                                            Próximo
                                        </dt>
                                        <dd class="mt-1 font-semibold">
                                            {{ item.next_number }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt
                                            class="text-xs text-[var(--ui-ink-3)]"
                                        >
                                            Disponíveis
                                        </dt>
                                        <dd class="mt-1 font-semibold">
                                            {{ item.remaining_numbers }}
                                        </dd>
                                    </div>
                                    <div class="col-span-2">
                                        <dt class="sr-only">Método</dt>
                                        <dd>
                                            {{ item.invoicing_method }} ·
                                            {{ item.contingency_label }}
                                        </dd>
                                    </div>
                                </dl>
                                <p class="text-xs text-[var(--ui-ink-3)]">
                                    Sincronizada a
                                    {{ formatDate(item.synchronized_at) }}
                                </p>
                            </li>
                        </ul>
                        <div class="hidden overflow-x-auto md:block">
                            <div class="min-w-full">
                                <DataTable
                                    ><template #head>
                                        <th scope="col">Série</th>
                                        <th scope="col">Estado</th>
                                        <th
                                            scope="col"
                                            class="hidden sm:table-cell"
                                        >
                                            Método
                                        </th>
                                        <th scope="col" class="text-right">
                                            Próximo
                                        </th>
                                        <th scope="col" class="text-right">
                                            Disponíveis
                                        </th>
                                    </template>
                                    <tr
                                        v-for="fiscalSeries in series"
                                        :key="fiscalSeries.public_id"
                                    >
                                        <td>
                                            <p
                                                class="text-sm font-semibold whitespace-nowrap text-zinc-950 dark:text-white"
                                            >
                                                {{ fiscalSeries.series_code }}
                                            </p>
                                            <p
                                                class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                            >
                                                {{
                                                    fiscalSeries.document_type_label
                                                }}
                                                ·
                                                {{ fiscalSeries.series_year }}
                                            </p>
                                        </td>
                                        <td>
                                            <StatusBadge
                                                :label="
                                                    fiscalSeries.status_label
                                                "
                                                :tone="
                                                    seriesTone(
                                                        fiscalSeries.status,
                                                    )
                                                "
                                            />
                                        </td>
                                        <td
                                            class="hidden text-sm text-zinc-600 sm:table-cell dark:text-zinc-300"
                                        >
                                            <span class="font-mono text-xs">{{
                                                fiscalSeries.invoicing_method
                                            }}</span>
                                            <p
                                                class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                            >
                                                {{
                                                    fiscalSeries.contingency_label
                                                }}
                                            </p>
                                        </td>
                                        <td
                                            class="text-right numeric text-sm font-semibold text-zinc-900 dark:text-white"
                                        >
                                            {{ fiscalSeries.next_number }}
                                        </td>
                                        <td class="text-right">
                                            <p
                                                class="font-mono text-sm font-semibold text-zinc-900 dark:text-white"
                                            >
                                                {{
                                                    fiscalSeries.remaining_numbers
                                                }}
                                            </p>
                                            <p
                                                class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                            >
                                                sincronizada
                                                {{
                                                    formatDate(
                                                        fiscalSeries.synchronized_at,
                                                    )
                                                }}
                                            </p>
                                        </td>
                                    </tr>
                                </DataTable>
                            </div>
                        </div>
                    </div>
                    <div v-else class="px-6 py-14 text-center">
                        <DatabaseZap
                            class="mx-auto size-9 text-zinc-300 dark:text-zinc-600"
                            aria-hidden="true"
                        />
                        <h3
                            class="mt-4 text-sm font-semibold text-zinc-950 dark:text-white"
                        >
                            Nenhuma série sincronizada
                        </h3>
                        <p
                            class="mx-auto mt-1 max-w-md text-sm/6 text-[var(--ui-ink-3)]"
                        >
                            Verifique primeiro a ligação. Depois importe da AGT
                            as séries autorizadas para esta empresa.
                        </p>
                    </div>
                </section>

                <section
                    class="scroll-mt-24 overflow-hidden rounded-xl surface outline-none"
                    id="connection-history"
                    tabindex="-1"
                    v-show="area === 'connection-history'"
                >
                    <div
                        class="flex flex-col gap-3 border-b border-[var(--ui-hairline)] px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-7"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <Activity
                                    class="size-5 text-brand-700 dark:text-brand-300"
                                    aria-hidden="true"
                                />
                                <h2
                                    class="font-semibold text-zinc-950 dark:text-white"
                                >
                                    Histórico de verificações
                                </h2>
                            </div>
                            <p class="mt-1 text-sm/6 text-[var(--ui-ink-3)]">
                                Últimas verificações do ambiente de testes. As
                                credenciais e as chaves estão ocultas.
                            </p>
                        </div>
                    </div>
                    <div v-if="checks.length > 0">
                        <ul
                            role="list"
                            aria-label="Histórico de verificações"
                            class="divide-y divide-[var(--ui-hairline)] md:hidden"
                        >
                            <li
                                v-for="item in checks"
                                :key="item.public_id"
                                class="space-y-3 p-4 text-[0.8125rem]/5 [overflow-wrap:anywhere]"
                            >
                                <div
                                    class="flex flex-wrap items-start justify-between gap-2"
                                >
                                    <div>
                                        <h3 class="text-sm font-semibold">
                                            {{ item.operation_label }}
                                        </h3>
                                        <p class="mt-1 text-[var(--ui-ink-3)]">
                                            {{ formatDate(item.started_at)
                                            }}<template
                                                v-if="item.duration_ms !== null"
                                            >
                                                ·
                                                {{ item.duration_ms }}
                                                ms</template
                                            >
                                        </p>
                                    </div>
                                    <StatusBadge
                                        :label="item.status_label"
                                        :tone="statusTone(item.status)"
                                        :pulse="item.status === 'running'"
                                    />
                                </div>
                                <p>{{ item.safe_message }}</p>
                                <p
                                    v-if="item.error_codes.length"
                                    class="font-mono text-xs text-[var(--ui-critical)]"
                                >
                                    {{ item.error_codes.join(', ') }}
                                </p>
                                <dl
                                    class="flex flex-wrap gap-x-4 gap-y-1 text-xs"
                                >
                                    <div
                                        v-for="field in [
                                            {
                                                label: 'HTTP',
                                                value:
                                                    item.http_status ?? 'local',
                                            },
                                            {
                                                label: 'AGT',
                                                value: item.result_code ?? '—',
                                            },
                                            {
                                                label: 'REQ',
                                                value: item.request_fingerprint,
                                            },
                                        ]"
                                        :key="field.label"
                                        class="flex gap-1"
                                    >
                                        <template v-if="field.value"
                                            ><dt class="text-[var(--ui-ink-3)]">
                                                {{ field.label }}
                                            </dt>
                                            <dd class="font-mono">
                                                {{ field.value }}
                                            </dd></template
                                        >
                                    </div>
                                </dl>
                            </li>
                        </ul>
                        <DataTable class="hidden md:block"
                            ><template #head>
                                <th>Verificação</th>
                                <th>Resultado</th>
                                <th>Prova técnica</th>
                                <th class="text-right">Duração</th>
                            </template>
                            <tr v-for="check in checks" :key="check.public_id">
                                <td class="align-top">
                                    <p
                                        class="text-sm font-semibold whitespace-nowrap text-zinc-900 dark:text-white"
                                    >
                                        {{ check.operation_label }}
                                    </p>
                                    <p
                                        class="mt-1 flex items-center gap-1.5 text-xs whitespace-nowrap text-[var(--ui-ink-3)]"
                                    >
                                        <Clock3
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        {{ formatDate(check.started_at) }}
                                    </p>
                                </td>
                                <td class="align-top">
                                    <StatusBadge
                                        :label="check.status_label"
                                        :tone="statusTone(check.status)"
                                        :pulse="check.status === 'running'"
                                    />
                                    <p
                                        class="mt-2 max-w-sm text-xs/5 text-[var(--ui-ink-3)]"
                                    >
                                        {{ check.safe_message }}
                                    </p>
                                    <p
                                        v-if="check.error_codes.length > 0"
                                        class="mt-1 font-mono text-xs text-rose-600 dark:text-rose-400"
                                    >
                                        {{ check.error_codes.join(', ') }}
                                    </p>
                                </td>
                                <td class="align-top">
                                    <dl
                                        class="space-y-1 font-mono text-xs text-[var(--ui-ink-3)]"
                                    >
                                        <div class="flex gap-2">
                                            <dt>HTTP</dt>
                                            <dd
                                                class="text-zinc-900 dark:text-white"
                                            >
                                                {{
                                                    check.http_status ?? 'local'
                                                }}
                                            </dd>
                                        </div>
                                        <div class="flex gap-2">
                                            <dt>AGT</dt>
                                            <dd
                                                class="text-zinc-900 dark:text-white"
                                            >
                                                {{ check.result_code ?? '—' }}
                                            </dd>
                                        </div>
                                        <div
                                            v-if="check.request_fingerprint"
                                            class="flex gap-2"
                                        >
                                            <dt>REQ</dt>
                                            <dd>
                                                {{ check.request_fingerprint }}
                                            </dd>
                                        </div>
                                    </dl>
                                </td>
                                <td
                                    class="text-right align-top text-sm whitespace-nowrap text-zinc-600 dark:text-zinc-300"
                                >
                                    {{
                                        check.duration_ms === null
                                            ? '—'
                                            : String(check.duration_ms) + ' ms'
                                    }}
                                </td>
                            </tr>
                        </DataTable>
                    </div>
                    <div v-else class="px-6 py-14 text-center">
                        <Landmark
                            class="mx-auto size-8 text-zinc-300 dark:text-zinc-600"
                            aria-hidden="true"
                        />
                        <h3
                            class="mt-4 text-sm font-semibold text-zinc-900 dark:text-white"
                        >
                            Nenhuma verificação executada
                        </h3>
                        <p
                            class="mx-auto mt-1 max-w-md text-sm/6 text-[var(--ui-ink-3)]"
                        >
                            Conclua os requisitos locais. O primeiro teste
                            criará uma evidência segura desta ligação.
                        </p>
                    </div>
                </section>
            </div>
        </div></AppLayout
    >
</template>
