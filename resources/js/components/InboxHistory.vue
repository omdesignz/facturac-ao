<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import {
    Archive,
    ArrowLeft,
    ArrowRight,
    FileSearch,
    History,
    LoaderCircle,
} from '@lucide/vue';
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import SearchField from '@/components/SearchField.vue';
import SelectInput from '@/components/SelectInput.vue';
import { correctionReasons } from '@/lib/agt-inbox';
import type { DocumentRow, Direction, Scope } from '@/lib/agt-inbox';
import { displayDate } from '@/lib/dates';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import { search } from '@/routes/agt/history';

interface Snapshot extends DocumentRow {
    checked: string;
    revision: number;
    changes: string[];
    direction: Direction;
}
interface HistoryPage {
    rows: Snapshot[];
    more: boolean;
    page: number;
}
const props = defineProps<{
    company: string;
    connected: boolean;
    today: string;
}>();
const emit = defineEmits<{ lookup: [row: DocumentRow] }>();
const term = ref('');
const month = ref('');
const direction = ref<Scope>('BOTH');
const versions = ref<Snapshot>();
const page = ref<HistoryPage>();
const error = ref('');
const title = ref<HTMLElement | null>(null);
const query = useHttp<Record<string, never>, HistoryPage>({});
const months = computed(() => {
    const today = new Date(props.today + 'T00:00:00Z');
    const format = new Intl.DateTimeFormat('pt-AO', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    });
    const options = [{ value: '', label: 'Todos os meses' }];

    for (let i = 0; i < 24; i++) {
        const date = new Date(
            Date.UTC(today.getUTCFullYear(), today.getUTCMonth() - i, 1),
        );
        const label = format.format(date);
        options.push({
            value: date.toISOString().slice(0, 7),
            label: label.charAt(0).toUpperCase() + label.slice(1),
        });
    }

    return options;
});
const directions: { label: string; value: Scope }[] = [
    { label: 'Todos os documentos', value: 'BOTH' },
    { label: 'Emitidas', value: 'EMITIDAS' },
    { label: 'Recebidas', value: 'RECEBIDAS' },
];
let turn = 0;
let timer: number | undefined;
function clear() {
    turn++;
    window.clearTimeout(timer);
    query.cancel();
    page.value = undefined;
    error.value = '';
}
async function load(number = 1) {
    clear();
    const id = turn;
    const source = versions.value;
    const data = source
        ? {
              direction: source.direction,
              number: purchaseReference(source),
              issuer: source.supplier,
          }
        : {
              direction: direction.value,
              month: month.value,
              search: term.value.trim(),
          };

    try {
        const result = await query
            .transform(() => ({
                company: props.company,
                page: number,
                ...data,
            }))
            .submit(search(), {
                onHttpException: ({ status }) => {
                    if (id === turn) {
                        error.value =
                            status === 429
                                ? 'Aguarde um minuto antes de tentar novamente.'
                                : 'Não foi possível abrir o histórico. Confirme o acesso à empresa.';
                    }

                    return false;
                },
            });

        if (id === turn) {
            if (!Array.isArray(result?.rows)) {
                throw new Error();
            }

            page.value = result;
        }
    } catch {
        if (id === turn && !error.value) {
            error.value = 'Não foi possível ler o histórico desta empresa.';
        }
    } finally {
        if (id === turn) {
            query.response = null;
            query.transform(() => ({}));
        }
    }
}
function showVersions(row?: Snapshot) {
    versions.value = row;
    void load();
    title.value?.focus();
}
function reset() {
    direction.value = 'BOTH';
    term.value = '';
    month.value = '';
}
function forget() {
    versions.value = undefined;
    reset();
    clear();
}
watch(
    [term, direction, month],
    () => {
        clear();
        timer = window.setTimeout(() => void load(), 320);
    },
    { flush: 'sync' },
);
onMounted(() => {
    window.addEventListener('pagehide', forget);
    void load();
});
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', forget);
    clear();
});
</script>

<template>
    <section class="pt-1">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="max-w-2xl">
                <h2
                    tabindex="-1"
                    ref="title"
                    class="font-semibold tracking-[-0.015em] wrap-anywhere"
                >
                    {{
                        versions
                            ? 'Versões de ' + purchaseReference(versions)
                            : 'Histórico guardado'
                    }}
                </h2>
                <p class="mt-1 text-[0.84375rem]/5 text-[var(--ui-ink-2)]">
                    {{
                        versions
                            ? 'A versão mais recente aparece primeiro. As datas de consulta seguem a hora de Luanda.'
                            : 'Resumos guardados pela empresa, incluindo vendas de outros programas. Não alteram os totais do Facturac nem substituem os originais.'
                    }}
                </p>
            </div>
            <AppButton v-if="versions" size="sm" @click="showVersions()"
                ><ArrowLeft class="size-4" aria-hidden="true" />Voltar ao
                histórico</AppButton
            >
        </div>
        <div
            v-if="!versions"
            class="mt-5 grid min-w-0 items-center gap-2 sm:grid-cols-2 lg:grid-cols-[minmax(10rem,1fr)_13rem_13rem]"
        >
            <SearchField
                v-model="term"
                label="Pesquisar histórico por NIF ou número"
                placeholder="NIF ou número do documento"
                class="w-full! max-lg:sm:col-span-2"
            />
            <SelectInput
                v-model="direction"
                aria-label="Tipo de consulta"
                :options="directions"
            />
            <SelectInput
                v-model="month"
                aria-label="Mês de emissão"
                :options="months"
            />
        </div>
        <div class="mt-5 border-t border-[var(--ui-hairline)]">
            <div
                v-if="error"
                role="alert"
                class="flex flex-wrap items-center gap-3 py-6 text-sm text-[var(--ui-warning)]"
            >
                {{ error }}
                <AppButton size="sm" @click="load()"
                    >Tentar novamente</AppButton
                >
            </div>
            <div
                v-else-if="!page"
                role="status"
                class="flex items-center justify-center gap-2 py-14 text-sm text-[var(--ui-ink-2)]"
            >
                <LoaderCircle class="size-4 motion-safe:animate-spin" />A abrir
                o histórico…
            </div>
            <div
                v-else-if="!page.rows.length"
                class="mx-auto max-w-sm py-12 text-center"
            >
                <Archive
                    class="mx-auto mb-4 size-7 text-[var(--ui-ink-3)]"
                    :stroke-width="1.5"
                    aria-hidden="true"
                />
                <h3 class="font-semibold">
                    {{
                        term || month || direction !== 'BOTH'
                            ? 'Sem resultados'
                            : 'Ainda não há documentos guardados'
                    }}
                </h3>
                <AppButton
                    v-if="term || month || direction !== 'BOTH'"
                    class="mt-3"
                    @click="reset"
                    >Limpar filtros</AppButton
                >
                <p v-else class="mt-2 text-sm/6 text-[var(--ui-ink-2)]">
                    Consulte um período, abra os detalhes de uma factura e
                    escolha Guardar no histórico.
                </p>
            </div>
            <template v-else>
                <article
                    v-for="row in page.rows"
                    :key="
                        [
                            row.direction,
                            row.supplier,
                            row.number,
                            row.revision,
                        ].join('|')
                    "
                    class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-2 border-b border-[var(--ui-hairline)] py-4 text-sm sm:gap-x-6 lg:grid-cols-[minmax(0,1fr)_minmax(11rem,0.75fr)_8.75rem_13.75rem]"
                >
                    <div class="min-w-0 wrap-anywhere">
                        <p class="font-semibold">
                            {{ purchaseReference(row) }}
                        </p>
                        <p class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)]">
                            {{
                                row.direction === 'EMITIDAS'
                                    ? 'Emitida'
                                    : row.supplierName || 'Recebida'
                            }}
                            · {{ displayDate(row.date) }}
                        </p>
                    </div>
                    <div
                        class="text-[0.8125rem] text-[var(--ui-ink-2)] tabular-nums max-lg:col-span-full max-lg:row-start-2 max-lg:flex max-lg:flex-wrap max-lg:justify-between max-lg:gap-x-2 max-lg:gap-y-1"
                    >
                        <p>Emitente · NIF {{ row.supplier }}</p>
                        <p class="lg:mt-1">
                            {{ row.checked }} · v{{ row.revision }}
                        </p>
                    </div>
                    <div
                        class="max-w-[8rem] text-end text-[0.8125rem] wrap-anywhere sm:max-w-[13rem]"
                    >
                        <p class="text-sm font-semibold tabular-nums">
                            {{
                                row.gross === null
                                    ? '—'
                                    : displayMoney(row.gross, row.currency)
                            }}
                        </p>
                        <p class="mt-1 text-[var(--ui-ink-2)]">
                            {{
                                row.status === 'A'
                                    ? 'Anulado'
                                    : row.status === 'C'
                                      ? 'Correcção'
                                      : row.summary
                                        ? 'Dados parciais'
                                        : row.status === 'N'
                                          ? 'Normal'
                                          : 'Sem estado'
                            }}
                        </p>
                    </div>
                    <div
                        class="flex flex-wrap justify-end gap-1 max-lg:order-last max-lg:col-span-full max-lg:empty:hidden"
                    >
                        <AppButton
                            v-if="!versions && row.revision > 1"
                            size="sm"
                            variant="quiet"
                            @click="showVersions(row)"
                        >
                            <History class="size-4" aria-hidden="true" />{{
                                row.revision
                            }}
                            versões
                        </AppButton>
                        <AppButton
                            v-if="
                                connected &&
                                (!versions ||
                                    row.revision === versions.revision)
                            "
                            size="sm"
                            :aria-label="
                                'Voltar a consultar ' + purchaseReference(row)
                            "
                            @click="emit('lookup', row)"
                        >
                            <FileSearch
                                class="size-4"
                                aria-hidden="true"
                            />Consultar
                        </AppButton>
                    </div>
                    <div
                        v-if="
                            row.changes.length ||
                            correctionReasons(row).length ||
                            row.payments?.length ||
                            row.acceptance === 'R' ||
                            versions
                        "
                        class="col-span-full space-y-1 text-[0.8125rem]/5 wrap-anywhere text-[var(--ui-ink-2)]"
                    >
                        <p
                            v-if="row.changes.length"
                            class="text-[var(--ui-warning)]"
                        >
                            Mudou · {{ row.changes.join(' · ') }}
                        </p>
                        <p v-if="row.acceptance === 'R'">
                            Rejeitada pelo adquirente
                        </p>
                        <p v-if="row.corrects">Corrige {{ row.corrects }}</p>
                        <p v-if="row.references?.length">
                            Notas · {{ row.references.join(' · ') }}
                        </p>
                        <p v-if="row.payments?.length">
                            Recibos · {{ row.payments.join(' · ') }}
                        </p>
                        <p v-if="versions">
                            Líquido
                            {{
                                row.net == null
                                    ? '—'
                                    : displayMoney(row.net, row.currency)
                            }}
                            · Impostos
                            {{
                                row.tax == null
                                    ? '—'
                                    : displayMoney(row.tax, row.currency)
                            }}
                            <template v-if="row.validation">
                                ·
                                {{
                                    row.validation === 'P'
                                        ? 'Válida com penalização'
                                        : 'Válida na AGT'
                                }}
                            </template>
                            ·
                            {{
                                row.acceptance === 'V'
                                    ? 'Confirmada'
                                    : row.acceptance === 'N'
                                      ? 'Por confirmar'
                                      : row.acceptance === 'R'
                                        ? 'Rejeitada'
                                        : 'Confirmação indisponível'
                            }}
                        </p>
                    </div>
                </article>
                <div
                    v-if="page.page > 1 || page.more"
                    class="mt-4 flex flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <AppButton
                        :disabled="page.page === 1"
                        size="sm"
                        @click="load(page.page - 1)"
                        ><ArrowLeft class="size-4" />Anterior</AppButton
                    >
                    <span>Página {{ page.page }}</span>
                    <AppButton
                        :disabled="!page.more"
                        size="sm"
                        @click="load(page.page + 1)"
                        >Seguinte<ArrowRight class="size-4"
                    /></AppButton>
                </div>
            </template>
        </div>
    </section>
</template>
