<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Inbox,
    Search,
    ShieldCheck,
} from '@lucide/vue';
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import PageStat from '@/components/PageStat.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TitleBar from '@/components/TitleBar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { compare, mergeListing, purchases } from '@/lib/agt-inbox';
import type {
    Direction,
    Scope,
    DocumentRow,
    Listing,
    InboxResult,
} from '@/lib/agt-inbox';
import { show as connection } from '@/routes/agt/connection';
import { index as monitor } from '@/routes/agt/submissions';

const props = defineProps<{
    company: string;
    companyName: string;
    nif: string;
    connected: boolean;
    start: string;
    today: string;
}>();
const start = ref(props.start);
const end = ref(props.today);
const direction = ref<Scope>('BOTH');
const active = ref<Direction>('EMITIDAS');
const lists = ref<Partial<Record<Direction, Listing>>>({});
const local = ref<DocumentRow[] | null>(null);
const pasted = ref('');
const imported = ref<DocumentRow[] | null>(null);
const warning = ref('');
const search = ref('');
const filter = ref('all');
const directions: Direction[] = ['EMITIDAS', 'RECEBIDAS'];
const names = { EMITIDAS: 'Emitidas', RECEBIDAS: 'Recebidas' };
const acceptance = { N: 'Por confirmar', V: 'Confirmada', R: 'Rejeitada' };
const periodOk = computed(
    () =>
        !!start.value &&
        !!end.value &&
        start.value <= end.value &&
        end.value <= props.today &&
        start.value >= '2000-01-01' &&
        Date.parse(end.value) - Date.parse(start.value) <= 30 * 86400000,
);
const listing = computed(() => lists.value[active.value]);
const issued = computed(() => active.value === 'EMITIDAS');
const book = computed(() => (issued.value ? local.value : imported.value));
const matches = computed(() =>
    listing.value ? compare(listing.value, book.value, active.value) : [],
);
const matched = computed(
    () => matches.value.filter((match) => match.label === 'Confere').length,
);
function searchable(value: string) {
    return value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}
const query = computed(() => searchable(search.value.trim()));
const searchLabel = computed(() =>
    issued.value ? 'Número ou NIF do emitente' : 'Fornecedor, NIF ou número',
);
const visible = computed(() =>
    matches.value.filter(
        ({ row, label }) =>
            (filter.value === 'all' ||
                (filter.value === 'review' && label !== 'Confere') ||
                filter.value === label ||
                (filter.value === 'pending' && row.acceptance === 'N') ||
                (filter.value === 'rejected' && row.acceptance === 'R')) &&
            (!query.value ||
                searchable(
                    [row.number, row.supplier, row.supplierName].join(' '),
                ).includes(query.value)),
    ),
);
const format = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const money = (value: number | undefined | null, currency: string) =>
    value == null
        ? '—'
        : format.format(value / 100) +
          ' ' +
          (currency === 'AOA' ? 'Kz' : currency);
const date = (value: string) => value.split('-').reverse().join('/');
function clearResults() {
    lists.value = {};
    local.value = null;
    pasted.value = '';
    imported.value = null;
    warning.value = '';
    search.value = '';
    filter.value = 'all';
}
function receive(result: InboxResult) {
    if (result.start !== start.value || result.end !== end.value) {
        return;
    }

    if (result.page === 0) {
        lists.value = {};
        local.value = null;
        active.value =
            direction.value === 'RECEBIDAS' ? 'RECEBIDAS' : 'EMITIDAS';
        search.value = '';
        filter.value = 'all';
    }

    for (const key of directions) {
        const part = result.lists[key];

        if (part) {
            lists.value[key] = mergeListing(
                lists.value[key],
                part,
                result.page,
            );

            if (key === 'EMITIDAS' && 'rows' in part) {
                local.value = result.local ?? null;
            }
        }
    }
}
function comparePurchases() {
    try {
        imported.value = purchases(pasted.value, start.value, end.value);
        warning.value = '';
        filter.value = 'all';
        pasted.value = '';
    } catch (error) {
        warning.value = (error as Error).message;
    }
}
watch(
    [start, end, direction, () => props.company, () => props.nif],
    clearResults,
);
watch(active, () => {
    filter.value = 'all';
    search.value = '';
});
onMounted(() => window.addEventListener('pagehide', clearResults));
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', clearResults);
    clearResults();
});
</script>
<template>
    <AppLayout>
        <Head title="Caixa AGT" />
        <TitleBar section="Fiscal" title="Caixa AGT">
            <template #actions
                ><AppButton size="sm" :href="monitor.url()"
                    >Monitor AGT</AppButton
                ></template
            >
        </TitleBar>
        <div class="space-y-6 px-4 pb-14 sm:px-6">
            <section
                class="space-y-4 rounded-xl border border-[var(--ui-line)] p-4 sm:p-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="font-semibold">{{ companyName }}</h2>
                        <p class="text-sm text-[var(--ui-ink-2)]">
                            NIF {{ nif }} · Produção
                        </p>
                    </div>
                    <span
                        class="inline-flex items-center gap-1.5 text-sm font-medium text-[var(--ui-positive)]"
                        ><ShieldCheck class="size-4" aria-hidden="true" />Só
                        leitura</span
                    >
                </div>
                <template v-if="connected">
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="min-w-0 grow text-sm font-medium"
                            >Facturas
                            <select
                                v-model="direction"
                                class="mt-1 block form-input w-full"
                            >
                                <option value="BOTH">
                                    Emitidas e recebidas
                                </option>
                                <option value="EMITIDAS">Emitidas</option>
                                <option value="RECEBIDAS">Recebidas</option>
                            </select></label
                        >
                        <label class="min-w-0 grow text-sm font-medium"
                            >De<input
                                type="date"
                                v-model="start"
                                min="2000-01-01"
                                :max="today"
                                class="mt-1 block form-input w-full"
                        /></label>
                        <label class="min-w-0 grow text-sm font-medium"
                            >Até<input
                                type="date"
                                v-model="end"
                                :min="start"
                                :max="today"
                                class="mt-1 block form-input w-full"
                        /></label>
                        <DeviceApproval
                            v-if="periodOk"
                            :key="company + start + end + direction"
                            purpose="inbox"
                            :expected-nif="nif"
                            :context="{
                                company,
                                direction,
                                start,
                                end,
                                page: 0,
                            }"
                            @inbox="receive"
                        />
                    </div>
                    <p
                        v-if="!periodOk"
                        role="alert"
                        class="text-sm text-red-700 dark:text-red-300"
                    >
                        Seleccione até 31 dias consecutivos, sem ultrapassar a
                        data de hoje.
                    </p>
                    <p v-else class="text-sm text-[var(--ui-ink-2)]">
                        Até 31 dias por consulta. O representante aprova cada
                        página no dispositivo. Ao sair ou mudar o período, os
                        dados são apagados deste ecrã.
                    </p>
                </template>
                <template v-else
                    ><p>
                        Verifique a ligação de produção e a chave do
                        representante antes de consultar as facturas.
                    </p>
                    <AppButton :href="connection.url()"
                        >Ligação AGT</AppButton
                    ></template
                >
            </section>
            <div
                v-if="!listing && connected"
                class="mx-auto max-w-lg py-12 text-center"
            >
                <Inbox
                    class="mx-auto mb-4 size-9 text-[var(--ui-gold-ink)]"
                    aria-hidden="true"
                />
                <h2 class="text-lg font-semibold">
                    Confira as facturas da empresa
                </h2>
                <p class="mt-2 text-sm/6 text-[var(--ui-ink-2)]">
                    Compare as vendas com o registo da Facturac e as facturas de
                    fornecedores com a sua lista de compras. A consulta não
                    altera documentos nem confirma compras.
                </p>
            </div>
            <template v-if="listing">
                <div
                    class="flex flex-wrap items-center gap-2 border-b border-[var(--ui-line)] pb-3"
                >
                    <template v-for="key in directions" :key="key">
                        <AppButton
                            v-if="lists[key]"
                            :variant="active === key ? 'ink' : 'quiet'"
                            :aria-pressed="active === key"
                            @click="active = key"
                        >
                            <component
                                :is="
                                    key === 'EMITIDAS'
                                        ? ArrowUpRight
                                        : ArrowDownLeft
                                "
                                class="size-4"
                                aria-hidden="true"
                            />{{ names[key] }} ·
                            {{
                                lists[key]?.error ? '!' : lists[key]?.total
                            }}</AppButton
                        >
                    </template>
                    <AppButton
                        variant="quiet"
                        class="ml-auto"
                        @click="clearResults"
                        >Limpar dados</AppButton
                    >
                </div>
                <p
                    v-if="listing.error"
                    role="alert"
                    class="rounded-lg bg-[var(--ui-well)] p-4 text-sm"
                >
                    {{ listing.error }} A comparação não está concluída.
                </p>
                <template v-if="!listing.error || listing.rows.length">
                    <dl
                        class="grid grid-cols-2 gap-y-4 sm:grid-cols-4"
                        aria-live="polite"
                    >
                        <PageStat
                            label="Na AGT"
                            :value="listing.total"
                            :detail="listing.rows.length + ' consultadas'"
                        />
                        <PageStat
                            :label="issued ? 'Na Facturac' : 'Nas compras'"
                            :value="book?.length ?? '—'"
                        />
                        <PageStat
                            label="Conferem"
                            :value="book ? matched : '—'"
                        />
                        <PageStat
                            label="A rever"
                            :value="book ? matches.length - matched : '—'"
                        />
                    </dl>
                    <p
                        v-if="listing.rows.some((row) => row.summary)"
                        role="status"
                        class="text-sm"
                    >
                        A AGT devolveu dados parciais. O traço indica um campo
                        em falta. Confira estes documentos no
                        <a
                            class="font-semibold underline"
                            href="https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consulta"
                            target="_blank"
                            rel="noopener noreferrer"
                            >Portal do Contribuinte</a
                        >. Sem o NIF do fornecedor, a lista não permite
                        identificar compras em falta.
                    </p>
                    <p v-if="issued && !book" role="alert">
                        Há mais de 5 000 documentos locais. Reduza o período
                        para comparar.
                    </p>
                    <details
                        v-if="!issued"
                        class="rounded-xl border border-[var(--ui-line)] p-4"
                    >
                        <summary class="cursor-pointer font-semibold">
                            {{
                                imported
                                    ? 'Compras comparadas · ' + imported.length
                                    : 'Comparar com as minhas compras'
                            }}
                        </summary>
                        <div class="mt-3 space-y-3 text-sm/6">
                            <p>
                                Copie do Excel até 5 000 linhas do mesmo
                                período, sem cabeçalho. Separe as colunas por
                                tabulações ou ponto e vírgula. Use o NIF do
                                fornecedor, número completo, data, total sem
                                separador de milhares e moeda (por defeito AOA).
                                Estes dados ficam no navegador.
                            </p>
                            <label class="block font-medium"
                                >Registo de compras<textarea
                                    v-model="pasted"
                                    autocomplete="off"
                                    spellcheck="false"
                                    :placeholder="
                                        '5000000000;FT EXEMPLO/1;' +
                                        start +
                                        ';11400,00;AOA'
                                    "
                                    class="mt-2 block form-input w-full"
                                    rows="3"
                                    maxlength="700000"
                                />
                            </label>
                            <p v-if="warning" role="alert">{{ warning }}</p>
                            <div class="flex flex-wrap gap-2">
                                <AppButton
                                    variant="ink"
                                    @click="comparePurchases"
                                    >Comparar compras</AppButton
                                ><AppButton
                                    @click="
                                        imported = null;
                                        pasted = '';
                                        warning = '';
                                        filter = 'all';
                                    "
                                    >Limpar compras</AppButton
                                >
                            </div>
                        </div>
                    </details>
                    <div
                        v-if="listing.more"
                        class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[var(--ui-well)] p-4 text-sm"
                    >
                        <p>
                            Comparação parcial. Consulte as restantes páginas
                            antes de identificar ausências na AGT.
                        </p>
                        <DeviceApproval
                            :key="active + listing.next"
                            purpose="inbox"
                            :expected-nif="nif"
                            :context="{
                                company,
                                direction: active,
                                start,
                                end,
                                page: listing.next,
                            }"
                            @inbox="receive"
                        />
                    </div>
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="relative min-w-0 grow text-sm"
                            ><span class="sr-only"
                                >Pesquisar por {{ searchLabel }}</span
                            ><Search
                                class="absolute top-3 left-3 size-4"
                                aria-hidden="true" /><input
                                v-model="search"
                                type="search"
                                autocomplete="off"
                                class="block form-input w-full pl-10"
                                :placeholder="searchLabel"
                        /></label>
                        <label
                            ><span class="sr-only">Filtrar resultados</span
                            ><select
                                v-model="filter"
                                class="form-input text-sm"
                            >
                                <option value="all">Todos os resultados</option>
                                <option value="review">A rever</option>
                                <option>Confere</option>
                                <option>Divergência</option>
                                <option>Só na AGT</option>
                                <option>
                                    {{
                                        issued
                                            ? 'Só na Facturac'
                                            : 'Só nas compras'
                                    }}
                                </option>
                                <option>Duplicado</option>
                                <option>Dados parciais</option>
                                <option v-if="!issued">
                                    Possível correspondência
                                </option>
                                <option value="pending">
                                    Por confirmar pelo comprador
                                </option>
                                <option value="rejected">
                                    Rejeitadas pelo comprador
                                </option>
                            </select></label
                        >
                    </div>
                    <div
                        class="divide-y divide-[var(--ui-line)] border-y border-[var(--ui-line)]"
                    >
                        <p
                            v-if="!visible.length"
                            class="py-9 text-center text-sm text-[var(--ui-ink-2)]"
                        >
                            {{
                                matches.length
                                    ? 'Nenhum resultado para este filtro.'
                                    : 'Sem documentos no período consultado.'
                            }}
                        </p>
                        <details
                            v-for="item in visible"
                            :key="item.key"
                            class="group py-4"
                        >
                            <summary
                                class="cursor-pointer list-none rounded-lg focus-ring"
                            >
                                <div
                                    class="grid grid-cols-1 items-center gap-2 sm:grid-cols-[1.4fr_1fr_1fr_1fr_auto]"
                                >
                                    <div class="min-w-0">
                                        <p
                                            v-if="
                                                !issued && item.row.supplierName
                                            "
                                            class="font-semibold wrap-anywhere"
                                        >
                                            {{ item.row.supplierName }}
                                        </p>
                                        <span
                                            :class="
                                                !issued && item.row.supplierName
                                                    ? 'text-sm'
                                                    : 'font-semibold'
                                            "
                                            class="wrap-anywhere"
                                            >{{ item.row.number }}</span
                                        >
                                        <p
                                            class="mt-1 text-xs text-[var(--ui-ink-2)]"
                                        >
                                            {{ date(item.row.date) }} · NIF
                                            {{ item.row.supplier || '—' }}
                                        </p>
                                    </div>
                                    <span class="text-sm tabular-nums">{{
                                        money(item.row.gross, item.row.currency)
                                    }}</span>
                                    <span
                                        class="text-xs text-[var(--ui-ink-2)]"
                                        >{{
                                            item.agt?.acceptance
                                                ? acceptance[
                                                      item.agt.acceptance
                                                  ] + ' pelo comprador'
                                                : '—'
                                        }}</span
                                    >
                                    <div>
                                        <StatusBadge
                                            :label="item.label"
                                            :tone="
                                                item.label === 'Confere'
                                                    ? 'success'
                                                    : item.label ===
                                                        'Por comparar'
                                                      ? 'neutral'
                                                      : 'warning'
                                            "
                                        />
                                    </div>
                                    <span
                                        class="text-sm font-semibold text-[var(--ui-gold-ink)] group-open:underline"
                                        >Detalhes</span
                                    >
                                </div>
                            </summary>
                            <div
                                class="mt-3 space-y-2 rounded-lg bg-[var(--ui-well)] p-4 text-sm/6"
                            >
                                <p
                                    v-if="item.differences.length"
                                    class="font-semibold"
                                >
                                    Reveja {{ item.differences.join(' · ') }}
                                </p>
                                <p
                                    v-for="(row, i) in item.external"
                                    :key="'agt' + i"
                                >
                                    AGT · {{ date(row.date) }} · Líquido
                                    {{ money(row.net, row.currency) }} · IVA
                                    {{ money(row.tax, row.currency) }} · Total
                                    {{ money(row.gross, row.currency) }} ·
                                    {{
                                        row.status === 'C'
                                            ? 'Correcção'
                                            : row.status === 'N'
                                              ? 'Normal'
                                              : 'Estado não disponível'
                                    }}
                                </p>
                                <p
                                    v-for="(row, i) in item.internal"
                                    :key="'local' + i"
                                >
                                    {{ issued ? 'Facturac' : 'Compras' }} ·
                                    {{ date(row.date) }} ·
                                    <template v-if="issued"
                                        >Líquido
                                        {{ money(row.net, row.currency) }} · IVA
                                        {{ money(row.tax, row.currency) }}
                                        · </template
                                    >Total {{ money(row.gross, row.currency) }}
                                </p>
                                <p v-if="!issued && item.agt?.supplier">
                                    {{
                                        item.agt.supplierName
                                            ? 'Nome do fornecedor consultado no cadastro da AGT.'
                                            : 'Nome indisponível no cadastro da AGT. Confira o NIF do fornecedor.'
                                    }}
                                </p>
                                <p v-if="item.candidate">
                                    O número, o tipo, a data, o total e a moeda
                                    coincidem com uma compra. Confira o NIF
                                    {{ item.candidate.supplier }} da sua lista
                                    com o emitente no Portal do Contribuinte.
                                    Esta sugestão não conta como conferida.
                                </p>
                                <p v-if="item.agt?.references?.length">
                                    Notas associadas ·
                                    {{ item.agt.references.join(', ') }}
                                </p>
                                <p v-if="item.agt?.payments?.length">
                                    Recibos associados ·
                                    {{ item.agt.payments.join(', ') }}
                                </p>
                                <p v-if="item.label === 'Só na AGT' && issued">
                                    Pode ser uma venda de outro programa.
                                    Confirme a origem antes de tomar qualquer
                                    medida.
                                </p>
                                <p v-if="!item.agt">
                                    Confira o período e o estado do pedido antes
                                    de repetir qualquer operação.
                                </p>
                            </div>
                        </details>
                    </div>
                    <p class="text-xs/5 text-[var(--ui-ink-2)]">
                        A comparação verifica os dados disponíveis no período
                        seleccionado. O estado do comprador é independente da
                        validação fiscal. Para acompanhar uma submissão, use o
                        Monitor AGT.
                    </p>
                </template>
            </template>
        </div>
    </AppLayout>
</template>
