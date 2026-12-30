<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import {
    ArrowDownToLine,
    LoaderCircle,
    ShieldCheck,
    Clock3,
    CopyCheck,
    History,
    CircleMinus,
} from '@lucide/vue';
import { computed, ref, watch, nextTick } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import InvoiceCapture from '@/components/InvoiceCapture.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import type { DocumentRow, ReviewedExpense } from '@/lib/agt-inbox';
import { displayDate } from '@/lib/dates';
import type { CaptureState } from '@/lib/invoice-lines';
import { maxCaptureLines } from '@/lib/invoice-lines';
import {
    displayMoney,
    purchaseReference,
    totalsByCurrency,
} from '@/lib/purchases';
import type { Category } from '@/lib/purchases';
import { store } from '@/routes/expenses';

interface Result {
    expenses: ReviewedExpense[];
}
const props = defineProps<{
    rows: DocumentRow[];
    categories: Category[];
    hiddenCount?: number;
}>();
const emit = defineEmits<{
    close: [];
    exclude: [row: DocumentRow];
    refresh: [];
    afterLeave: [];
    imported: [results: Result['expenses']];
}>();
const request = useHttp<Record<string, never>, Result>({});
const chosen = ref<string[]>([]);
const includeLines = ref(false);
const captures = ref(new Map<string, CaptureState>());
const reading = ref<string | null>(null);
function key(row: DocumentRow) {
    return row.expense?.state === 'ready' ? row.expense.token : '';
}
function setReading(row: DocumentRow, busy: boolean) {
    if (busy || reading.value === key(row)) {
        reading.value = busy ? key(row) : null;
    }
}
function setCapture(row: DocumentRow, state: CaptureState) {
    if (state === null) {
        captures.value.delete(key(row));
    } else {
        captures.value.set(key(row), state);
    }
}
function payload() {
    return {
        confirmed: true,
        items: props.rows.map((row, index) => {
            const capture = captures.value.get(key(row));

            return {
                token: key(row),
                category: chosen.value[index],
                ...(capture && capture !== 'pending' ? { capture } : {}),
                ...(canIncludeLines.value &&
                includeLines.value &&
                row.itemSuggestions
                    ? { lines: row.itemSuggestions.token }
                    : {}),
            };
        }),
    };
}
const captureBlock = computed(() => {
    if (!captures.value.size) {
        return '';
    }

    let count = 0;

    for (const row of props.rows) {
        const capture = captures.value.get(key(row));

        if (capture === 'pending') {
            return reading.value
                ? 'Aguarde a leitura antes de importar.'
                : 'Confirme os artigos ou descarte a leitura antes de importar.';
        }

        count += capture?.lines.length ?? 0;
    }

    return count > maxCaptureLines ||
        new TextEncoder().encode(JSON.stringify(payload())).length > 65536
        ? 'A selecção é demasiado grande. Importe menos documentos de cada vez (até 100 linhas).'
        : '';
});
const lineCount = computed(() =>
    props.rows.reduce(
        (total, row) => total + (row.itemSuggestions?.count ?? 0),
        0,
    ),
);
const canIncludeLines = computed(
    () =>
        lineCount.value > 0 &&
        props.rows.reduce(
            (bytes, row) =>
                bytes +
                (row.expense?.state === 'ready'
                    ? row.expense.token.length
                    : 0) +
                (row.itemSuggestions?.token.length ?? 0) +
                128,
            64,
        ) <= 65536,
);
const error = ref('');
const requestFreshResults = ref(false);
const errorMessage = ref<HTMLElement | null>(null);
watch(
    error,
    (message) => {
        if (message) {
            errorMessage.value?.focus({ preventScroll: true });
            errorMessage.value?.scrollIntoView({ block: 'center' });
        }
    },
    { flush: 'post' },
);
const isBatch = computed(() => props.rows.length > 1);
interface ReviewGroup {
    supplier: string;
    name: string | null;
    storedName: string | null;
    newSupplier: boolean;
    suggestion: Category | null;
    entries: { row: DocumentRow; i: number }[];
}
/** Group for review only. The original indexes still bind each category to its own token. */
const groups = computed(() => {
    const byNif = new Map<string, ReviewGroup>();
    props.rows.forEach((row, i) => {
        const ready = row.expense?.state === 'ready' ? row.expense : null;
        const storedName = ready?.supplierLabel ?? null;
        const group: ReviewGroup = byNif.get(row.supplier) ?? {
            supplier: row.supplier,
            name: row.supplierName || storedName,
            storedName,
            newSupplier: !!ready?.newSupplier,
            suggestion:
                !ready || ready.newSupplier
                    ? null
                    : (props.categories.find(
                          (item) =>
                              item.value !== 'uncategorised' &&
                              item.value === ready.recentCategory,
                      ) ?? null),
            entries: [],
        };
        group.name ??= row.supplierName || storedName;
        group.entries.push({ row, i });
        byNif.set(row.supplier, group);
    });

    return Array.from(byNif.values());
});
const newSuppliers = computed(
    () => groups.value.filter((group) => group.newSupplier).length,
);
const expiresAt = computed(() => {
    const deadlines = props.rows.flatMap((row) =>
        row.expense?.state === 'ready' && row.expense.expiresAt
            ? [row.expense.expiresAt]
            : [],
    );

    if (!deadlines.length) {
        return null;
    }

    return new Intl.DateTimeFormat('pt-AO', {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'Africa/Luanda',
    }).format(Math.min(...deadlines) * 1000);
});
const canFillCategories = computed(
    () =>
        isBatch.value &&
        chosen.value[0] !== 'uncategorised' &&
        chosen.value.includes('uncategorised'),
);
function hasUnclassified(group: ReviewGroup): boolean {
    return group.entries.some(({ i }) => chosen.value[i] === 'uncategorised');
}
function usePreviousCategory(group: ReviewGroup): void {
    if (!group.suggestion || request.processing) {
        return;
    }

    for (const { i } of group.entries) {
        if (chosen.value[i] === 'uncategorised') {
            chosen.value[i] = group.suggestion.value;
        }
    }
}
function fillCategories(): void {
    const first = chosen.value[0];
    chosen.value = chosen.value.map((category) =>
        category === 'uncategorised' ? first : category,
    );
}
const totals = computed(() => totalsByCurrency(props.rows));
watch(
    () => props.rows,
    (rows, previous) => {
        const active = new Set(rows.map(key));

        for (const token of captures.value.keys()) {
            if (!active.has(token)) {
                captures.value.delete(token);
            }
        }

        if (reading.value && !active.has(reading.value)) {
            reading.value = null;
        }

        const assigned = new Map(
            previous?.map((row, i) => [row, chosen.value[i]]),
        );
        chosen.value = rows.map((row) => assigned.get(row) ?? 'uncategorised');
        includeLines.value = false;
        requestFreshResults.value = false;
        error.value = '';
    },
    { immediate: true },
);

async function exclude(row: DocumentRow, index: number): Promise<void> {
    if (request.processing || !isBatch.value) {
        return;
    }

    emit('exclude', row);
    await nextTick();
    document
        .getElementById('category-' + Math.min(index, props.rows.length - 1))
        ?.focus();
}

function close() {
    if (!request.processing) {
        emit('close');
    }
}
async function confirm() {
    const snapshot = props.rows;
    const saveLines = canIncludeLines.value && includeLines.value;

    if (
        request.processing ||
        requestFreshResults.value ||
        captureBlock.value ||
        !snapshot.length ||
        snapshot.some((row) => row.expense?.state !== 'ready')
    ) {
        return;
    }

    error.value = '';

    try {
        const result = await request.transform(payload).submit(store(), {
            onError: (errors) => {
                requestFreshResults.value = 'items' in errors;
                error.value = String(
                    Object.values(errors)[0] ?? 'Reveja os dados da despesa.',
                );
            },
            onHttpException: ({ status }) => {
                error.value =
                    status === 429
                        ? 'Aguarde um minuto antes de voltar a tentar.'
                        : 'Não foi possível confirmar o acesso. Actualize a página e volte a consultar a Caixa AGT.';

                return false;
            },
        });

        if (props.rows !== snapshot) {
            return;
        }

        if (!result || result.expenses?.length !== snapshot.length) {
            throw new Error();
        }

        emit(
            'imported',
            result.expenses.map((expense, index) =>
                saveLines && snapshot[index].itemSuggestions
                    ? { ...expense, linesSaved: true }
                    : expense,
            ),
        );
    } catch {
        if (!error.value) {
            error.value =
                'Não foi possível confirmar a importação. Consulte as despesas ou tente de novo. Os documentos repetidos são ignorados.';
        }
    } finally {
        request.transform(() => ({}));
        request.response = null;
    }
}
</script>

<template>
    <RecordDialog
        :open="rows.length > 0"
        eyebrow="Caixa AGT · Recebidas"
        :title="
            isBatch ? 'Rever ' + rows.length + ' despesas' : 'Rever despesa'
        "
        @close="close"
        @after-leave="emit('afterLeave')"
    >
        <form class="space-y-5" @submit.prevent="confirm">
            <p
                v-if="expiresAt"
                class="flex items-center gap-2 text-[0.8125rem] text-[var(--ui-ink-3)]"
            >
                <Clock3 class="size-4 shrink-0" aria-hidden="true" />
                Confirme até às {{ expiresAt }} (hora de Luanda).
            </p>
            <p
                v-if="hiddenCount"
                role="status"
                class="rounded-xl bg-[var(--ui-gold-wash)] px-3.5 py-3 text-[0.8125rem]/5 text-[var(--ui-gold-ink)]"
            >
                {{
                    hiddenCount === 1
                        ? 'A selecção inclui uma factura fora do filtro.'
                        : 'A selecção inclui ' +
                          hiddenCount +
                          ' facturas fora do filtro.'
                }}
                Confirme a lista antes de importar.
            </p>
            <div class="space-y-3">
                <div
                    v-for="group in groups"
                    :key="group.supplier"
                    class="rounded-xl border border-[var(--ui-hairline)] p-4"
                >
                    <div class="flex items-start gap-3">
                        <EntityAvatar :name="group.name" />
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold wrap-anywhere">
                                {{ group.name || 'Fornecedor sem nome' }}
                            </p>
                            <p
                                class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                NIF {{ group.supplier }} ·
                                {{
                                    group.newSupplier
                                        ? 'Novo fornecedor'
                                        : 'Já registado'
                                }}
                            </p>
                        </div>
                        <span
                            v-if="group.entries.length > 1"
                            class="hidden shrink-0 rounded-md bg-[var(--ui-head)] px-2.5 py-1 text-xs font-medium text-[var(--ui-ink-2)] sm:block"
                            >{{ group.entries.length }} facturas</span
                        >
                    </div>
                    <p
                        v-if="
                            group.storedName && group.name !== group.storedName
                        "
                        class="mt-3 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                    >
                        Este NIF já pertence a {{ group.storedName }}. Será
                        mantido o nome guardado.
                    </p>
                    <div
                        v-if="group.suggestion && hasUnclassified(group)"
                        class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--ui-head)] px-3 py-2 text-[0.8125rem]"
                    >
                        <span
                            class="inline-flex items-center gap-2 text-[var(--ui-ink-3)]"
                            ><History
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />Última categoria deste fornecedor</span
                        >
                        <button
                            type="button"
                            class="inline-flex min-h-8 items-center rounded-md px-1 text-start font-semibold text-[var(--ui-ink)] focus-ring hover:underline pointer-coarse:min-h-11"
                            :disabled="request.processing"
                            @click="usePreviousCategory(group)"
                        >
                            Usar {{ group.suggestion.label
                            }}<span
                                v-if="group.entries.length > 1"
                                class="sr-only"
                            >
                                nas despesas por classificar deste
                                fornecedor</span
                            >
                        </button>
                    </div>
                    <div
                        v-for="{ row, i } in group.entries"
                        :key="row.expenseKey ?? purchaseReference(row)"
                    >
                        <div
                            class="mt-3 flex items-center gap-2 border-t border-[var(--ui-line)] pt-3"
                        >
                            <div
                                class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-2"
                            >
                                <div class="min-w-0">
                                    <p
                                        class="text-[0.8125rem] font-semibold wrap-anywhere"
                                    >
                                        {{ purchaseReference(row) }}
                                    </p>
                                    <p
                                        class="mt-1 text-xs text-[var(--ui-ink-3)]"
                                    >
                                        {{ displayDate(row.date) }}
                                    </p>
                                </div>
                                <div class="min-w-0 text-end wrap-anywhere">
                                    <p
                                        v-if="row.gross != null"
                                        class="text-base font-semibold tabular-nums"
                                    >
                                        {{
                                            displayMoney(
                                                row.gross,
                                                row.currency,
                                            )
                                        }}
                                    </p>
                                    <p
                                        v-if="row.tax != null"
                                        class="mt-1 text-xs text-[var(--ui-ink-3)] tabular-nums"
                                    >
                                        Impostos
                                        {{
                                            displayMoney(row.tax, row.currency)
                                        }}
                                    </p>
                                </div>
                            </div>
                            <button
                                v-if="isBatch"
                                type="button"
                                class="-me-1.5 icon-button shrink-0 text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                                :disabled="request.processing"
                                title="Retirar da selecção"
                                :aria-label="
                                    'Retirar ' +
                                    purchaseReference(row) +
                                    ' da selecção'
                                "
                                @click="exclude(row, i)"
                            >
                                <CircleMinus
                                    class="size-[1.125rem]"
                                    aria-hidden="true"
                                />
                            </button>
                        </div>
                        <p
                            v-if="row.references?.length"
                            class="mt-3 rounded-lg bg-[var(--ui-gold-wash)] p-3 text-[0.8125rem]/5 text-[var(--ui-gold-ink)]"
                        >
                            Notas associadas · {{ row.references.join(', ') }}.
                            Confirme se deve importar o total original da
                            factura.
                        </p>
                        <div
                            class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2"
                        >
                            <label :for="'category-' + i" class="field-label"
                                >Categoria<span v-if="isBatch" class="sr-only">
                                    de {{ purchaseReference(row) }}</span
                                ></label
                            >
                            <SelectInput
                                :id="'category-' + i"
                                v-model="chosen[i]"
                                class="min-w-0 grow"
                                :options="props.categories"
                                :disabled="request.processing"
                            />
                        </div>
                        <button
                            v-if="i === 0 && canFillCategories"
                            type="button"
                            class="mt-2 inline-flex min-h-8 items-center gap-2 rounded-lg px-1.5 text-start text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] focus-ring transition hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
                            :disabled="request.processing"
                            @click="fillCategories"
                        >
                            <CopyCheck
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            Aplicar às despesas por classificar
                        </button>
                        <InvoiceCapture
                            v-if="
                                row.expense?.state === 'ready' &&
                                !row.itemSuggestions &&
                                !row.lines?.length &&
                                row.net != null &&
                                row.net > 0
                            "
                            :key="key(row)"
                            :row="row"
                            :net="row.net"
                            :currency="row.currency"
                            :disabled="
                                request.processing ||
                                (reading !== null && reading !== key(row))
                            "
                            @change="setCapture(row, $event)"
                            @reading="setReading(row, $event)"
                        />
                    </div>
                </div>
            </div>
            <div
                v-if="isBatch"
                class="flex flex-wrap justify-between gap-2 text-sm font-semibold"
            >
                <span>Total</span>
                <div>
                    <p
                        v-for="[currency, amount] in totals"
                        :key="currency"
                        class="text-right tabular-nums"
                    >
                        {{ displayMoney(amount, currency) }}
                    </p>
                </div>
            </div>
            <label
                v-if="canIncludeLines"
                class="flex cursor-pointer items-start gap-3 text-sm"
            >
                <input
                    v-model="includeLines"
                    type="checkbox"
                    class="form-checkbox mt-0.5 shrink-0"
                    :disabled="request.processing"
                />
                <span>
                    <strong class="font-semibold">{{
                        lineCount === 1
                            ? 'Guardar 1 linha para rever'
                            : 'Guardar ' + lineCount + ' linhas para rever'
                    }}</strong>
                    <span
                        class="mt-1 block text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                        >Guarda as descrições, quantidades e valores disponíveis
                        na despesa. Escolha depois os artigos a comparar. O
                        stock não muda.</span
                    >
                </span>
            </label>
            <p
                v-else-if="lineCount"
                class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
            >
                Há demasiadas linhas para guardar em conjunto. Depois de
                importar, abra os detalhes de cada factura para as guardar.
            </p>
            <div
                class="flex items-start gap-2.5 rounded-xl bg-[var(--ui-head)] p-3.5 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
            >
                <ShieldCheck
                    class="mt-0.5 size-[1.125rem] shrink-0 text-[var(--ui-positive)]"
                    aria-hidden="true"
                />
                <p>
                    {{
                        newSuppliers === 0
                            ? isBatch
                                ? 'Os fornecedores já estão registados.'
                                : 'O fornecedor já está registado.'
                            : newSuppliers === 1
                              ? 'Será registado um fornecedor pelo NIF.'
                              : 'Serão registados ' +
                                newSuppliers +
                                ' fornecedores pelo NIF.'
                    }}
                    A importação guarda as despesas na Facturac. Não altera nem
                    confirma facturas na AGT.
                </p>
            </div>
            <p
                v-if="error"
                ref="errorMessage"
                role="alert"
                tabindex="-1"
                class="text-sm text-[var(--ui-critical)]"
            >
                {{ error }}
            </p>
            <p
                v-if="captureBlock"
                role="status"
                class="text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
            >
                {{ captureBlock }}
            </p>
            <div
                class="record-actions flex-wrap max-sm:[&>.btn]:px-3! max-sm:[&>.btn:first-child]:flex-none!"
                :class="{
                    'max-[359px]:flex-col-reverse max-[359px]:[&>.btn]:basis-auto!':
                        isBatch,
                }"
            >
                <AppButton :disabled="request.processing" @click="close"
                    >Cancelar</AppButton
                >
                <AppButton
                    v-if="requestFreshResults"
                    variant="ink"
                    :disabled="request.processing"
                    @click="emit('refresh')"
                >
                    Reabrir consulta
                </AppButton>
                <AppButton
                    v-else
                    type="submit"
                    variant="ink"
                    :disabled="request.processing || !!captureBlock"
                >
                    <LoaderCircle
                        v-if="request.processing"
                        class="size-4 motion-safe:animate-spin"
                        aria-hidden="true"
                    />
                    <ArrowDownToLine v-else class="size-4" aria-hidden="true" />
                    {{
                        request.processing
                            ? 'A importar…'
                            : isBatch
                              ? 'Importar ' + rows.length + ' despesas'
                              : 'Importar despesa'
                    }}
                </AppButton>
            </div>
        </form>
    </RecordDialog>
</template>
