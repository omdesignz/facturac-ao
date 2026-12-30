<script setup lang="ts">
import { Head, useHttp } from '@inertiajs/vue3';
import {
    Files,
    ArrowDownToLine,
    ChevronLeft,
    ChevronRight,
    ChevronDown,
    FileCheck2,
    Landmark,
    LogOut,
    MessageCircle,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import AppButton from '@/components/AppButton.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FileInput from '@/components/FileInput.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import { displayDate } from '@/lib/dates';
import { takePortalLink } from '@/lib/portal-link';
import { displayMoney } from '@/lib/purchases';
import {
    account,
    answer,
    document as downloadDocument,
    enter,
    logout,
    quote as downloadQuote,
    show,
    statement,
    submit,
} from '@/routes/customer-portal';
type Doc = {
    id: string;
    number: string;
    type: string;
    date: string;
    due: string | null;
    total: number;
    open: number;
    credit: boolean;
    receipt: boolean;
};
type Quote = {
    id: string;
    number: string;
    issued: string;
    valid: string;
    total: number;
    currency: string;
    status: string;
    version: string | null;
    lines: {
        name: string;
        quantity: number;
        scale: number;
        unit: string;
        gross: number;
    }[];
};
type Update = {
    id: string;
    label: string;
    number: string;
    message: string | null;
    created: string;
    reviewed: boolean;
};
type Tab = 'documents' | 'receipts' | 'quotes' | 'activity';
type Result = {
    issuer: { name: string; nif: string; logo: string | null };
    customer: { name: string; nif: string };
    summary: {
        outstanding_minor: number;
        paid_minor: number;
        overdue_minor: number;
        overdue_count: number;
    };
    currency: string;
    currencies: string[];
    current: number;
    last: number;
    count: number;
    seconds: number;
    today: string;
    bank: null | {
        holder: string;
        name: string | null;
        iban: string | null;
        number: string | null;
    };
} & (
    | { tab: 'documents' | 'receipts'; rows: Doc[] }
    | { tab: 'quotes'; rows: Quote[] }
    | { tab: 'activity'; rows: Update[] }
);
type Choice =
    | { doc: Doc; kind: 'proof' | 'correction' }
    | { quote: Quote; kind: 'accepted' | 'rejected' };
const props = defineProps<{ grant: string | null }>();
const tabs: { value: Tab; label: string; empty: string }[] = [
    {
        value: 'documents',
        label: 'Facturas',
        empty: 'Sem facturas ou notas nesta moeda.',
    },
    { value: 'receipts', label: 'Recibos', empty: 'Sem recibos nesta moeda.' },
    {
        value: 'quotes',
        label: 'Orçamentos',
        empty: 'Ainda não recebeu orçamentos.',
    },
    {
        value: 'activity',
        label: 'Actividade',
        empty: 'As suas respostas e pedidos ficarão disponíveis aqui.',
    },
];
const labels = {
    proof: 'Enviar comprovativo',
    correction: 'Pedir correcção',
    accepted: 'Aceitar orçamento',
    rejected: 'Recusar orçamento',
};
const request = useHttp<Record<string, never>, Result>({});
const login = useHttp<Record<string, never>, { id: string }>({});
const exit = useHttp<Record<string, never>, { closed: boolean }>({});
const respond = useHttp<Record<string, never>, { received: boolean }>({});
const data = shallowRef<Result | null>(null);
const pin = ref('');
const hasToken = ref(false);
const state = ref<'loading' | 'entry' | 'active' | 'closed' | 'failed'>(
    'loading',
);
const error = ref('');
const success = ref('');
const dialogError = ref('');
const choice = shallowRef<Choice | null>(null);
const attachment = shallowRef<File | null>(null);
const message = ref('');
const showBank = ref(false);
const expanded = ref('');
const busy = computed(
    () => request.processing || respond.processing || exit.processing,
);
const maySend = computed(
    () =>
        choice.value &&
        !busy.value &&
        (choice.value.kind === 'proof'
            ? !!attachment.value
            : choice.value.kind !== 'correction' || !!message.value.trim()),
);
const finance = computed(
    () => data.value?.tab === 'documents' || data.value?.tab === 'receipts',
);
const currencies = computed(() =>
    (data.value?.currencies ?? []).map((value) => ({
        value,
        label: value === 'AOA' ? 'Kwanza · AOA' : value,
    })),
);
const prices = (minor: number) =>
    displayMoney(minor, data.value?.currency ?? 'AOA');
const quantity = (value: number, scale: number) =>
    new Intl.NumberFormat('pt-PT', { maximumFractionDigits: scale }).format(
        value / 10 ** scale,
    );
let secret = '';
let tracking = '';
let expires = 0;
let timeout: ReturnType<typeof setTimeout> | undefined;
let disposed = false;
function resetResponse() {
    choice.value = null;
    attachment.value = null;
    message.value = '';
    dialogError.value = '';
    tracking = '';
}
function clear() {
    clearTimeout(timeout);
    expires = 0;
    secret = '';
    hasToken.value = false;
    pin.value = '';
    data.value = null;
    state.value = 'closed';
    error.value = '';
    success.value = '';
    showBank.value = false;
    expanded.value = '';
    resetResponse();
}
function cancel() {
    disposed = true;
    login.cancel();
    respond.cancel();
    request.cancel();
    exit.cancel();
    clear();
}
function expire() {
    clear();
    error.value =
        'A sessão terminou. Volte a abrir o link que recebeu da empresa.';
}
function failed(status: number) {
    if ([401, 403, 419].includes(status)) {
        expire();
    } else if (status === 429) {
        error.value = 'Aguarde um minuto antes de voltar a tentar.';
    } else {
        error.value = 'Não conseguimos actualizar os dados. Tente novamente.';
    }

    return false as const;
}
async function authenticate() {
    if (!secret || login.processing || !/^[0-9]{6}$/.test(pin.value)) {
        return;
    }

    error.value = '';

    try {
        const result = await login
            .transform(() => ({ portal_token: secret, portal_code: pin.value }))
            .submit(enter(), {
                onError: () => {
                    error.value =
                        'Confirme o link e o código com a empresa. Após cinco erros, será necessário um novo acesso.';
                },
                onHttpException: ({ status }) => failed(status),
            });

        if (!result?.id || disposed) {
            throw new Error();
        }

        secret = '';
        window.location.replace(show.url(result.id));
    } catch {
        if (!disposed && !error.value) {
            error.value = 'Não foi possível iniciar a sessão. Tente novamente.';
        }
    } finally {
        pin.value = '';
        login.response = null;
        login.transform(() => ({}));
    }
}
async function load(tab: Tab = 'documents', page = 1, currency?: string) {
    if (!props.grant || request.processing || disposed) {
        return;
    }

    error.value = '';

    try {
        const result = await request.submit(
            account(props.grant, {
                query: {
                    tab,
                    page,
                    currency: currency ?? data.value?.currency,
                },
            }),
            {
                onHttpException: ({ status }) => failed(status),
            },
        );

        if (disposed || state.value === 'closed') {
            return;
        }

        if (!result?.issuer || !result.seconds) {
            throw new Error();
        }

        clearTimeout(timeout);
        expires = Date.now() + result.seconds * 1000;
        timeout = setTimeout(expire, result.seconds * 1000);
        data.value = result;
        state.value = 'active';
        expanded.value = '';
    } catch {
        if (!disposed && state.value !== 'closed') {
            if (!error.value) {
                error.value =
                    'Não foi possível consultar os documentos. Verifique a ligação.';
            }

            if (!data.value) {
                state.value = 'failed';
            }
        }
    } finally {
        request.response = null;
    }
}
async function leave() {
    if (!props.grant || exit.processing) {
        return;
    }

    clear();

    try {
        const result = await exit.submit(logout(props.grant), {
            onHttpException: ({ status }) => failed(status),
        });

        if (!result?.closed) {
            throw new Error();
        }
    } catch {
        error.value =
            'Não foi possível confirmar a saída. Feche este navegador e volte a tentar.';
    } finally {
        exit.response = null;
    }
}
function select(item: Choice) {
    if (busy.value) {
        return;
    }

    resetResponse();
    tracking = crypto.randomUUID();
    success.value = '';
    choice.value = item;
}
function upload(event: Event) {
    attachment.value = (event.target as HTMLInputElement).files?.[0] ?? null;
}
async function send() {
    if (!choice.value || !props.grant || !maySend.value) {
        return;
    }

    const intent = choice.value;
    const common = { request_id: tracking, confirmed: true };
    const payload =
        'doc' in intent
            ? {
                  ...common,
                  kind: intent.kind,
                  message: message.value.trim() || null,
                  ...(intent.kind === 'proof'
                      ? { file: attachment.value }
                      : {}),
              }
            : {
                  ...common,
                  response: intent.kind,
                  version: intent.quote.version,
              };
    const target =
        'doc' in intent
            ? submit([props.grant, intent.doc.id])
            : answer([props.grant, intent.quote.id]);
    dialogError.value = '';

    try {
        const result = await respond
            .transform(() => payload)
            .submit(target, {
                onError: (errors) => {
                    dialogError.value = String(Object.values(errors)[0]);
                },
                onHttpException: ({ status }) => {
                    if ([401, 403, 419].includes(status)) {
                        expire();
                    } else {
                        dialogError.value =
                            status === 429
                                ? 'Aguarde antes de tentar novamente.'
                                : 'Confirme se o documento continua disponível.';
                    }

                    return false;
                },
            });

        if (disposed || !result?.received || state.value !== 'active') {
            throw new Error();
        }

        success.value =
            intent.kind === 'proof'
                ? 'Comprovativo recebido. A empresa irá conferir o pagamento.'
                : intent.kind === 'correction'
                  ? 'Pedido enviado à empresa.'
                  : intent.kind === 'accepted'
                    ? 'Orçamento aceite.'
                    : 'Orçamento recusado.';
        resetResponse();
        await load(data.value?.tab, data.value?.current);
    } catch {
        if (!dialogError.value && choice.value) {
            dialogError.value =
                'Não foi possível confirmar o envio. Consulte a actividade antes de repetir.';
        }
    } finally {
        respond.response = null;
        respond.transform(() => ({}));
    }
}
function display(tab: Tab, page = 1, currency?: string) {
    success.value = '';
    void load(tab, page, currency);
}
function resume(event: PageTransitionEvent) {
    if (event.persisted) {
        window.location.reload();
    }
}
function visibility() {
    if (document.visibilityState === 'visible' && expires) {
        if (Date.now() >= expires) {
            expire();
        } else if (data.value && !busy.value) {
            void load(data.value.tab, data.value.current);
        }
    }
}
onMounted(() => {
    window.addEventListener('pagehide', cancel);
    window.addEventListener('pageshow', resume);
    document.addEventListener('visibilitychange', visibility);

    if (props.grant) {
        void load();

        return;
    }

    secret = takePortalLink();
    hasToken.value = !!secret;
    state.value = 'entry';
});
onBeforeUnmount(() => {
    cancel();
    window.removeEventListener('pagehide', cancel);
    window.removeEventListener('pageshow', resume);
    document.removeEventListener('visibilitychange', visibility);
});
</script>
<template>
    <div class="min-h-dvh bg-[var(--surface-raised)] text-[var(--ui-ink)]">
        <Head title="Portal do Cliente"
            ><meta name="robots" content="noindex,nofollow,noarchive"
        /></Head>
        <div
            v-if="state === 'active' && data && grant"
            class="mx-auto max-w-[66rem] px-4 sm:px-8"
        >
            <header
                class="flex items-center justify-between gap-3 border-b border-[var(--ui-line)] py-5 sm:py-7"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <img
                        v-if="data.issuer.logo"
                        :src="data.issuer.logo"
                        class="size-11 shrink-0 rounded-lg object-contain"
                        alt=""
                    />
                    <EntityAvatar v-else :name="data.issuer.name" size="lg" />
                    <div class="min-w-0 wrap-anywhere">
                        <p class="font-semibold tracking-tight">
                            {{ data.issuer.name }}
                        </p>
                        <p class="mt-0.5 text-xs text-[var(--ui-ink-3)]">
                            NIF {{ data.issuer.nif }}
                        </p>
                    </div>
                </div>
                <AppButton
                    variant="quiet"
                    size="sm"
                    :disabled="busy"
                    @click="leave"
                    ><LogOut class="size-4" aria-hidden="true" />Sair</AppButton
                >
            </header>
            <main class="pb-14">
                <div
                    class="flex flex-wrap items-center justify-between gap-4 pt-8 sm:pt-12"
                >
                    <div class="min-w-0">
                        <h1
                            class="text-xl font-semibold tracking-tight wrap-anywhere sm:text-2xl"
                        >
                            {{ data.customer.name }}
                        </h1>
                        <p class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]">
                            NIF {{ data.customer.nif }} · Portal do Cliente
                        </p>
                    </div>
                    <div class="flex min-w-0 flex-wrap gap-2">
                        <SelectInput
                            v-if="currencies.length > 1"
                            :model-value="data.currency"
                            :options="currencies"
                            :disabled="busy"
                            class="w-44"
                            aria-label="Moeda da conta"
                            @update:model-value="
                                (value) => display('documents', 1, value)
                            "
                        />
                        <AppButton
                            :href="statement.url([grant, data.currency])"
                            external
                            ><ArrowDownToLine
                                class="size-4"
                                aria-hidden="true"
                            />Extracto PDF</AppButton
                        >
                        <AppButton
                            v-if="data.bank"
                            variant="ink"
                            @click="showBank = true"
                            ><Landmark class="size-4" aria-hidden="true" />Dados
                            bancários</AppButton
                        >
                    </div>
                </div>
                <dl
                    class="mt-7 grid grid-cols-2 gap-y-5 rounded-xl border border-[var(--ui-line)] px-4 py-5 text-sm sm:mt-9 sm:grid-cols-3 sm:gap-y-0 sm:divide-x sm:divide-[var(--ui-line)] sm:px-0 sm:py-6"
                >
                    <div class="col-span-2 min-w-0 sm:col-span-1 sm:px-6">
                        <dt class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Saldo em aberto
                        </dt>
                        <dd
                            class="mt-1.5 text-2xl font-semibold tracking-tight wrap-anywhere tabular-nums"
                        >
                            {{ prices(data.summary.outstanding_minor) }}
                        </dd>
                    </div>
                    <div class="min-w-0 pr-2 sm:px-6">
                        <dt class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Em atraso
                        </dt>
                        <dd
                            class="mt-1.5 text-lg font-semibold tracking-tight wrap-anywhere tabular-nums sm:text-2xl"
                            :class="
                                data.summary.overdue_minor
                                    ? 'text-amber-800 dark:text-amber-400'
                                    : ''
                            "
                        >
                            {{ prices(data.summary.overdue_minor) }}
                        </dd>
                    </div>
                    <div class="min-w-0 pl-1 sm:px-6">
                        <dt class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Total pago
                        </dt>
                        <dd
                            class="mt-1.5 text-lg font-semibold tracking-tight wrap-anywhere tabular-nums sm:text-2xl"
                        >
                            {{ prices(data.summary.paid_minor) }}
                        </dd>
                    </div>
                </dl>
                <nav
                    aria-label="Documentos e pedidos"
                    class="mt-6 grid grid-cols-2 gap-x-3 border-b border-[var(--ui-line)] sm:mt-9 sm:flex sm:gap-x-8"
                >
                    <button
                        v-for="tab in tabs"
                        :key="tab.value"
                        type="button"
                        class="border-b-2 py-3.5 text-sm font-medium focus-ring"
                        :class="
                            data.tab === tab.value
                                ? 'border-current'
                                : 'border-transparent text-[var(--ui-ink-3)] hover:text-[var(--ui-ink)]'
                        "
                        :aria-current="
                            data.tab === tab.value ? 'page' : undefined
                        "
                        :disabled="busy"
                        @click="display(tab.value)"
                    >
                        {{ tab.label }}
                    </button>
                </nav>
                <p
                    v-if="success"
                    role="status"
                    class="mt-5 flex items-center gap-2 rounded-lg bg-emerald-500/10 p-3 text-sm text-emerald-800 dark:text-emerald-400"
                >
                    <FileCheck2 class="size-4 shrink-0" />{{ success }}
                </p>
                <p
                    v-if="error"
                    role="alert"
                    class="mt-4 text-sm text-red-700 dark:text-red-300"
                >
                    {{ error }}
                </p>
                <section
                    :aria-busy="request.processing"
                    :aria-label="tabs.find((t) => t.value === data?.tab)?.label"
                    class="min-h-52 divide-y divide-[var(--ui-line)]"
                    :class="request.processing ? 'opacity-60' : ''"
                >
                    <EmptyState
                        v-if="!data.rows.length"
                        :icon="Files"
                        :title="
                            tabs.find((t) => t.value === data?.tab)?.empty ??
                            'Sem registos.'
                        "
                        class="min-h-52"
                    />
                    <template v-else-if="data.tab === 'activity'">
                        <article
                            v-for="row in data.rows"
                            :key="row.id"
                            class="flex flex-wrap items-start justify-between gap-4 py-5"
                        >
                            <div
                                class="min-w-0 flex-1 basis-60 space-y-1.5 text-sm wrap-anywhere"
                            >
                                <p class="font-semibold">
                                    {{ row.label }} · {{ row.number }}
                                </p>
                                <p class="text-xs text-[var(--ui-ink-3)]">
                                    {{ row.created }}
                                </p>
                                <p
                                    v-if="row.message"
                                    class="whitespace-pre-line"
                                >
                                    {{ row.message }}
                                </p>
                            </div>
                            <span
                                class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                                >{{
                                    row.reviewed
                                        ? 'Conferido pela empresa'
                                        : 'Recebido pela empresa'
                                }}</span
                            >
                        </article>
                    </template>
                    <template v-else-if="data.tab === 'quotes'">
                        <article
                            v-for="row in data.rows"
                            :key="row.id"
                            class="py-5"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-x-5 gap-y-3"
                            >
                                <button
                                    type="button"
                                    class="flex min-w-0 flex-1 basis-60 items-center gap-3 text-left focus-ring"
                                    :aria-expanded="expanded === row.id"
                                    @click="
                                        expanded =
                                            expanded === row.id ? '' : row.id
                                    "
                                >
                                    <ChevronDown
                                        class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                        :class="
                                            expanded === row.id
                                                ? 'rotate-180'
                                                : ''
                                        "
                                        aria-hidden="true"
                                    />
                                    <span
                                        class="min-w-0 space-y-1.5 wrap-anywhere"
                                    >
                                        <span
                                            class="block text-sm font-semibold"
                                            >{{ row.number }} ·
                                            {{ row.status }}</span
                                        >
                                        <span
                                            class="block text-[0.8125rem] text-[var(--ui-ink-3)]"
                                            >De {{ displayDate(row.issued) }} a
                                            {{ displayDate(row.valid) }}</span
                                        >
                                    </span>
                                </button>
                                <p class="text-sm font-semibold tabular-nums">
                                    {{ displayMoney(row.total, row.currency) }}
                                </p>
                                <div class="flex flex-wrap gap-2">
                                    <AppButton
                                        size="sm"
                                        :href="
                                            downloadQuote.url([grant, row.id])
                                        "
                                        external
                                        ><ArrowDownToLine
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />PDF</AppButton
                                    >
                                    <AppButton
                                        v-if="row.version"
                                        size="sm"
                                        @click="
                                            select({
                                                kind: 'rejected',
                                                quote: row,
                                            })
                                        "
                                        >Recusar</AppButton
                                    >
                                    <AppButton
                                        v-if="row.version"
                                        size="sm"
                                        variant="ink"
                                        @click="
                                            select({
                                                kind: 'accepted',
                                                quote: row,
                                            })
                                        "
                                        >Aceitar</AppButton
                                    >
                                </div>
                            </div>
                            <ul
                                v-if="expanded === row.id"
                                class="mt-4 space-y-3 rounded-lg bg-[var(--ui-wash)] p-4 text-[0.8125rem]"
                            >
                                <li
                                    v-for="(line, n) in row.lines"
                                    :key="n"
                                    class="flex justify-between gap-3"
                                >
                                    <span class="min-w-0 wrap-anywhere"
                                        >{{ line.name }} ·
                                        {{
                                            quantity(line.quantity, line.scale)
                                        }}
                                        {{ line.unit }}</span
                                    >
                                    <span
                                        class="shrink-0 font-medium tabular-nums"
                                        >{{
                                            displayMoney(
                                                line.gross,
                                                row.currency,
                                            )
                                        }}</span
                                    >
                                </li>
                            </ul>
                        </article>
                    </template>
                    <template v-else>
                        <article
                            v-for="row in data.rows"
                            :key="row.id"
                            class="grid min-w-0 items-center gap-x-4 gap-y-3 py-5 text-sm sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] lg:grid-cols-[minmax(0,1fr)_minmax(0,.7fr)_minmax(0,.65fr)_17rem]"
                        >
                            <div class="min-w-0 space-y-1.5 wrap-anywhere">
                                <h2 class="font-semibold">{{ row.number }}</h2>
                                <p
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    {{ row.type }} · {{ displayDate(row.date) }}
                                </p>
                            </div>
                            <div class="min-w-0 space-y-1.5 wrap-anywhere">
                                <p
                                    class="font-medium"
                                    :class="
                                        row.open &&
                                        row.due &&
                                        row.due < data.today
                                            ? 'text-amber-800 dark:text-amber-400'
                                            : row.receipt ||
                                                (!row.open && !row.credit)
                                              ? 'text-emerald-700 dark:text-emerald-400'
                                              : ''
                                    "
                                >
                                    {{
                                        row.credit
                                            ? 'Crédito'
                                            : row.receipt
                                              ? 'Recebido'
                                              : row.open
                                                ? row.due &&
                                                  row.due < data.today
                                                    ? 'Em atraso'
                                                    : 'Em aberto'
                                                : 'Liquidada'
                                    }}
                                </p>
                                <p
                                    v-if="row.open && row.due"
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    Vencimento · {{ displayDate(row.due) }}
                                </p>
                            </div>
                            <div
                                class="min-w-0 space-y-1.5 font-semibold wrap-anywhere tabular-nums lg:text-right"
                            >
                                <p>
                                    {{ row.credit ? '−' : ''
                                    }}{{ prices(row.total) }}
                                </p>
                                <p
                                    v-if="row.open && row.open !== row.total"
                                    class="text-xs font-normal text-[var(--ui-ink-3)]"
                                >
                                    Falta pagar {{ prices(row.open) }}
                                </p>
                            </div>
                            <div
                                class="flex min-w-0 flex-wrap gap-2 sm:justify-end"
                            >
                                <AppButton
                                    size="sm"
                                    :href="
                                        downloadDocument.url([grant, row.id])
                                    "
                                    external
                                    :aria-label="
                                        'Descarregar ' + row.number + ' em PDF'
                                    "
                                    ><ArrowDownToLine
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />PDF</AppButton
                                >
                                <AppButton
                                    v-if="row.open > 0"
                                    size="sm"
                                    :aria-label="
                                        'Enviar comprovativo de ' + row.number
                                    "
                                    @click="select({ kind: 'proof', doc: row })"
                                    >Comprovativo</AppButton
                                >
                                <AppButton
                                    size="sm"
                                    variant="quiet"
                                    :aria-label="
                                        'Pedir correcção de ' + row.number
                                    "
                                    title="Pedir correcção"
                                    @click="
                                        select({ kind: 'correction', doc: row })
                                    "
                                    ><MessageCircle
                                        class="size-4"
                                        aria-hidden="true"
                                    /><span class="lg:sr-only"
                                        >Correcção</span
                                    ></AppButton
                                >
                            </div>
                        </article>
                    </template>
                </section>
                <nav
                    v-if="data.last > 1"
                    aria-label="Paginação"
                    class="mt-4 flex items-center justify-end gap-3"
                >
                    <AppButton
                        size="sm"
                        aria-label="Página anterior"
                        :disabled="busy || data.current === 1"
                        @click="display(data.tab, data.current - 1)"
                        ><ChevronLeft class="size-4"
                    /></AppButton>
                    <span class="text-sm tabular-nums"
                        >{{ data.current }} de {{ data.last }}</span
                    >
                    <AppButton
                        size="sm"
                        aria-label="Página seguinte"
                        :disabled="busy || data.current === data.last"
                        @click="display(data.tab, data.current + 1)"
                        ><ChevronRight class="size-4"
                    /></AppButton>
                </nav>
                <p
                    v-if="finance"
                    class="mt-5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                >
                    O saldo reflecte os documentos emitidos pela empresa. O
                    envio de um comprovativo não actualiza o saldo
                    automaticamente.
                </p>
            </main>
            <RecordDialog
                :open="showBank"
                title="Dados para transferência"
                :eyebrow="data.issuer.name"
                @close="showBank = false"
            >
                <dl v-if="data.bank" class="space-y-4">
                    <div
                        v-for="(label, key) in {
                            holder: 'Beneficiário',
                            name: 'Banco',
                            iban: 'IBAN',
                            number: 'N.º da conta',
                        }"
                        :key="key"
                    >
                        <template v-if="data.bank[key]"
                            ><dt
                                class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                {{ label }}
                            </dt>
                            <dd
                                class="mt-1 font-medium wrap-anywhere tabular-nums select-all"
                            >
                                {{ data.bank[key] }}
                            </dd></template
                        >
                    </div>
                </dl>
                <p class="mt-5 text-sm/6 text-[var(--ui-ink-3)]">
                    Confirme o nome do beneficiário no banco. Após a
                    transferência, envie o comprovativo no documento
                    correspondente.
                </p>
            </RecordDialog>
            <RecordDialog
                :open="!!choice"
                :title="choice ? labels[choice.kind] : ''"
                :eyebrow="data.issuer.name"
                @close="!respond.processing && resetResponse()"
            >
                <form v-if="choice" class="space-y-5" @submit.prevent="send">
                    <template v-if="'doc' in choice">
                        <div
                            class="flex flex-wrap justify-between gap-2 text-sm font-semibold"
                        >
                            <span>{{ choice.doc.number }}</span
                            ><span>{{ prices(choice.doc.total) }}</span>
                        </div>
                        <FormField
                            v-if="choice.kind === 'proof'"
                            label="Comprovativo de pagamento"
                            for="portal-proof"
                        >
                            <FileInput
                                id="portal-proof"
                                accept=".pdf,.png,.jpg,.jpeg"
                                dropzone
                                required
                                empty-label="PDF, JPG ou PNG até 5 MB"
                                :disabled="respond.processing"
                                @change="upload"
                            />
                        </FormField>
                        <FormField
                            :label="
                                choice.kind === 'proof'
                                    ? 'Mensagem'
                                    : 'O que precisa de ser corrigido?'
                            "
                            for="portal-message"
                            :optional="choice.kind === 'proof'"
                        >
                            <textarea
                                id="portal-message"
                                v-model="message"
                                rows="3"
                                maxlength="1000"
                                :required="choice.kind === 'correction'"
                                class="form-input min-h-24 resize-y"
                                :disabled="respond.processing"
                            ></textarea>
                        </FormField>
                        <p class="text-sm/6 text-[var(--ui-ink-3)]">
                            {{
                                choice.kind === 'proof'
                                    ? 'A empresa irá conferir o pagamento. Envie apenas o comprovativo desta operação.'
                                    : 'O pedido será enviado à empresa para análise. O documento original permanece inalterado.'
                            }}
                        </p>
                    </template>
                    <template v-else>
                        <p
                            class="flex flex-wrap justify-between gap-2 font-semibold"
                        >
                            <span>{{ choice.quote.number }}</span
                            ><span>{{
                                displayMoney(
                                    choice.quote.total,
                                    choice.quote.currency,
                                )
                            }}</span>
                        </p>
                        <ul
                            class="max-h-60 space-y-3 overflow-y-auto border-y border-[var(--ui-line)] py-4 text-sm"
                        >
                            <li
                                v-for="(line, n) in choice.quote.lines"
                                :key="n"
                                class="flex justify-between gap-3"
                            >
                                <span class="min-w-0 wrap-anywhere"
                                    >{{ line.name }} ·
                                    {{ quantity(line.quantity, line.scale) }}
                                    {{ line.unit }}</span
                                >
                                <span class="shrink-0 tabular-nums">{{
                                    displayMoney(
                                        line.gross,
                                        choice.quote.currency,
                                    )
                                }}</span>
                            </li>
                        </ul>
                        <p class="text-sm/6 text-[var(--ui-ink-3)]">
                            Confirme que quer
                            {{
                                choice.kind === 'accepted'
                                    ? 'aceitar'
                                    : 'recusar'
                            }}
                            esta proposta. A resposta é definitiva e não emite
                            uma factura.
                        </p>
                    </template>
                    <p
                        v-if="dialogError"
                        class="text-sm text-red-700 dark:text-red-300"
                        role="alert"
                    >
                        {{ dialogError }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <AppButton
                            variant="quiet"
                            :disabled="respond.processing"
                            @click="resetResponse"
                            >Voltar</AppButton
                        >
                        <AppButton
                            type="submit"
                            :variant="
                                choice.kind === 'rejected' ? 'danger' : 'ink'
                            "
                            :disabled="!maySend"
                            >{{
                                respond.processing
                                    ? 'A enviar…'
                                    : labels[choice.kind]
                            }}</AppButton
                        >
                    </div>
                </form>
            </RecordDialog>
        </div>
        <main
            v-else
            class="mx-auto flex min-h-[78dvh] w-full max-w-[25.5rem] flex-col justify-center px-6 py-10"
        >
            <ShieldCheck
                class="mb-5 size-7 text-[var(--ui-ink-2)]"
                :stroke-width="1.7"
                aria-hidden="true"
            />
            <h1 class="text-[1.65rem] font-semibold tracking-tight">
                Portal do Cliente
            </h1>
            <div
                v-if="state === 'loading'"
                role="status"
                class="mt-5 space-y-3"
            >
                <div
                    class="h-4 w-full animate-pulse rounded bg-[var(--ui-wash)]"
                ></div>
                <div
                    class="h-4 w-2/3 animate-pulse rounded bg-[var(--ui-wash)]"
                ></div>
                <span class="sr-only">A abrir o portal…</span>
            </div>
            <form
                v-else-if="state === 'entry' && hasToken"
                class="mt-3 space-y-6"
                @submit.prevent="authenticate"
            >
                <p class="text-sm/6 text-[var(--ui-ink-3)]">
                    Introduza o código de seis dígitos que recebeu da empresa
                    para consultar os seus documentos.
                </p>
                <FormField label="Código de acesso" for="portal-pin">
                    <input
                        id="portal-pin"
                        v-model="pin"
                        maxlength="6"
                        minlength="6"
                        inputmode="numeric"
                        pattern="[0-9]{6}"
                        type="password"
                        class="form-input text-center text-lg tracking-[.4em] tabular-nums"
                        autocomplete="one-time-code"
                        :disabled="login.processing"
                        required
                    />
                </FormField>
                <AppButton
                    type="submit"
                    class="w-full"
                    variant="ink"
                    :disabled="login.processing || !/^[0-9]{6}$/.test(pin)"
                    >{{
                        login.processing ? 'A confirmar…' : 'Entrar'
                    }}</AppButton
                >
                <p class="text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                    A sessão dura até 30 minutos. Nunca introduza a sua
                    palavra-passe bancária ou da AGT.
                </p>
            </form>
            <p
                v-else-if="state === 'entry'"
                class="mt-3 text-sm/6 text-[var(--ui-ink-3)]"
            >
                Abra o link privado que recebeu da empresa. Se perdeu o link ou
                o código, peça um novo acesso.
            </p>
            <p
                v-else-if="state === 'closed' && !error"
                role="status"
                class="mt-3 text-sm/6 text-[var(--ui-ink-3)]"
            >
                {{
                    exit.processing
                        ? 'A encerrar…'
                        : 'Sessão encerrada. Para voltar a entrar, utilize o link e o código da empresa.'
                }}
            </p>
            <p
                v-if="error"
                class="mt-4 text-sm/6 text-red-700 dark:text-red-300"
                role="alert"
            >
                {{ error }}
            </p>
            <AppButton v-if="state === 'failed'" class="mt-5" @click="load()"
                >Tentar novamente</AppButton
            >
        </main>
        <footer
            class="flex justify-center border-t border-[var(--ui-line)] py-7"
        >
            <BrandWordmark class="w-[6.25rem] text-[var(--ui-ink-2)]" />
        </footer>
    </div>
</template>
