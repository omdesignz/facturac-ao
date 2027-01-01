<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Check,
    ChevronDown,
    LoaderCircle,
    Download,
    FileCode2,
    FileSignature,
    HandCoins,
    Package,
    ReceiptText,
    RefreshCw,
    Users,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormField from '@/components/FormField.vue';
import PeriodShortcuts from '@/components/PeriodShortcuts.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { displayDate } from '@/lib/dates';
import { index as monitor } from '@/routes/agt/submissions';
import { index as help } from '@/routes/help';
import { exportMethod as exportSaft, index as saftIndex } from '@/routes/saft';
import type { SelectOption } from '@/types/select';

interface ReadinessCheck {
    key: string;
    label: string;
    ready: boolean;
    blocking: boolean;
    detail: string;
}

const props = defineProps<{
    today: string;
    hasTestDocuments: boolean;
    summary: {
        period: {
            environment: 'production' | 'homologation';
            from: string;
            to: string;
            establishment: string | null;
            scope_label: string;
        };
        counts: {
            sales_invoices: number;
            working_documents: number;
            payments: number;
            customers: number;
            products: number;
        };
        readiness: ReadinessCheck[];
        ready: boolean;
        exportable: boolean;
    };
    establishments: SelectOption<string>[];
    schema: { version: string; namespace: string; scope: string };
}>();

const from = ref<string | null>(props.summary.period.from);
const to = ref<string | null>(props.summary.period.to);
const establishment = ref(props.summary.period.establishment ?? '');
const environment = ref(props.summary.period.environment);
const reviewingTests = computed(
    () => props.summary.period.environment === 'homologation',
);
const showEnvironment = computed(
    () => props.hasTestDocuments || reviewingTests.value,
);

const countCards = computed(() => [
    {
        label: 'Facturas e notas',
        value: props.summary.counts.sales_invoices,
        icon: ReceiptText,
    },
    {
        label: 'Orçamentos enviados',
        value: props.summary.counts.working_documents,
        icon: FileSignature,
    },
    {
        label: 'Recibos',
        value: props.summary.counts.payments,
        icon: HandCoins,
    },
    {
        label: 'Clientes',
        value: props.summary.counts.customers,
        icon: Users,
    },
    {
        label: 'Artigos',
        value: props.summary.counts.products,
        icon: Package,
    },
]);

const inspecting = ref(false);
const error = ref('');
const changed = computed(
    () =>
        props.summary.period.environment !== environment.value ||
        props.summary.period.from !== from.value ||
        props.summary.period.to !== to.value ||
        (props.summary.period.establishment ?? '') !== establishment.value,
);
const problem = computed(() => {
    if (!from.value || !to.value) {
        return 'Escolha as duas datas.';
    }

    if (to.value < from.value) {
        return 'A data final deve coincidir com a data inicial ou ser posterior.';
    }

    if (from.value.slice(0, 4) !== to.value.slice(0, 4)) {
        return 'Escolha datas do mesmo ano fiscal.';
    }

    return '';
});

function setPeriod(start: string, end: string) {
    from.value = start;
    to.value = end;
    error.value = '';
}

function resetFilters() {
    setPeriod(props.summary.period.from, props.summary.period.to);
    establishment.value = props.summary.period.establishment ?? '';
    environment.value = props.summary.period.environment;
}

const downloadUrl = computed(() => {
    if (
        !props.summary.exportable ||
        inspecting.value ||
        changed.value ||
        problem.value
    ) {
        return null;
    }

    const { from, to, establishment, environment } = props.summary.period;

    return exportSaft.url({
        query: {
            from,
            to,
            environment,
            ...(establishment ? { establishment } : {}),
        },
    });
});
const softwareIssue = computed(() =>
    props.summary.readiness.some(
        (check) =>
            !check.ready && ['producer', 'validation'].includes(check.key),
    ),
);

function inspectPeriod(): void {
    if (problem.value || inspecting.value) {
        return;
    }

    inspecting.value = true;
    error.value = '';
    router.get(
        saftIndex.url(),
        {
            from: from.value,
            to: to.value,
            environment: environment.value,
            establishment: establishment.value || undefined,
        },
        {
            preserveState: true,
            replace: true,
            preserveScroll: true,
            onError: (messages) => {
                error.value =
                    Object.values(messages)[0] ??
                    'Não foi possível verificar o ficheiro.';
            },
            onFinish: () => {
                inspecting.value = false;
            },
        },
    );
}
</script>

<template>
    <AppLayout>
        <Head title="SAF-T (AO)" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <FlashBanner />

                <header
                    class="flex flex-wrap items-center justify-between gap-3"
                >
                    <div>
                        <h1
                            class="text-page-title font-[650] tracking-[-0.03em] text-[var(--ui-ink)]"
                        >
                            SAF-T (AO)
                        </h1>
                        <p class="mt-1 text-sm text-[var(--ui-ink-3)]">
                            Consulte a facturação do período e guarde uma cópia
                            em XML para arquivo e conferência.
                        </p>
                    </div>
                    <PeriodShortcuts
                        :today="today"
                        :start="from"
                        :end="to"
                        fiscal-year
                        @select="setPeriod"
                    />
                </header>
                <form
                    @submit.prevent="inspectPeriod"
                    class="rounded-2xl surface p-4 sm:p-5"
                >
                    <div
                        class="grid grid-cols-1 items-end gap-4 sm:grid-cols-2"
                        :class="
                            showEnvironment
                                ? '2xl:grid-cols-[1fr_1fr_1fr_1.3fr_auto]'
                                : 'xl:grid-cols-[1fr_1fr_1.4fr_auto]'
                        "
                    >
                        <FormField for="saft-from" label="Data inicial">
                            <DateInput
                                id="saft-from"
                                v-model="from"
                                :clearable="false"
                            />
                        </FormField>
                        <FormField for="saft-to" label="Data final">
                            <DateInput
                                id="saft-to"
                                v-model="to"
                                :clearable="false"
                                :min-date="from ?? undefined"
                                :invalid="!!problem"
                            />
                        </FormField>
                        <FormField for="saft-scope" label="Estabelecimento">
                            <SelectInput
                                id="saft-scope"
                                v-model="establishment"
                                :options="establishments"
                            />
                        </FormField>
                        <FormField
                            v-if="showEnvironment"
                            for="saft-environment"
                            label="Documentos"
                        >
                            <SelectInput
                                id="saft-environment"
                                v-model="environment"
                                :options="[
                                    { value: 'production', label: 'Produção' },
                                    { value: 'homologation', label: 'Testes' },
                                ]"
                            />
                        </FormField>
                        <AppButton
                            type="submit"
                            :variant="changed ? 'ink' : 'outline'"
                            :disabled="!!problem || inspecting"
                        >
                            <LoaderCircle
                                v-if="inspecting"
                                class="size-4 motion-safe:animate-spin"
                                aria-hidden="true"
                            />
                            <RefreshCw
                                v-else
                                class="size-4"
                                aria-hidden="true"
                            />
                            {{ inspecting ? 'A verificar…' : 'Rever período' }}
                        </AppButton>
                    </div>
                    <div
                        v-if="changed || problem || error"
                        role="status"
                        class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--ui-gold-wash)] px-3 py-2 text-[0.8125rem] font-medium text-[var(--ui-gold-ink)]"
                    >
                        {{
                            problem ||
                            error ||
                            'Os dados abaixo correspondem à última verificação. Reveja o período para actualizar.'
                        }}
                        <button
                            type="button"
                            class="rounded-md py-1 font-semibold underline underline-offset-4 focus-ring"
                            @click="resetFilters"
                        >
                            Desfazer alterações
                        </button>
                    </div>
                </form>
                <section
                    :aria-busy="inspecting"
                    aria-label="Conteúdo do ficheiro"
                    class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1.8fr)_minmax(19rem,1fr)]"
                >
                    <article
                        class="min-w-0 overflow-hidden rounded-2xl surface"
                    >
                        <header
                            class="flex flex-wrap items-center justify-between gap-3 p-5 sm:px-6"
                        >
                            <div>
                                <h2 class="font-semibold text-[var(--ui-ink)]">
                                    Verificações do ficheiro
                                </h2>
                                <p
                                    class="mt-1 text-[0.8125rem] [overflow-wrap:anywhere] text-[var(--ui-ink-3)]"
                                >
                                    {{ reviewingTests ? 'Testes' : 'Produção' }}
                                    · {{ summary.period.scope_label }} ·
                                    {{ displayDate(summary.period.from) }} –
                                    {{ displayDate(summary.period.to) }}
                                </p>
                            </div>
                            <StatusBadge
                                :tone="
                                    summary.ready
                                        ? 'success'
                                        : summary.exportable
                                          ? 'warning'
                                          : 'danger'
                                "
                                :label="
                                    summary.ready
                                        ? 'Pronto para descarregar'
                                        : summary.exportable
                                          ? 'Com avisos'
                                          : 'Exportação bloqueada'
                                "
                            />
                        </header>
                        <dl
                            class="mx-5 grid grid-cols-2 gap-3 rounded-xl bg-[var(--ui-head)] p-4 sm:mx-6 sm:grid-cols-5 sm:gap-2"
                        >
                            <div
                                v-for="card in countCards"
                                :key="card.label"
                                class="flex min-w-0 flex-col-reverse justify-end gap-1"
                            >
                                <dt class="text-xs/4 text-[var(--ui-ink-2)]">
                                    {{ card.label }}
                                </dt>
                                <dd
                                    class="flex flex-wrap items-center gap-1.5 numeric text-lg font-semibold [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                                >
                                    <component
                                        :is="card.icon"
                                        class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />{{ card.value }}
                                </dd>
                            </div>
                        </dl>
                        <ul class="divide-y divide-[var(--ui-line)] p-5 sm:p-6">
                            <li
                                v-for="check in summary.readiness"
                                :key="check.key"
                                class="flex gap-3 py-3.5 [overflow-wrap:anywhere] first:pt-0 last:pb-0"
                            >
                                <span
                                    class="mt-0.5 grid size-6 shrink-0 place-items-center rounded-full"
                                    :class="
                                        check.ready
                                            ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300'
                                            : check.blocking
                                              ? 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300'
                                              : 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300'
                                    "
                                >
                                    <Check
                                        v-if="check.ready"
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    <AlertTriangle
                                        v-else
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div>
                                    <p
                                        class="text-sm font-semibold text-zinc-800 dark:text-zinc-200"
                                    >
                                        {{ check.label }}
                                    </p>
                                    <p
                                        class="mt-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                    >
                                        {{ check.detail }}
                                    </p>
                                </div>
                            </li>
                        </ul>
                    </article>

                    <article
                        class="min-w-0 self-start rounded-2xl surface p-5 sm:p-6"
                    >
                        <span
                            class="mb-4 grid size-11 place-items-center rounded-xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]"
                        >
                            <FileCode2 class="size-6" aria-hidden="true" />
                        </span>
                        <h2 class="font-semibold text-[var(--ui-ink)]">
                            {{
                                reviewingTests
                                    ? 'Ficheiro de testes'
                                    : 'Ficheiro de facturação'
                            }}
                        </h2>
                        <p
                            v-if="reviewingTests"
                            class="mt-1.5 text-sm/5 text-[var(--ui-ink-2)]"
                        >
                            Apenas documentos de homologação. Não utilize este
                            ficheiro para entrega oficial.
                        </p>
                        <p
                            v-else
                            class="mt-1.5 text-sm/5 text-[var(--ui-ink-2)]"
                        >
                            Inclui os documentos de produção do período, mesmo
                            os anulados. Exclui rascunhos e testes.
                        </p>
                        <AppButton
                            v-if="downloadUrl"
                            variant="gold"
                            external
                            :href="downloadUrl"
                            class="mt-5 w-full"
                        >
                            <Download class="size-4" aria-hidden="true" />{{
                                reviewingTests
                                    ? 'Descarregar ficheiro de testes'
                                    : summary.ready
                                      ? 'Descarregar SAF-T (AO)'
                                      : 'Descarregar para conferência'
                            }}
                        </AppButton>
                        <AppButton v-else disabled class="mt-5 w-full">
                            <Download class="size-4" aria-hidden="true" />{{
                                changed
                                    ? 'Reveja o período'
                                    : 'Exportação indisponível'
                            }}
                        </AppButton>
                        <p
                            v-if="!summary.exportable"
                            class="mt-3 text-xs/5 text-red-700 dark:text-red-300"
                        >
                            Há documentos incompletos. Contacte o apoio para
                            rever os registos indicados.
                        </p>
                        <p
                            v-else-if="!summary.ready && !reviewingTests"
                            class="mt-3 text-xs/5 text-amber-800 dark:text-amber-300"
                        >
                            Reveja os avisos antes de utilizar o ficheiro.
                        </p>
                        <p v-else class="mt-3 text-xs/5 text-[var(--ui-ink-3)]">
                            A Facturac verifica a estrutura do XML antes da
                            transferência. Descarregar não envia dados à AGT.
                        </p>
                        <AppButton
                            v-if="softwareIssue || !summary.exportable"
                            :href="help.url()"
                            size="sm"
                            variant="quiet"
                            class="mt-2"
                            >Pedir apoio</AppButton
                        >
                        <dl
                            class="mt-5 space-y-2 border-t border-zinc-100 pt-4 text-xs dark:border-white/10"
                        >
                            <div class="flex justify-between gap-3">
                                <dt class="text-zinc-500 dark:text-zinc-400">
                                    Versão
                                </dt>
                                <dd
                                    class="numeric text-zinc-800 dark:text-zinc-200"
                                >
                                    {{ schema.version }}
                                </dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-zinc-500 dark:text-zinc-400">
                                    Âmbito
                                </dt>
                                <dd class="text-zinc-800 dark:text-zinc-200">
                                    {{ schema.scope }}
                                </dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-zinc-500 dark:text-zinc-400">
                                    Formato
                                </dt>
                                <dd class="text-zinc-800 dark:text-zinc-200">
                                    XML
                                </dd>
                            </div>
                        </dl>
                    </article>
                </section>

                <details
                    class="group rounded-xl surface px-5 text-[0.8125rem]/6 text-[var(--ui-ink-2)] open:pb-4"
                >
                    <summary
                        class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-lg py-3.5 font-semibold text-[var(--ui-ink)] focus-ring [&::-webkit-details-marker]:hidden"
                    >
                        Tenho de entregar este ficheiro à AGT?
                        <ChevronDown
                            class="size-4 shrink-0 group-open:rotate-180 motion-safe:transition-transform"
                            aria-hidden="true"
                        />
                    </summary>
                    <p v-if="reviewingTests" class="mt-1">
                        Não. Nunca entregue o ficheiro de testes à AGT. Use-o
                        apenas para conferir os documentos de homologação.
                    </p>
                    <div v-else class="mt-1 max-w-prose space-y-3">
                        <p>
                            Se a sua empresa já emite facturas electrónicas e
                            está no Regime Geral ou Simplificado do IVA, a AGT
                            dispensa a entrega do SAF-T de facturação para essas
                            operações.
                        </p>
                        <p>
                            Este XML não substitui a comunicação electrónica dos
                            documentos à AGT. Consulte o estado de cada envio no
                            <Link
                                :href="monitor.url()"
                                class="rounded font-semibold text-[var(--ui-ink)] underline underline-offset-2 focus-ring"
                                >Monitor AGT</Link
                            >.
                        </p>
                        <p>
                            Para períodos anteriores à adesão ou outros regimes,
                            confirme com o seu contabilista o que deve entregar.
                            As obrigações de contabilidade e inventário são
                            independentes.
                        </p>
                        <p>
                            O SAF-T de facturação (tipo F) inclui facturas,
                            notas, recibos e orçamentos enviados. As guias de
                            transporte e de remessa ficam no módulo de
                            transportes.
                        </p>
                        <p class="text-xs text-[var(--ui-ink-3)]">
                            Comunicado da AGT de 20 de Março de 2026 sobre o
                            SAF-T de facturação.
                        </p>
                    </div>
                </details>
            </div>
        </div>
    </AppLayout>
</template>
