<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowDownToLine,
    ArrowUpRight,
    Check,
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    FolderDown,
    Minus,
    RefreshCw,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { displayDate, formatMonthYear } from '@/lib/dates';
import { displayMoney } from '@/lib/purchases';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { inbox } from '@/routes/agt';
import { show as connection } from '@/routes/agt/connection';
import { index as monitor } from '@/routes/agt/submissions';
import { index as expenses } from '@/routes/expenses';
import { download, index, review } from '@/routes/month-end';

interface Checkpoint {
    key: string;
    title: string;
    manual: boolean;
    done: boolean;
    detail: string;
}
interface Figures {
    currency: string;
    sales: string;
    expenses: string;
    receivable: string;
    payable: string;
    receipts: string;
    paid: string;
    vat: string;
    purchaseTax: string;
}
interface Report {
    month: string;
    from: string;
    to: string;
    latest: string;
    next: string | null;
    previous: string | null;
    current: boolean;
    company: string;
    companyName: string;
    regime: string | null;
    counts: Record<string, number>;
    checks: Checkpoint[];
    totals: Figures[];
    simplified: null | { estimate: number; review: number; received: number };
    stale: boolean;
    completed: string | null;
    revision: number;
    fingerprint: string;
    history: { unreadable: number };
}
const props = defineProps<{ report: Report; canConsult: boolean }>();
const page = usePage();
const proofs = ref(false);
const saft = ref(false);
const initial = () =>
    props.report.checks
        .filter((step) => step.done && step.manual)
        .map((step) => step.key)
        .sort();
const form = useForm({
    company: props.report.company,
    month: props.report.month,
    revision: props.report.revision,
    fingerprint: props.report.fingerprint,
    checks: initial(),
    complete: false,
});
const dirty = computed(
    () => form.checks.slice().sort().join() !== initial().join(),
);
const done = (step: Checkpoint) =>
    step.manual ? form.checks.includes(step.key) : step.done;
const progress = computed(() => props.report.checks.filter(done).length);
const warning = computed(
    () =>
        Object.values(form.errors)[0] ||
        Object.values(page.props.errors || {})[0],
);
const labels = [
    ['sales', 'Vendas'],
    ['expenses', 'Despesas'],
    ['receivable', 'A receber'],
    ['payable', 'A pagar'],
    ['receipts', 'Recebimentos'],
    ['paid', 'Pagamentos'],
] as const;
const selected = ref(props.report.totals[0].currency);
const total = computed(
    () =>
        props.report.totals.find((t) => t.currency === selected.value) ??
        props.report.totals[0],
);
const periods = computed(() => {
    const [year, month] = props.report.latest.split('-').map(Number);

    return Array.from(
        { length: Math.max(1, (year - 2000) * 12 + month) },
        (_, i) => {
            const offset = year * 12 + month - 1 - i;
            const y = Math.floor(offset / 12),
                m = (offset % 12) + 1;

            return {
                value: y + '-' + String(m).padStart(2, '0'),
                label: formatMonthYear(y, m),
            };
        },
    );
});
const periodHref = (month: string) =>
    index.url({ query: { month, company: props.report.company } });
function navigate(month: string) {
    router.visit(periodHref(month));
}
const links = computed<Record<string, string>>(() => ({
    ...(props.canConsult
        ? {
              issued: inbox.url(),
              series: connection.url(),
              received: inbox.url({ query: { recebidas: 1 } }),
          }
        : {}),
    rejected: monitor.url(),
    classified: expenses.url({
        query: {
            from: props.report.from,
            to: props.report.to,
            category: 'uncategorised',
        },
    }),
    support: expenses.url({
        query: { from: props.report.from, to: props.report.to },
    }),
}));
function flip(step: Checkpoint) {
    if (!step.manual || form.processing) {
        return;
    }

    form.checks = done(step)
        ? form.checks.filter((key) => key !== step.key)
        : [...form.checks, step.key];
}
async function record(complete: boolean) {
    if (form.processing) {
        return;
    }

    if (
        complete &&
        !(await confirmAction({
            title: 'Concluir a revisão de ' + props.report.month + '?',
            message:
                'Os valores ficam disponíveis para consulta. A revisão não bloqueia o mês nem comunica dados à AGT. Se os registos mudarem, será necessário conferir novamente.',
            confirmLabel: 'Concluir revisão',
            tone: 'neutral',
        }))
    ) {
        return;
    }

    form.complete = complete;
    form.revision = props.report.revision;
    form.put(review.url(), { preserveScroll: true });
}
useUnsavedChanges(
    () => dirty.value,
    () => form.processing,
);
function file(format: 'xlsx' | 'zip') {
    return download.url(format, {
        query: {
            company: props.report.company,
            month: props.report.month,
            fingerprint: props.report.fingerprint,
            ...(format === 'zip'
                ? { proofs: Number(proofs.value), saft: Number(saft.value) }
                : {}),
        },
    });
}
</script>
<template>
    <AppLayout>
        <Head :title="'Fecho mensal · ' + report.month" />
        <div class="page-shell pb-16">
            <TitleBar section="Análises" title="Fecho mensal">
                <template #actions>
                    <div class="flex min-w-0 flex-wrap items-center gap-1">
                        <AppButton
                            size="sm"
                            variant="quiet"
                            aria-label="Mês anterior"
                            :disabled="!report.previous"
                            @click="
                                report.previous && navigate(report.previous)
                            "
                            ><ChevronLeft class="size-4" aria-hidden="true"
                        /></AppButton>
                        <SelectInput
                            class="w-44 max-w-[57vw]"
                            size="sm"
                            aria-label="Mês do relatório"
                            :model-value="report.month"
                            :options="periods"
                            @update:model-value="navigate"
                        />
                        <AppButton
                            size="sm"
                            variant="quiet"
                            aria-label="Mês seguinte"
                            :disabled="!report.next"
                            @click="report.next && navigate(report.next)"
                            ><ChevronRight class="size-4" aria-hidden="true"
                        /></AppButton>
                    </div>
                    <AppButton
                        external
                        :href="file('xlsx')"
                        :class="{ 'pointer-events-none opacity-50': dirty }"
                        :aria-disabled="dirty"
                        @click="dirty && $event.preventDefault()"
                        ><ArrowDownToLine class="size-4" />Excel</AppButton
                    >
                </template>
            </TitleBar>
            <div class="space-y-7 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="report.stale || warning"
                    role="alert"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--ui-well)] px-4 py-3 text-sm"
                >
                    <span>{{
                        warning ||
                        'Os dados mudaram depois da última revisão. Confira os passos novamente.'
                    }}</span>
                    <AppButton
                        v-if="warning"
                        size="sm"
                        external
                        :href="periodHref(report.month)"
                        ><RefreshCw class="size-3.5" />Actualizar</AppButton
                    >
                </div>
                <section
                    aria-label="Resumo financeiro"
                    class="border-b border-[var(--ui-line)] pb-7"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 text-[0.8125rem] text-[var(--ui-ink-2)]"
                    >
                        <p>
                            {{ displayDate(report.from) }} –
                            {{ displayDate(report.to) }} ·
                            {{ report.current ? 'Mês em curso' : 'Produção' }} ·
                            {{ report.companyName }}
                        </p>
                        <div
                            v-if="report.totals.length > 1"
                            class="flex flex-wrap gap-1"
                            role="group"
                            aria-label="Moeda"
                        >
                            <AppButton
                                v-for="group in report.totals"
                                :key="group.currency"
                                size="sm"
                                :variant="
                                    selected === group.currency
                                        ? 'ink'
                                        : 'quiet'
                                "
                                :aria-pressed="selected === group.currency"
                                @click="selected = group.currency"
                                >{{ group.currency }}</AppButton
                            >
                        </div>
                    </div>
                    <dl
                        class="mt-5 grid grid-cols-2 gap-x-5 gap-y-6 md:grid-cols-3 2xl:grid-cols-6"
                    >
                        <div
                            v-for="[key, label] in labels"
                            :key="key"
                            class="min-w-0"
                        >
                            <dt class="text-[0.8125rem] text-[var(--ui-ink-2)]">
                                {{ label }}
                            </dt>
                            <dd
                                class="mt-1.5 text-xl leading-tight font-[630] tracking-[-0.03em] wrap-anywhere tabular-nums sm:text-2xl"
                            >
                                {{ displayMoney(total[key], total.currency) }}
                            </dd>
                        </div>
                    </dl>
                    <p class="mt-4 text-xs/5 text-[var(--ui-ink-3)]">
                        Vendas após notas de crédito. Recebimentos pela data do
                        documento. Saldos até {{ displayDate(report.to) }},
                        incluindo meses anteriores. As despesas por conferir
                        ficam fora do saldo a pagar.
                    </p>
                </section>
                <div
                    class="grid min-w-0 items-start gap-9 xl:grid-cols-[minmax(0,1.65fr)_minmax(19rem,1fr)] xl:gap-12"
                >
                    <section aria-labelledby="review-title" class="min-w-0">
                        <div
                            class="mb-3 flex flex-wrap items-baseline justify-between gap-2"
                        >
                            <h2
                                id="review-title"
                                class="text-lg font-semibold tracking-tight"
                            >
                                Revisão do mês
                            </h2>
                            <span
                                class="text-sm text-[var(--ui-ink-2)] tabular-nums"
                                aria-live="polite"
                                >{{ progress }} de
                                {{ report.checks.length }} concluídos</span
                            >
                        </div>
                        <div class="mb-3 flex gap-1" aria-hidden="true">
                            <span
                                v-for="step in report.checks"
                                :key="step.key"
                                class="h-1 flex-1 rounded-full"
                                :class="
                                    done(step)
                                        ? 'bg-teal-600'
                                        : 'bg-[var(--ui-line)]'
                                "
                            ></span>
                        </div>
                        <p
                            v-if="report.history.unreadable"
                            role="alert"
                            class="text-sm text-[var(--ui-critical)]"
                        >
                            Há resumos da Caixa AGT que não foi possível ler.
                            Consulte a origem antes de concluir.
                        </p>
                        <ul class="divide-y divide-[var(--ui-hairline)]">
                            <li
                                v-for="step in report.checks"
                                :key="step.key"
                                class="flex items-start gap-3 py-4"
                            >
                                <component
                                    :is="step.manual ? 'button' : 'div'"
                                    :type="step.manual ? 'button' : undefined"
                                    :role="step.manual ? 'checkbox' : undefined"
                                    :aria-checked="
                                        step.manual ? done(step) : undefined
                                    "
                                    :disabled="step.manual && form.processing"
                                    class="flex min-w-0 flex-1 items-start gap-3 rounded-sm text-start focus-ring"
                                    @click="flip(step)"
                                >
                                    <span
                                        v-if="step.manual"
                                        class="mt-0.5 grid size-[1.125rem] shrink-0 place-items-center rounded-[5px] border"
                                        :class="
                                            done(step)
                                                ? 'border-teal-700 bg-teal-700 text-white'
                                                : 'border-[var(--ui-ink-3)]'
                                        "
                                        ><Check
                                            v-if="done(step)"
                                            class="size-3.5"
                                            aria-hidden="true"
                                    /></span>
                                    <CircleCheck
                                        v-else-if="step.done"
                                        class="mt-0.5 size-[1.125rem] shrink-0 text-teal-700"
                                        aria-label="Verificado"
                                    />
                                    <Minus
                                        v-else
                                        class="mt-0.5 size-[1.125rem] shrink-0 text-[var(--ui-critical)]"
                                        aria-label="Por resolver"
                                    />
                                    <span class="space-y-1"
                                        ><span
                                            class="block text-sm font-semibold"
                                            >{{ step.title }}</span
                                        ><span
                                            class="block text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                            >{{ step.detail }}</span
                                        ></span
                                    >
                                </component>
                                <Link
                                    v-if="links[step.key]"
                                    :href="links[step.key]"
                                    :aria-label="'Abrir · ' + step.title"
                                    class="rounded-md p-1.5 text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)]"
                                    ><ArrowUpRight
                                        class="size-4"
                                        aria-hidden="true"
                                /></Link>
                            </li>
                        </ul>
                        <p
                            v-if="report.completed && !dirty"
                            class="mt-4 text-sm text-teal-700"
                        >
                            Revisão concluída em {{ report.completed }} · Luanda
                        </p>
                        <div v-else class="mt-4 flex flex-wrap gap-2">
                            <AppButton
                                :disabled="form.processing || !dirty"
                                @click="record(false)"
                                >Guardar progresso</AppButton
                            >
                            <AppButton
                                variant="ink"
                                :disabled="
                                    form.processing ||
                                    progress !== report.checks.length
                                "
                                @click="record(true)"
                                >Concluir revisão</AppButton
                            >
                        </div>
                    </section>
                    <aside class="min-w-0 space-y-7">
                        <section class="space-y-4">
                            <div>
                                <h2
                                    class="text-lg font-semibold tracking-tight"
                                >
                                    Impostos
                                </h2>
                                <p
                                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)]"
                                >
                                    {{
                                        report.regime || 'Regime por confirmar'
                                    }}
                                </p>
                            </div>
                            <dl class="space-y-3 text-sm">
                                <div
                                    class="flex flex-wrap justify-between gap-2"
                                >
                                    <dt>IVA nas vendas</dt>
                                    <dd class="font-semibold tabular-nums">
                                        {{
                                            displayMoney(
                                                total.vat,
                                                total.currency,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div
                                    class="flex flex-wrap justify-between gap-2"
                                >
                                    <dt>Impostos nas compras</dt>
                                    <dd class="font-semibold tabular-nums">
                                        {{
                                            displayMoney(
                                                total.purchaseTax,
                                                total.currency,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <template
                                    v-if="
                                        report.simplified &&
                                        total.currency === 'AOA'
                                    "
                                >
                                    <div
                                        class="flex flex-wrap justify-between gap-2"
                                    >
                                        <dt>Estimativa simplificada</dt>
                                        <dd class="font-semibold tabular-nums">
                                            {{
                                                displayMoney(
                                                    report.simplified.estimate,
                                                    'AOA',
                                                )
                                            }}
                                        </dd>
                                    </div>
                                    <div
                                        class="flex flex-wrap justify-between gap-2"
                                    >
                                        <dt>Recebimentos a rever</dt>
                                        <dd class="tabular-nums">
                                            {{
                                                displayMoney(
                                                    report.simplified.review,
                                                    'AOA',
                                                )
                                            }}
                                        </dd>
                                    </div>
                                </template>
                            </dl>
                            <p
                                v-if="report.counts.taxIncomplete"
                                class="text-sm text-[var(--ui-critical)]"
                            >
                                Há vendas com impostos sem IVA discriminado. O
                                valor pode estar incompleto.
                            </p>
                            <p
                                class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                            >
                                O IVA das vendas soma as linhas identificadas
                                como IVA. Confirme com o contabilista quais os
                                impostos das compras que pode deduzir.
                            </p>
                        </section>
                        <section
                            class="space-y-4 border-t border-[var(--ui-line)] pt-6"
                        >
                            <h2 class="text-lg font-semibold tracking-tight">
                                Para o contabilista
                            </h2>
                            <p class="text-sm/6 text-[var(--ui-ink-2)]">
                                O ZIP inclui o relatório Excel com todas as
                                moedas, saldos e movimentos. Escolha os
                                ficheiros adicionais.
                            </p>
                            <ToggleSwitch
                                v-if="report.counts.proofs"
                                v-model="proofs"
                                ><template #label
                                    >Comprovativos ({{
                                        report.counts.proofs
                                    }})</template
                                ><template #description
                                    >Inclui os anexos privados das despesas e
                                    pagamentos do período.</template
                                ></ToggleSwitch
                            >
                            <ToggleSwitch v-model="saft"
                                ><template #label>SAF-T de facturação</template
                                ><template #description
                                    >XML validado para arquivo e
                                    revisão.</template
                                ></ToggleSwitch
                            >
                            <p
                                v-if="dirty"
                                class="text-sm text-[var(--ui-ink-2)]"
                            >
                                Guarde as alterações antes de exportar.
                            </p>
                            <AppButton v-if="dirty" disabled
                                ><FolderDown class="size-4" />Preparar
                                ZIP</AppButton
                            >
                            <AppButton
                                v-else
                                external
                                :href="file('zip')"
                                variant="ink"
                                ><FolderDown class="size-4" />Descarregar
                                ZIP</AppButton
                            >
                            <p class="text-xs/5 text-[var(--ui-ink-3)]">
                                Só descarrega os ficheiros. Nenhum dado é
                                enviado à AGT ou ao contabilista.
                            </p>
                        </section>
                    </aside>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
