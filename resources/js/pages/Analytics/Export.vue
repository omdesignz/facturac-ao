<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    ChevronDown,
    Download,
    FileSpreadsheet,
    LoaderCircle,
    Save,
    Trash2,
    SlidersHorizontal,
    History,
    Plus,
    LockKeyhole,
    Bookmark,
    Columns3,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onMounted,
    onUnmounted,
    reactive,
    ref,
    watch,
} from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FormField from '@/components/FormField.vue';
import PeriodShortcuts from '@/components/PeriodShortcuts.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import TransactionReportActions from '@/components/TransactionReportActions.vue';
import TransactionReportPreview from '@/components/TransactionReportPreview.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { displayDate, isIsoDate } from '@/lib/dates';
import { download, file, history, preview } from '@/routes/transaction-reports';

interface ExportStatus {
    id: string;
    title: string;
    status: 'queued' | 'processing' | 'ready' | 'failed' | 'expired';
    processed: number;
    total: number;
    failure: string | null;
    created_at: string;
    expires_at: string;
}
interface Option {
    value: string;
    label: string;
}
interface Column {
    label: string;
    format: string;
    width: number;
}
interface Filters {
    title: string;
    from: string | null;
    to: string | null;
    columns: string[];
    types: string[];
    statuses: string[];
    establishment: string;
    customer: string;
    currency: string;
    payment_method: string;
    include_lines: boolean;
    include_payments: boolean;
}
interface Preset {
    name: string;
    columns: string[];
    types: string[];
    include_lines: boolean;
    include_payments: boolean;
}
const props = defineProps<{
    filters: Partial<Filters>;
    columns: Record<string, Column>;
    types: Option[];
    statuses: Option[];
    establishments: Option[];
    paymentMethods: Option[];
    companyName: string;
    today: string;
    preferencesKey: string;
    maxDocuments: number;
    exports: ExportStatus[];
}>();
const form = reactive<Filters>({
    title: 'Relatório de transacções',
    from: null,
    to: null,
    ...props.filters,
    columns: [...(props.filters.columns ?? [])],
    types: [...(props.filters.types ?? [])],
    statuses: [...(props.filters.statuses ?? [])],
    establishment: props.filters.establishment ?? '',
    customer: props.filters.customer ?? '',
    currency: props.filters.currency ?? '',
    payment_method: props.filters.payment_method ?? '',
    include_lines: Number(props.filters.include_lines) === 1,
    include_payments: Number(props.filters.include_payments) === 1,
});
const exports = ref<ExportStatus[]>(props.exports);
const historyError = ref('');
let pollTimer: ReturnType<typeof setTimeout> | undefined;
let disposed = false;
const statusLabels = {
    queued: 'Em fila',
    processing: 'A preparar',
    ready: 'Pronto para descarregar',
    failed: 'Não concluído',
    expired: 'Expirado',
};
function dateTime(value: string): string {
    return new Intl.DateTimeFormat('pt-AO', {
        dateStyle: 'short',
        timeStyle: 'short',
        timeZone: 'Africa/Luanda',
    }).format(new Date(value));
}
function schedulePoll(delay = 5000): void {
    clearTimeout(pollTimer);

    if (
        !disposed &&
        exports.value.some((item) =>
            ['queued', 'processing'].includes(item.status),
        )
    ) {
        pollTimer = setTimeout(refreshExports, delay);
    }
}
async function refreshExports(): Promise<void> {
    try {
        const response = await fetch(history.url(), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (
            !response.ok ||
            !(response.headers.get('content-type') ?? '').includes(
                'application/json',
            )
        ) {
            throw new Error('Unable to refresh exports');
        }

        const data: ExportStatus[] = await response.json();

        if (disposed) {
            return;
        }

        exports.value = data;
        historyError.value = '';
        schedulePoll();
    } catch {
        if (disposed) {
            return;
        }

        historyError.value =
            'Não foi possível actualizar o estado. Pode voltar a esta página para consultar os relatórios.';
        schedulePoll(30000);
    }
}
onUnmounted(() => {
    disposed = true;
    clearTimeout(pollTimer);
});
const requiredColumns = ['document_no', 'document_date', 'currency_code'];
const busy = ref<'preview' | 'download' | null>(null);
const errors = ref<string[]>([]);
const notice = ref('');
const result = ref<{
    count: number;
    rows: Record<string, string | number | null>[];
} | null>(null);
const modelMessage = ref('');
const section = ref<'filters' | 'columns'>('filters');
const tools = ref<'models' | 'history' | null>(null);
const extraFilters = computed(
    () =>
        [
            form.currency,
            form.payment_method,
            form.establishment,
            ...form.statuses,
        ].filter(Boolean).length,
);
const advanced = ref(extraFilters.value > 0);
const showingPreview = ref(false);
const reportHeading = ref<HTMLElement | null>(null);
const tabs = computed<
    { value: 'columns' | 'filters'; label: string; count?: number }[]
>(() => [
    { value: 'filters', label: 'Filtros' },
    { value: 'columns', label: 'Colunas e folhas', count: form.columns.length },
]);
const templates = [
    {
        key: 'sales',
        name: 'Vendas e notas',
        detail: 'Facturas, talões e notas de crédito ou débito.',
    },
    {
        key: 'payments',
        name: 'Pagamentos',
        detail: 'Facturas-recibo, talões e recibos.',
    },
    {
        key: 'complete',
        name: 'Relatório completo',
        detail: 'Todos os tipos, colunas e folhas.',
    },
] as const;
const columnToAdd = ref('');
const sheetNames = computed(() => [
    'Resumo',
    'Transacções',
    'Por mês',
    ...(form.include_lines ? ['Artigos'] : []),
    ...(form.include_payments ? ['Liquidações'] : []),
]);
const sheetCount = computed(() => sheetNames.value.length);
const extraSummary = computed(() =>
    [
        props.establishments.find((item) => item.value === form.establishment)
            ?.label,
        props.paymentMethods.find((item) => item.value === form.payment_method)
            ?.label,
        form.currency,
        ...props.statuses
            .filter((status) => form.statuses.includes(status.value))
            .map((status) => status.label),
    ]
        .filter(Boolean)
        .join(' · '),
);
const queuedCount = computed(
    () =>
        exports.value.filter((entry) =>
            ['queued', 'processing'].includes(entry.status),
        ).length,
);
const removing = ref<string | null>(null);
watch(tools, () => {
    modelMessage.value = '';
    removing.value = null;
});
watch(
    () => form.columns,
    () => {
        columnToAdd.value = '';
    },
);
const selection = computed(() =>
    form.types.length ? form.types.join(' · ') : 'Todos os tipos',
);
const dateError = computed(() => {
    if (
        !form.from ||
        !form.to ||
        !isIsoDate(form.from) ||
        !isIsoDate(form.to)
    ) {
        return 'Indique as duas datas do período.';
    }

    return form.from > form.to
        ? 'A data final não pode ser anterior à inicial.'
        : '';
});
const currencyError = computed(() =>
    form.currency && !/^[A-Z]{3}$/.test(form.currency)
        ? 'Introduza as três letras da moeda.'
        : '',
);
const incomplete = computed(() =>
    Boolean(!form.title.trim() || dateError.value || currencyError.value),
);
function chooseDates(from: string, to: string): void {
    form.from = from;
    form.to = to;
}
function clearMore(): void {
    form.currency = '';
    form.establishment = '';
    form.statuses = [];
    form.payment_method = '';
}
function resetFilters(): void {
    form.customer = '';
    form.types = [];
    clearMore();
    chooseDates(
        props.filters.from ?? props.today.slice(0, 7) + '-01',
        props.filters.to ?? props.today,
    );
    advanced.value = false;
}
function revealReport(): void {
    void nextTick(() => {
        reportHeading.value?.focus({ preventScroll: true });
        reportHeading.value?.scrollIntoView({ block: 'start' });
    });
}
function editFilters(): void {
    section.value = 'filters';
    showingPreview.value = false;
    revealReport();
}
function addColumn(key: string): void {
    if (!Object.hasOwn(props.columns, key) || form.columns.includes(key)) {
        return;
    }

    form.columns.push(key);
}
function removeColumn(key: string): void {
    if (requiredColumns.includes(key)) {
        return;
    }

    form.columns = form.columns.filter((item) => item !== key);
}
const presets = ref<Preset[]>([]);
const presetName = ref('');
const selectedPreset = ref('');
const existingModel = computed(() =>
    presets.value.some((entry) => entry.name === presetName.value.trim()),
);
const availableColumns = computed(() =>
    Object.keys(props.columns).filter((key) => !form.columns.includes(key)),
);
const tooMany = computed(
    () => result.value !== null && result.value.count > props.maxDocuments,
);
const allEstablishments = computed(() => [
    { value: '', label: 'Todos os estabelecimentos' },
    ...props.establishments,
]);
const allMethods = computed(() => [
    { value: '', label: 'Todos os meios' },
    ...props.paymentMethods,
]);
watch(
    form,
    () => {
        result.value = null;
        showingPreview.value = false;
        errors.value = [];
        notice.value = '';
    },
    { deep: true },
);

onMounted(() => {
    schedulePoll();

    try {
        const saved: unknown = JSON.parse(
            localStorage.getItem(props.preferencesKey) ?? '[]',
        );

        if (Array.isArray(saved)) {
            presets.value = saved
                .filter(
                    (entry): entry is Preset =>
                        entry &&
                        typeof entry.name === 'string' &&
                        entry.name.trim().length > 0 &&
                        entry.name.length <= 60 &&
                        Array.isArray(entry.columns) &&
                        new Set(entry.columns).size === entry.columns.length &&
                        requiredColumns.every((key) =>
                            entry.columns.includes(key),
                        ) &&
                        entry.columns.every(
                            (key: unknown) =>
                                typeof key === 'string' &&
                                Object.hasOwn(props.columns, key),
                        ) &&
                        Array.isArray(entry.types) &&
                        new Set(entry.types).size === entry.types.length &&
                        entry.types.every((key: unknown) =>
                            props.types.some((type) => type.value === key),
                        ) &&
                        typeof entry.include_lines === 'boolean' &&
                        typeof entry.include_payments === 'boolean',
                )
                .slice(0, 10);
        }
    } catch {
        presets.value = [];
    }
});

function moveColumn(index: number, offset: number): void {
    const next = index + offset;

    if (next < 0 || next >= form.columns.length) {
        return;
    }

    [form.columns[index], form.columns[next]] = [
        form.columns[next],
        form.columns[index],
    ];
}
function savePreset(): void {
    const name = presetName.value.trim();

    if (!name) {
        modelMessage.value = 'Dê um nome ao modelo.';

        return;
    }

    const remaining = presets.value.filter((preset) => preset.name !== name);

    if (remaining.length >= 10) {
        modelMessage.value = 'Pode guardar até 10 modelos neste navegador.';

        return;
    }

    const next = [
        ...remaining,
        {
            name,
            columns: [...form.columns],
            types: [...form.types],
            include_lines: form.include_lines,
            include_payments: form.include_payments,
        },
    ];

    try {
        localStorage.setItem(props.preferencesKey, JSON.stringify(next));
        presets.value = next;
        selectedPreset.value = name;
        modelMessage.value = 'Modelo guardado neste navegador.';
    } catch {
        modelMessage.value = 'O navegador não permitiu guardar o modelo.';
    }
}
function loadPreset(name: string): void {
    const preset = presets.value.find((item) => item.name === name);

    if (!preset) {
        return;
    }

    form.columns = [...preset.columns];
    form.types = [...preset.types];
    form.include_lines = preset.include_lines;
    form.include_payments = preset.include_payments;
    presetName.value = preset.name;
    modelMessage.value = '';
    selectedPreset.value = preset.name;
    tools.value = null;
    showingPreview.value = false;
}
function removePreset(): void {
    const next = presets.value.filter(
        (item) => item.name !== selectedPreset.value,
    );

    try {
        localStorage.setItem(props.preferencesKey, JSON.stringify(next));
        presets.value = next;
        removing.value = null;
        selectedPreset.value = '';
        presetName.value = '';
        modelMessage.value = 'Modelo removido deste navegador.';
    } catch {
        modelMessage.value = 'Não foi possível remover o modelo.';
    }
}
function preset(kind: 'sales' | 'payments' | 'complete'): void {
    selectedPreset.value = '';
    presetName.value = '';
    form.types =
        kind === 'sales'
            ? ['FT', 'FR', 'TV', 'GF', 'ND', 'NC']
            : kind === 'payments'
              ? ['FR', 'TV', 'RG']
              : [];
    form.columns =
        kind === 'complete'
            ? Object.keys(props.columns)
            : kind === 'payments'
              ? [
                    'document_no',
                    'document_date',
                    'customer_name',
                    'currency_code',
                    'received',
                    'payment_method',
                    'payment_date',
                ]
              : [...(props.filters.columns ?? requiredColumns)];
    form.include_lines = kind === 'complete';
    form.include_payments = kind !== 'sales';
}
function exportPayload() {
    return {
        ...form,
        include_lines: form.include_lines ? 1 : 0,
        include_payments: form.include_payments ? 1 : 0,
    };
}
async function run(action: 'preview' | 'download'): Promise<void> {
    if (
        busy.value ||
        incomplete.value ||
        (action === 'download' && tooMany.value)
    ) {
        return;
    }

    busy.value = action;
    errors.value = [];
    notice.value = '';

    try {
        const query = exportPayload();
        const requested = JSON.stringify(query);
        const token = document.cookie
            .split('; ')
            .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
            ?.slice('XSRF-TOKEN='.length);
        const response = await fetch(
            action === 'preview' ? preview.url({ query }) : download.url(),
            action === 'preview'
                ? {
                      headers: { Accept: 'application/json' },
                      credentials: 'same-origin',
                  }
                : {
                      method: 'POST',
                      credentials: 'same-origin',
                      headers: {
                          Accept: 'application/json',
                          'Content-Type': 'application/json',
                          'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
                      },
                      body: requested,
                  },
        );

        if (disposed) {
            return;
        }

        if (!response.ok) {
            if (response.status === 422) {
                const payload = await response.json();
                errors.value = Object.values(
                    payload.errors ?? {},
                ).flat() as string[];
            } else {
                errors.value = [
                    response.status === 429
                        ? 'Aguarde um momento antes de voltar a exportar.'
                        : 'Não foi possível preparar o relatório. Verifique a sessão e tente novamente.',
                ];
            }

            return;
        }

        if (response.status === 202) {
            const queued: ExportStatus = await response.json();
            exports.value = [
                queued,
                ...exports.value.filter((item) => item.id !== queued.id),
            ].slice(0, 30);
            notice.value =
                'O relatório está em preparação. Pode sair desta página e voltar mais tarde para o descarregar.';
            tools.value = 'history';
            schedulePoll();
        } else if (action === 'preview') {
            if (
                !(response.headers.get('content-type') ?? '').includes(
                    'application/json',
                )
            ) {
                throw new Error('Sessão expirada');
            }

            const rows = await response.json();

            if (disposed || requested !== JSON.stringify(exportPayload())) {
                return;
            }

            result.value = rows;
            showingPreview.value = true;
            revealReport();
        } else {
            if (
                !(response.headers.get('content-type') ?? '').includes(
                    'spreadsheetml',
                )
            ) {
                throw new Error('Sessão expirada');
            }

            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = `transaccoes-${query.from}-${query.to}.xlsx`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            notice.value =
                'O ficheiro Excel está pronto. Consulte os downloads do navegador.';
        }
    } catch {
        errors.value = [
            'Não foi possível descarregar os dados. Verifique a ligação e a sessão e tente novamente.',
        ];
    } finally {
        busy.value = null;
    }
}
</script>
<template>
    <AppLayout>
        <Head title="Exportar transacções" />
        <div
            ref="reportHeading"
            tabindex="-1"
            class="mx-auto w-full max-w-[96rem] scroll-mt-20 text-[var(--ui-ink)] outline-none"
        >
            <TitleBar register section="Análises" title="Exportar transacções">
                <template #actions>
                    <AppButton
                        @click="tools = 'models'"
                        :disabled="!!busy"
                        aria-label="Modelos de relatório"
                        ><Bookmark
                            class="size-4"
                            aria-hidden="true"
                        />Modelos</AppButton
                    >
                    <AppButton
                        v-if="exports.length"
                        @click="tools = 'history'"
                        aria-label="Ver relatórios em segundo plano"
                        ><History class="size-4" aria-hidden="true" />Histórico
                        <span
                            v-if="queuedCount"
                            class="rounded-md bg-[var(--ui-gold-wash)] px-1 text-[var(--ui-gold-ink)]"
                            >{{ queuedCount }}</span
                        ></AppButton
                    >
                </template>
            </TitleBar>
            <div class="px-4 pb-6 sm:px-6 lg:px-8">
                <form novalidate @submit.prevent="run('preview')">
                    <template v-if="result && showingPreview">
                        <section class="min-w-0">
                            <div
                                class="flex flex-wrap items-center justify-between gap-3"
                            >
                                <div class="min-w-0">
                                    <h2
                                        class="flex items-center gap-2 text-base font-semibold [overflow-wrap:anywhere]"
                                    >
                                        <FileSpreadsheet
                                            class="size-5 shrink-0 text-[var(--ui-positive)]"
                                            aria-hidden="true"
                                        />{{ form.title }}
                                    </h2>
                                    <p
                                        v-if="form.from && form.to"
                                        class="hint mt-1.5"
                                    >
                                        {{ displayDate(form.from) }} –
                                        {{ displayDate(form.to) }} ·
                                        {{ form.columns.length }} colunas ·
                                        {{ sheetCount }} folhas
                                    </p>
                                </div>
                                <div class="space-y-3 max-sm:w-full">
                                    <TransactionReportActions
                                        :errors="errors"
                                        :notice="notice"
                                        :incomplete="incomplete"
                                        :busy="busy"
                                        :too-many="tooMany"
                                        :showing-preview="showingPreview"
                                        @edit="editFilters"
                                        @download="run('download')"
                                    />
                                </div>
                            </div>
                            <TransactionReportPreview
                                :result="result"
                                :columns="columns"
                                :selected="form.columns"
                            />
                        </section>
                    </template>
                    <fieldset
                        v-else
                        :disabled="busy !== null"
                        class="grid min-w-0 gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:gap-6 xl:grid-cols-[minmax(0,1fr)_22rem] xl:gap-8"
                    >
                        <legend class="sr-only">Configurar exportação</legend>
                        <div class="@container min-w-0">
                            <section class="min-w-0">
                                <div
                                    class="border-b border-[var(--ui-hairline)]"
                                >
                                    <FilterTabs
                                        v-model="section"
                                        :options="tabs"
                                        label="Configurar relatório"
                                    />
                                </div>
                                <div
                                    v-if="section === 'filters'"
                                    class="space-y-5 pt-5"
                                >
                                    <fieldset class="space-y-3">
                                        <legend class="sr-only">
                                            Período de emissão
                                        </legend>
                                        <div
                                            class="flex flex-wrap items-center justify-between gap-2"
                                        >
                                            <h2
                                                class="text-[0.9375rem] font-semibold"
                                            >
                                                Período de emissão
                                            </h2>
                                            <PeriodShortcuts
                                                :today="today"
                                                :start="form.from"
                                                :end="form.to"
                                                @select="chooseDates"
                                                fiscal-year
                                                class="max-sm:gap-1 max-sm:[&>button]:px-2 max-sm:[&>button]:text-xs"
                                            />
                                        </div>
                                        <div
                                            class="grid gap-3 @min-[22rem]:grid-cols-2"
                                        >
                                            <FormField
                                                for="report-from"
                                                label="Data inicial"
                                            >
                                                <DateInput
                                                    id="report-from"
                                                    v-model="form.from"
                                                    :clearable="false"
                                                    required
                                                />
                                            </FormField>
                                            <FormField
                                                for="report-to"
                                                label="Data final"
                                                :error="dateError"
                                                error-id="period-error"
                                            >
                                                <DateInput
                                                    id="report-to"
                                                    v-model="form.to"
                                                    :min-date="
                                                        form.from ?? undefined
                                                    "
                                                    :clearable="false"
                                                    required
                                                    :invalid="!!dateError"
                                                    :describedby="
                                                        dateError
                                                            ? 'period-error'
                                                            : undefined
                                                    "
                                                />
                                            </FormField>
                                        </div>
                                    </fieldset>
                                    <FormField
                                        for="report-customer"
                                        label="Cliente ou NIF"
                                    >
                                        <input
                                            id="report-customer"
                                            v-model="form.customer"
                                            class="form-input"
                                            maxlength="100"
                                            placeholder="Todos os clientes"
                                        />
                                    </FormField>
                                    <fieldset
                                        class="border-t border-[var(--ui-hairline)] pt-4"
                                    >
                                        <legend class="sr-only">
                                            Tipos de documento
                                        </legend>
                                        <div
                                            class="flex flex-wrap items-center justify-between gap-2"
                                        >
                                            <h2
                                                class="text-[0.9375rem] font-semibold"
                                            >
                                                Tipos de documento
                                            </h2>
                                            <button
                                                v-if="form.types.length"
                                                class="inline-flex min-h-8 items-center rounded-md px-1 text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] focus-ring hover:underline"
                                                type="button"
                                                @click="form.types = []"
                                            >
                                                Incluir todos
                                            </button>
                                            <p v-else class="hint">
                                                Todos incluídos
                                            </p>
                                        </div>
                                        <div class="option-grid mt-2">
                                            <label
                                                v-for="type in types"
                                                :key="type.value"
                                                class="check-option"
                                                ><input
                                                    v-model="form.types"
                                                    type="checkbox"
                                                    class="form-checkbox"
                                                    :value="type.value"
                                                /><span
                                                    >{{ type.label }}
                                                    <span
                                                        class="ms-0.5 text-xs text-[var(--ui-ink-3)]"
                                                        >{{ type.value }}</span
                                                    ></span
                                                ></label
                                            >
                                        </div>
                                        <p class="hint mt-2">
                                            Só entram documentos emitidos.
                                            Rascunhos, orçamentos e guias de
                                            transporte ficam de fora.
                                        </p>
                                    </fieldset>
                                    <div
                                        class="border-t border-[var(--ui-hairline)] pt-3"
                                    >
                                        <div
                                            class="flex items-center justify-between gap-2"
                                        >
                                            <button
                                                type="button"
                                                @click="advanced = !advanced"
                                                aria-controls="extra-filters"
                                                :aria-expanded="advanced"
                                                class="-ms-1 inline-flex min-h-10 items-center gap-2 rounded-lg px-1 text-[0.84375rem] font-semibold focus-ring"
                                            >
                                                <SlidersHorizontal
                                                    class="size-4 text-[var(--ui-ink-3)]"
                                                    aria-hidden="true"
                                                />Mais filtros
                                                <span
                                                    v-if="extraFilters"
                                                    class="inline-flex min-w-5 justify-center rounded-md bg-[var(--ui-gold-wash)] px-1 py-0.5 text-xs text-[var(--ui-gold-ink)]"
                                                    >{{ extraFilters }}</span
                                                ><ChevronDown
                                                    class="size-4"
                                                    :class="{
                                                        'rotate-180': advanced,
                                                    }"
                                                    aria-hidden="true"
                                                />
                                            </button>
                                            <AppButton
                                                size="sm"
                                                variant="quiet"
                                                @click="resetFilters"
                                                >Repor filtros</AppButton
                                            >
                                        </div>
                                        <div
                                            id="extra-filters"
                                            v-show="advanced"
                                            class="mt-4 grid gap-4 @min-[30rem]:grid-cols-2"
                                        >
                                            <FormField
                                                for="report-establishment"
                                                label="Estabelecimento"
                                            >
                                                <SelectInput
                                                    id="report-establishment"
                                                    v-model="form.establishment"
                                                    :options="allEstablishments"
                                                />
                                            </FormField>
                                            <FormField
                                                for="report-method"
                                                label="Meio de pagamento"
                                                ><SelectInput
                                                    id="report-method"
                                                    v-model="
                                                        form.payment_method
                                                    "
                                                    :options="allMethods"
                                            /></FormField>
                                            <FormField
                                                for="report-currency"
                                                label="Moeda"
                                                :error="currencyError"
                                                error-id="currency-error"
                                                ><input
                                                    id="report-currency"
                                                    :value="form.currency"
                                                    class="form-input"
                                                    :aria-invalid="
                                                        !!currencyError
                                                    "
                                                    :aria-describedby="
                                                        currencyError
                                                            ? 'currency-error'
                                                            : undefined
                                                    "
                                                    maxlength="3"
                                                    placeholder="Todas · AOA, USD, EUR…"
                                                    @input="
                                                        form.currency = (
                                                            $event.target as HTMLInputElement
                                                        ).value.toUpperCase()
                                                    "
                                            /></FormField>
                                            <fieldset class="col-span-full">
                                                <legend class="field-label">
                                                    Estado do documento
                                                    <span
                                                        class="font-normal text-[var(--ui-ink-3)]"
                                                        v-if="
                                                            !form.statuses
                                                                .length
                                                        "
                                                        >· Todos incluídos</span
                                                    >
                                                </legend>
                                                <div class="option-grid mt-2">
                                                    <label
                                                        v-for="status in statuses"
                                                        :key="status.value"
                                                        class="check-option"
                                                        ><input
                                                            v-model="
                                                                form.statuses
                                                            "
                                                            type="checkbox"
                                                            class="form-checkbox"
                                                            :value="
                                                                status.value
                                                            "
                                                        />{{
                                                            status.label
                                                        }}</label
                                                    >
                                                </div>
                                            </fieldset>
                                        </div>
                                        <p
                                            v-if="!advanced && extraFilters"
                                            class="hint"
                                        >
                                            {{ extraSummary }}
                                        </p>
                                    </div>
                                </div>
                                <div v-else class="space-y-5 pt-5">
                                    <fieldset>
                                        <legend
                                            class="text-[0.9375rem] font-semibold"
                                        >
                                            Folhas adicionais
                                        </legend>
                                        <div class="mt-2">
                                            <label class="check-option"
                                                ><input
                                                    v-model="form.include_lines"
                                                    type="checkbox"
                                                    class="form-checkbox"
                                                />Artigos, quantidades,
                                                descontos e impostos</label
                                            >
                                            <label class="check-option"
                                                ><input
                                                    v-model="
                                                        form.include_payments
                                                    "
                                                    type="checkbox"
                                                    class="form-checkbox"
                                                />Liquidações e documentos de
                                                origem</label
                                            >
                                        </div>
                                    </fieldset>
                                    <div
                                        class="border-t border-[var(--ui-hairline)] pt-5"
                                    >
                                        <h2
                                            class="text-[0.9375rem] font-semibold"
                                        >
                                            Ordem das colunas
                                        </h2>
                                        <p class="hint mt-1.5">
                                            Use as setas para mudar a posição.
                                            Documento, Data e Moeda são
                                            obrigatórias.
                                        </p>
                                        <div
                                            class="mt-4 flex flex-wrap items-center gap-2"
                                            v-if="availableColumns.length"
                                        >
                                            <SelectInput
                                                v-model="columnToAdd"
                                                class="min-w-0 flex-1"
                                                :options="
                                                    availableColumns.map(
                                                        (key) => ({
                                                            value: key,
                                                            label: columns[key]
                                                                .label,
                                                        }),
                                                    )
                                                "
                                                placeholder="Escolher uma coluna"
                                                aria-label="Colunas disponíveis"
                                            />
                                            <AppButton
                                                :disabled="!columnToAdd"
                                                @click="
                                                    addColumn(columnToAdd);
                                                    columnToAdd = '';
                                                "
                                                ><Plus
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />Adicionar</AppButton
                                            >
                                        </div>
                                        <p v-else class="hint mt-3">
                                            Todas as colunas estão incluídas.
                                        </p>
                                        <ol
                                            class="mt-4 divide-y divide-[var(--ui-hairline)] border-y border-[var(--ui-hairline)]"
                                        >
                                            <li
                                                v-for="(
                                                    key, index
                                                ) in form.columns"
                                                :key="key"
                                                class="flex items-center gap-1 py-1.5 sm:gap-2"
                                            >
                                                <span
                                                    class="w-6 shrink-0 text-xs text-[var(--ui-ink-3)] tabular-nums"
                                                    >{{ index + 1 }}</span
                                                >
                                                <span
                                                    class="min-w-0 flex-1 text-[0.84375rem] font-medium [overflow-wrap:anywhere]"
                                                    >{{
                                                        columns[key].label
                                                    }}</span
                                                >
                                                <button
                                                    class="icon-button"
                                                    type="button"
                                                    :disabled="index === 0"
                                                    :aria-label="
                                                        'Subir ' +
                                                        columns[key].label
                                                    "
                                                    @click="
                                                        moveColumn(index, -1)
                                                    "
                                                >
                                                    <ArrowUp
                                                        class="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </button>
                                                <button
                                                    class="icon-button"
                                                    type="button"
                                                    :disabled="
                                                        index ===
                                                        form.columns.length - 1
                                                    "
                                                    :aria-label="
                                                        'Descer ' +
                                                        columns[key].label
                                                    "
                                                    @click="
                                                        moveColumn(index, 1)
                                                    "
                                                >
                                                    <ArrowDown
                                                        class="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </button>
                                                <button
                                                    type="button"
                                                    class="icon-button enabled:hover:text-[var(--ui-critical)]"
                                                    :disabled="
                                                        requiredColumns.includes(
                                                            key,
                                                        )
                                                    "
                                                    :aria-label="
                                                        (requiredColumns.includes(
                                                            key,
                                                        )
                                                            ? 'Coluna obrigatória '
                                                            : 'Remover ') +
                                                        columns[key].label
                                                    "
                                                    @click="removeColumn(key)"
                                                >
                                                    <LockKeyhole
                                                        v-if="
                                                            requiredColumns.includes(
                                                                key,
                                                            )
                                                        "
                                                        class="size-3.5"
                                                        aria-hidden="true"
                                                    /><Trash2
                                                        v-else
                                                        class="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </button>
                                            </li>
                                        </ol>
                                    </div>
                                </div>
                            </section>
                        </div>
                        <aside
                            aria-label="Ficheiro a exportar"
                            class="contents lg:sticky lg:top-24 lg:block lg:min-w-0 lg:self-start lg:rounded-2xl lg:bg-[var(--surface-raised)] lg:shadow-[var(--ui-card-shadow)] [@media(max-height:44rem)]:static"
                        >
                            <div
                                class="p-4 max-lg:rounded-2xl max-lg:shadow-[var(--ui-card-shadow)] sm:p-5"
                            >
                                <div class="flex items-center gap-3">
                                    <div
                                        class="grid size-11 shrink-0 place-items-center rounded-xl bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]"
                                    >
                                        <FileSpreadsheet
                                            class="size-[1.375rem]"
                                            aria-hidden="true"
                                        />
                                    </div>
                                    <div class="min-w-0">
                                        <h2
                                            class="text-[0.9375rem] font-semibold"
                                        >
                                            Excel
                                            <span
                                                class="ms-1 text-[0.8125rem] font-medium text-[var(--ui-ink-3)]"
                                                >.xlsx</span
                                            >
                                        </h2>
                                        <p
                                            class="hint [overflow-wrap:anywhere]"
                                        >
                                            {{ companyName }}
                                        </p>
                                    </div>
                                </div>
                                <FormField
                                    class="mt-5"
                                    for="report-title"
                                    label="Título do relatório"
                                    :error="
                                        form.title.trim()
                                            ? ''
                                            : 'Indique um título.'
                                    "
                                    error-id="title-error"
                                >
                                    <input
                                        id="report-title"
                                        v-model="form.title"
                                        class="form-input"
                                        maxlength="100"
                                        :aria-invalid="!form.title.trim()"
                                        :aria-describedby="
                                            form.title.trim()
                                                ? undefined
                                                : 'title-error'
                                        "
                                        required
                                    />
                                </FormField>
                                <dl
                                    class="mt-5 space-y-3 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    <div
                                        class="flex items-baseline justify-between gap-3"
                                    >
                                        <dt>Emissão</dt>
                                        <dd
                                            class="text-end font-[550] text-[var(--ui-ink)]"
                                        >
                                            {{
                                                !dateError &&
                                                form.from &&
                                                form.to
                                                    ? displayDate(form.from) +
                                                      ' – ' +
                                                      displayDate(form.to)
                                                    : 'Rever datas'
                                            }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex items-baseline justify-between gap-3"
                                    >
                                        <dt>Documentos</dt>
                                        <dd
                                            class="text-end font-[550] text-[var(--ui-ink)]"
                                        >
                                            {{ selection }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex items-baseline justify-between gap-3"
                                    >
                                        <dt>Estrutura</dt>
                                        <dd
                                            class="text-end font-[550] text-[var(--ui-ink)]"
                                        >
                                            {{ form.columns.length }} colunas ·
                                            {{ sheetCount }} folhas
                                        </dd>
                                    </div>
                                </dl>
                                <div
                                    class="my-4 flex flex-wrap gap-1.5"
                                    aria-label="Folhas do livro"
                                >
                                    <span
                                        v-for="sheet in sheetNames"
                                        :key="sheet"
                                        class="inline-flex items-center gap-1.5 rounded-md bg-[var(--ui-wash)] px-2 py-1 text-xs font-medium text-[var(--ui-ink-2)]"
                                        ><Columns3
                                            class="size-3"
                                            aria-hidden="true"
                                        />{{ sheet }}</span
                                    >
                                </div>
                                <p class="hint">
                                    Cada moeda aparece em separado. Os saldos
                                    são os da data da exportação.
                                </p>
                                <p class="hint mt-2 lg:hidden">
                                    Até
                                    {{ maxDocuments.toLocaleString('pt-AO') }}
                                    documentos e 20 000 linhas por folha de
                                    detalhe.
                                </p>
                            </div>
                            <div
                                class="space-y-3 border-[var(--ui-hairline)] bg-[var(--surface-raised)] py-3 max-lg:sticky max-lg:bottom-[calc(4rem+env(safe-area-inset-bottom))] max-lg:z-20 max-lg:border-t lg:rounded-b-2xl lg:border-t lg:px-5 lg:py-4"
                            >
                                <TransactionReportActions
                                    :errors="errors"
                                    :notice="notice"
                                    :incomplete="incomplete"
                                    :busy="busy"
                                    :too-many="tooMany"
                                    :showing-preview="showingPreview"
                                    @edit="editFilters"
                                    @download="run('download')"
                                />
                                <p class="hint max-lg:sr-only">
                                    Até
                                    {{ maxDocuments.toLocaleString('pt-AO') }}
                                    documentos e 20 000 linhas por folha de
                                    detalhe.
                                </p>
                            </div>
                        </aside>
                    </fieldset>
                </form>
                <RecordDialog
                    :open="tools === 'models'"
                    title="Modelos de relatório"
                    description="Escolha os tipos de documento, as colunas e as folhas. As datas e os filtros de cliente ficam como estão."
                    @close="tools = null"
                >
                    <div class="space-y-5">
                        <section>
                            <h3 class="field-label">Modelos do Facturac</h3>
                            <div class="mt-2 grid gap-2 sm:grid-cols-3">
                                <button
                                    v-for="example in templates"
                                    :key="example.key"
                                    type="button"
                                    class="rounded-xl border border-[var(--ui-hairline)] p-3.5 text-start focus-ring hover:border-accent-400 hover:bg-[var(--ui-wash)]"
                                    @click="
                                        preset(example.key);
                                        tools = null;
                                    "
                                >
                                    <span
                                        class="block text-[0.84375rem] font-semibold text-[var(--ui-ink)]"
                                        >{{ example.name }}</span
                                    >
                                    <span class="hint mt-1 block">{{
                                        example.detail
                                    }}</span>
                                </button>
                            </div>
                        </section>
                        <section v-if="presets.length">
                            <h3 class="field-label">Neste navegador</h3>
                            <ul
                                class="mt-2 divide-y divide-[var(--ui-hairline)]"
                            >
                                <li
                                    v-for="entry in presets"
                                    :key="entry.name"
                                    class="flex items-center gap-3 py-1.5"
                                >
                                    <button
                                        class="flex min-w-0 flex-1 items-baseline justify-between gap-2 rounded-md py-2 text-start text-sm font-medium focus-ring hover:underline"
                                        type="button"
                                        @click="loadPreset(entry.name)"
                                    >
                                        <span
                                            class="[overflow-wrap:anywhere]"
                                            >{{ entry.name }}</span
                                        >
                                        <span class="hint shrink-0"
                                            >{{
                                                entry.columns.length
                                            }}
                                            colunas</span
                                        >
                                    </button>
                                    <AppButton
                                        v-if="removing === entry.name"
                                        size="sm"
                                        variant="danger"
                                        @click="
                                            selectedPreset = entry.name;
                                            removePreset();
                                        "
                                        >Remover modelo</AppButton
                                    >
                                    <button
                                        v-else
                                        type="button"
                                        class="icon-button"
                                        :aria-label="
                                            'Remover modelo ' + entry.name
                                        "
                                        @click="removing = entry.name"
                                    >
                                        <Trash2
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </li>
                            </ul>
                        </section>
                        <form
                            class="border-t border-[var(--ui-hairline)] pt-4"
                            @submit.prevent="savePreset"
                        >
                            <label for="preset-name" class="field-label"
                                >Guardar a configuração actual</label
                            >
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <input
                                    id="preset-name"
                                    v-model="presetName"
                                    maxlength="60"
                                    placeholder="Nome do modelo"
                                    class="form-input min-w-0 sm:flex-1"
                                    @input="modelMessage = ''"
                                />
                                <AppButton
                                    type="submit"
                                    variant="ink"
                                    :disabled="!presetName.trim()"
                                    class="max-sm:grow"
                                    ><Save
                                        class="size-4"
                                        aria-hidden="true"
                                    />{{
                                        existingModel
                                            ? 'Actualizar modelo'
                                            : 'Guardar modelo'
                                    }}</AppButton
                                >
                            </div>
                            <p class="hint mt-2" role="status">
                                {{
                                    modelMessage ||
                                    'Pode guardar até 10 modelos neste navegador.'
                                }}
                            </p>
                        </form>
                    </div>
                </RecordDialog>
                <RecordDialog
                    :open="tools === 'history'"
                    title="Relatórios em segundo plano"
                    description="Os ficheiros preparados em segundo plano ficam disponíveis para si durante 24 horas. Horas de Luanda."
                    @close="tools = null"
                >
                    <div>
                        <p v-if="historyError" role="status" class="hint">
                            {{ historyError }}
                        </p>
                        <ul
                            v-if="exports.length"
                            class="divide-y divide-[var(--ui-hairline)]"
                        >
                            <li
                                v-for="item in exports"
                                :key="item.id"
                                class="flex flex-wrap items-center justify-between gap-3 py-4"
                            >
                                <div
                                    class="min-w-[min(100%,14rem)] flex-1 text-[0.84375rem]"
                                >
                                    <h3
                                        class="font-semibold [overflow-wrap:anywhere]"
                                    >
                                        {{ item.title }}
                                    </h3>
                                    <p class="hint mt-1">
                                        Pedido em
                                        {{ dateTime(item.created_at) }}
                                    </p>
                                    <p
                                        class="mt-1 text-[0.8125rem] font-medium"
                                        :class="
                                            item.status === 'ready'
                                                ? 'text-[var(--ui-positive)]'
                                                : 'text-[var(--ui-ink-2)]'
                                        "
                                        role="status"
                                    >
                                        {{ statusLabels[item.status] }}
                                        <template
                                            v-if="item.status === 'processing'"
                                            >· {{ item.processed }} /
                                            {{ item.total
                                            }}<template
                                                v-if="
                                                    item.processed ===
                                                    item.total
                                                "
                                            >
                                                · A finalizar o
                                                ficheiro</template
                                            ></template
                                        >
                                    </p>
                                    <div
                                        v-if="item.status === 'processing'"
                                        class="mt-2 h-1.5 overflow-hidden rounded-full bg-[var(--ui-wash)]"
                                        role="progressbar"
                                        :aria-valuenow="item.processed"
                                        :aria-valuemax="Math.max(item.total, 1)"
                                        :aria-label="
                                            'Preparação de ' + item.title
                                        "
                                    >
                                        <div
                                            class="h-full rounded-full bg-accent-400"
                                            :style="{
                                                width:
                                                    Math.min(
                                                        100,
                                                        (item.processed * 100) /
                                                            Math.max(
                                                                1,
                                                                item.total,
                                                            ),
                                                    ) + '%',
                                            }"
                                        ></div>
                                    </div>
                                    <p
                                        class="hint"
                                        v-if="item.status === 'failed'"
                                    >
                                        {{ item.failure }} Crie uma nova
                                        exportação para tentar novamente.
                                    </p>
                                    <p
                                        class="hint"
                                        v-if="item.status === 'ready'"
                                    >
                                        Disponível até
                                        {{ dateTime(item.expires_at) }}
                                    </p>
                                </div>
                                <AppButton
                                    v-if="item.status === 'ready'"
                                    :href="file.url(item.id)"
                                    external
                                    :aria-label="'Descarregar ' + item.title"
                                    ><Download
                                        class="size-4"
                                        aria-hidden="true"
                                    />Descarregar Excel</AppButton
                                >
                                <LoaderCircle
                                    v-if="
                                        ['queued', 'processing'].includes(
                                            item.status,
                                        )
                                    "
                                    class="size-5 motion-safe:animate-spin"
                                    aria-hidden="true"
                                />
                            </li>
                        </ul>
                        <EmptyState
                            v-else
                            size="inline"
                            :icon="FileSpreadsheet"
                            title="Ainda não há relatórios em segundo plano."
                        /></div
                ></RecordDialog>
            </div>
        </div>
    </AppLayout>
</template>
<style scoped>
.hint {
    color: var(--ui-ink-3);
    font-size: 0.8125rem;
    line-height: 1.55;
}
.option-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 12.25rem), 1fr));
    column-gap: 1rem;
}
.check-option {
    display: flex;
    align-items: center;
    gap: 0.625rem;
    min-height: 2.375rem;
    font-size: 0.84375rem;
    line-height: 1.25rem;
    color: var(--ui-ink-2);
    cursor: pointer;
}
.check-option:has(input:checked) {
    color: var(--ui-ink);
    font-weight: 550;
}
@media (pointer: coarse) {
    .check-option {
        min-height: 2.75rem;
    }
}
.icon-button {
    border-radius: 0.5rem;
    color: var(--ui-ink-2);
}
.icon-button:focus-visible {
    outline: 2px solid var(--color-accent-400);
}
.icon-button:not(:disabled):hover {
    background-color: var(--ui-wash);
}
.icon-button:disabled {
    opacity: 0.5;
}
</style>
