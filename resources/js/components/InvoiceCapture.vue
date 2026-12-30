<script setup lang="ts">
import {
    Camera,
    Check,
    ChevronLeft,
    ChevronRight,
    CircleAlert,
    FileUp,
    LoaderCircle,
    Plus,
    ScanLine,
    Trash2,
    X,
    ZoomIn,
    ZoomOut,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FileInput from '@/components/FileInput.vue';
import SelectInput from '@/components/SelectInput.vue';
import {
    blankLine,
    maxCaptureLines,
    minorUnits,
    reviewedPosition,
} from '@/lib/invoice-lines';
import type {
    CaptureState,
    InvoiceIdentity,
    ReviewLine,
} from '@/lib/invoice-lines';
import { displayMoney } from '@/lib/purchases';
import type { InvoiceReading } from '@/lib/read-invoice';

const props = defineProps<{
    row: InvoiceIdentity;
    net: number;
    currency: string;
    disabled: boolean;
}>();
const emit = defineEmits<{
    change: [state: CaptureState];
    reading: [busy: boolean];
}>();
const uid = useId();
const upload = ref<InstanceType<typeof FileInput>>();
const camera = ref<InstanceType<typeof FileInput>>();
const error = ref('');
const progress = ref('');
const confirmed = ref(false);
const details = ref<Pick<
    InvoiceReading,
    'source' | 'identity' | 'ocr' | 'uncertain'
> | null>(null);
const pages = ref<string[]>([]);
const page = ref(0);
const showing = ref(false);
const zoomed = ref(false);
const lines = ref<(ReviewLine & { key: number })[]>([]);
const found = ref(0);
let sequence = 0;
let reading: AbortController | null = null;
const positions = computed(() => lines.value.map(reviewedPosition));
const sum = computed(() =>
    lines.value.reduce(
        (acc, row) => acc + BigInt(minorUnits(row.net) ?? 0),
        0n,
    ),
);
const difference = computed(() => BigInt(props.net) - sum.value);
const valid = computed(
    () =>
        details.value &&
        details.value.identity !== 'mismatch' &&
        positions.value.length &&
        positions.value.every(Boolean) &&
        difference.value === 0n,
);

function addLine() {
    lines.value.push({ ...blankLine(), key: ++sequence });
}

function publish() {
    if (confirmed.value && valid.value && details.value) {
        emit('change', {
            source: details.value.source,
            confirmed: true,
            lines: positions.value.filter((line) => line !== null),
        });
    } else {
        emit('change', 'pending');
    }
}
watch(confirmed, publish, { flush: 'sync' });
watch(
    lines,
    () => {
        confirmed.value = false;
    },
    { deep: true, flush: 'sync' },
);

function clear() {
    reading?.abort();
    reading = null;
    pages.value.forEach((url) => URL.revokeObjectURL(url));
    pages.value = [];
    progress.value = error.value = '';
    confirmed.value = showing.value = zoomed.value = false;
    page.value = found.value = 0;
    details.value = null;
    lines.value = [];
}
onBeforeUnmount(() => {
    reading?.abort();
    pages.value.forEach((url) => URL.revokeObjectURL(url));
    emit('reading', false);
});

function discard() {
    clear();
    emit('reading', false);
    emit('change', null);
}

async function select(event: Event) {
    const input = event.currentTarget as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';

    if (!file || props.disabled || reading) {
        return;
    }

    clear();
    const controller = new AbortController();
    reading = controller;
    emit('change', 'pending');
    emit('reading', true);
    progress.value = 'A abrir o ficheiro…';
    const timeout = window.setTimeout(() => {
        if (reading === controller) {
            controller.abort();
            progress.value = '';
            error.value =
                'A leitura demorou demasiado. Tente novamente com uma fotografia mais nítida.';
            reading = null;
            emit('reading', false);
        }
    }, 120_000);

    try {
        const { readInvoice } = await import('@/lib/read-invoice');

        if (controller.signal.aborted) {
            return;
        }

        const result = await readInvoice(
            file,
            props.row,
            props.net,
            controller.signal,
            (label) => {
                if (reading === controller) {
                    progress.value = label;
                }
            },
        );

        if (controller.signal.aborted) {
            return;
        }

        const { originals, lines: items, ...meta } = result;
        pages.value = originals.map((blob) => URL.createObjectURL(blob));
        found.value = items.length;
        details.value = meta;

        if (meta.identity !== 'mismatch') {
            lines.value = (items.length ? items : [blankLine()]).map(
                (item) => ({ ...item, key: ++sequence }),
            );
        }
    } catch (reason) {
        if (reading === controller) {
            error.value =
                reason instanceof Error && reason.name === 'InvoiceReadError'
                    ? reason.message
                    : 'Não foi possível ler o ficheiro. Tente um PDF sem palavra-passe ou uma fotografia nítida, tirada de frente.';
        }
    } finally {
        window.clearTimeout(timeout);

        if (reading === controller) {
            progress.value = '';
            reading = null;
            emit('reading', false);
        }
    }
}
</script>

<template>
    <section
        class="mt-4 min-w-0 rounded-xl border border-[var(--ui-line)] p-3.5 text-[0.8125rem]/5 sm:p-4"
        :aria-labelledby="uid"
    >
        <div class="flex items-center gap-2.5">
            <ScanLine
                class="size-[1.125rem] shrink-0 text-blue-600 dark:text-blue-400"
                aria-hidden="true"
            />
            <div class="min-w-0 flex-1">
                <h3 :id="uid" class="font-semibold text-[var(--ui-ink)]">
                    {{
                        details ? 'Conferir artigos' : 'Ler artigos da factura'
                    }}
                </h3>
            </div>
            <AppButton
                v-if="error || details || progress"
                variant="quiet"
                size="xs"
                class="max-[365px]:w-11"
                :aria-label="progress ? 'Cancelar leitura' : 'Descartar'"
                :disabled="disabled && !progress"
                @click="discard"
            >
                <X class="size-3.5" aria-hidden="true" /><span
                    class="max-[365px]:sr-only"
                    >{{ progress ? 'Cancelar' : 'Descartar' }}</span
                >
            </AppButton>
        </div>
        <p v-if="!details && !progress" class="mt-1.5 text-[var(--ui-ink-2)]">
            A AGT não enviou as linhas. Pode usar um PDF ou uma fotografia. O
            ficheiro fica neste dispositivo.
        </p>
        <p v-if="details" class="mt-0.5 text-xs/5 text-[var(--ui-ink-3)]">
            {{ details.source === 'pdf' ? 'PDF' : 'Fotografia' }} ·
            {{ found === 1 ? '1 linha detectada' : found + ' linhas detectadas'
            }}{{ details.ocr ? ' por OCR' : '' }}
        </p>
        <div
            v-if="progress"
            class="mt-3 flex items-center gap-2 text-[var(--ui-ink-2)]"
            role="status"
        >
            <LoaderCircle
                class="size-4 shrink-0 motion-safe:animate-spin"
                aria-hidden="true"
            />
            {{ progress }}
        </div>
        <p v-if="error" class="mt-3 text-[var(--ui-critical)]" role="alert">
            {{ error }}
        </p>
        <div
            v-if="details?.identity === 'mismatch'"
            class="mt-3 rounded-lg bg-[var(--ui-critical-wash)] p-3 text-[var(--ui-critical)]"
            role="alert"
        >
            O número ou o NIF do fornecedor não coincide com o documento da AGT.
            Escolha a factura correcta.
        </div>
        <div
            v-if="!progress && (!details || details.identity === 'mismatch')"
            class="mt-3 grid grid-cols-2 items-center gap-2 max-[354px]:grid-cols-1 sm:ms-7 sm:flex sm:flex-wrap"
        >
            <FileInput
                ref="upload"
                picker-only
                :disabled="disabled"
                accept="application/pdf,image/jpeg,image/png,image/webp,image/heic,image/avif"
                @change="select"
            />
            <FileInput
                ref="camera"
                picker-only
                :disabled="disabled"
                accept="image/*"
                capture="environment"
                @change="select"
            />
            <AppButton
                size="sm"
                :disabled="disabled"
                aria-label="Escolher ficheiro"
                @click="upload?.choose()"
                ><FileUp class="size-4" aria-hidden="true" /><span
                    class="sm:hidden"
                    >Ficheiro</span
                ><span class="hidden sm:inline"
                    >Escolher ficheiro</span
                ></AppButton
            >
            <AppButton
                size="sm"
                :disabled="disabled"
                aria-label="Tirar fotografia"
                @click="camera?.choose()"
                ><Camera class="size-4" aria-hidden="true" /><span
                    class="sm:hidden"
                    >Fotografar</span
                ><span class="hidden sm:inline"
                    >Tirar fotografia</span
                ></AppButton
            >
            <span
                class="col-span-full text-xs text-[var(--ui-ink-3)] max-sm:text-center"
                >Até 15 MB e 8 páginas</span
            >
        </div>
        <div
            v-if="details && details.identity !== 'mismatch'"
            class="mt-4 space-y-3"
        >
            <div class="rounded-lg bg-[var(--ui-head)] p-2.5">
                <div class="flex flex-wrap items-center justify-between gap-1">
                    <AppButton
                        variant="quiet"
                        size="sm"
                        @click="showing = !showing"
                        :aria-expanded="showing"
                    >
                        <component
                            :is="showing ? ZoomOut : ZoomIn"
                            class="size-4"
                            aria-hidden="true"
                        />
                        {{ showing ? 'Fechar original' : 'Ver original' }}
                    </AppButton>
                    <div
                        v-if="showing && pages.length > 1"
                        class="flex items-center gap-2 tabular-nums"
                    >
                        <button
                            type="button"
                            class="icon-button focus-ring disabled:opacity-40"
                            aria-label="Página anterior"
                            :disabled="!page"
                            @click="page--"
                        >
                            <ChevronLeft class="size-4" />
                        </button>
                        {{ page + 1 }} / {{ pages.length }}
                        <button
                            type="button"
                            class="icon-button focus-ring disabled:opacity-40"
                            aria-label="Página seguinte"
                            :disabled="page === pages.length - 1"
                            @click="page++"
                        >
                            <ChevronRight class="size-4" />
                        </button>
                    </div>
                    <span
                        v-if="!showing && details.identity === 'matched'"
                        class="me-1 text-xs text-[var(--ui-positive)]"
                        >NIF e número encontrados</span
                    >
                </div>
                <div
                    v-if="showing"
                    class="mt-2 max-h-[45dvh] overflow-auto rounded-md border border-[var(--ui-line)]"
                    tabindex="0"
                >
                    <button
                        type="button"
                        class="block focus-ring"
                        :class="
                            zoomed
                                ? 'w-[210%] cursor-zoom-out'
                                : 'w-full cursor-zoom-in'
                        "
                        :aria-label="
                            zoomed ? 'Reduzir imagem' : 'Ampliar imagem'
                        "
                        @click="zoomed = !zoomed"
                    >
                        <img
                            :src="pages[page]"
                            alt="Original da factura, apenas neste dispositivo"
                            class="block w-full"
                        />
                    </button>
                </div>
                <p
                    v-if="
                        found === 0 ||
                        details.uncertain ||
                        details.identity !== 'matched'
                    "
                    class="mx-1 mt-1.5 flex items-start gap-2 text-[var(--ui-gold-ink)]"
                >
                    <CircleAlert
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    {{
                        !found
                            ? 'Não foram detectadas linhas. Preencha os artigos abaixo ou descarte a leitura.'
                            : details.uncertain
                              ? 'A imagem tem pouca definição. Confira cada campo com o original.'
                              : 'Confirme o NIF e o número da factura no original.'
                    }}
                </p>
            </div>
            <fieldset
                v-for="(line, index) in lines"
                :key="line.key"
                class="min-w-0 space-y-2.5 border-b border-[var(--ui-line)] pb-4"
                :disabled="disabled"
            >
                <legend class="sr-only">Artigo {{ index + 1 }}</legend>
                <div class="flex min-w-0 items-center gap-2">
                    <span
                        class="shrink-0 text-xs text-[var(--ui-ink-3)] tabular-nums"
                        >{{ index + 1 }}</span
                    >
                    <input
                        v-model="line.name"
                        class="form-input min-w-0 flex-1 font-medium"
                        :aria-label="'Designação do artigo ' + (index + 1)"
                        placeholder="Nome do artigo"
                        maxlength="255"
                        autocomplete="off"
                    />
                    <button
                        type="button"
                        :aria-label="'Retirar artigo ' + (index + 1)"
                        class="icon-button shrink-0 text-[var(--ui-ink-3)] focus-ring hover:text-[var(--ui-critical)]"
                        @click="lines.splice(index, 1)"
                    >
                        <Trash2 class="size-4" aria-hidden="true" />
                    </button>
                </div>
                <div
                    class="grid min-w-0 grid-cols-2 gap-2 sm:grid-cols-[1.2fr_0.85fr_0.75fr_1.2fr]"
                >
                    <div class="min-w-0">
                        <span class="mb-1 field-label block">Tipo</span
                        ><SelectInput
                            v-model="line.type"
                            :disabled="disabled"
                            :aria-label="'Tipo do artigo ' + (index + 1)"
                            :options="[
                                { value: 'product', label: 'Produto' },
                                { value: 'service', label: 'Serviço' },
                            ]"
                        />
                    </div>
                    <label class="min-w-0"
                        ><span class="mb-1 field-label block">Quantidade</span
                        ><input
                            v-model="line.quantity"
                            class="form-input tabular-nums"
                            inputmode="decimal"
                            maxlength="16"
                            autocomplete="off"
                    /></label>
                    <label class="min-w-0"
                        ><span class="mb-1 field-label block">Unidade</span
                        ><input
                            v-model="line.unit"
                            class="form-input uppercase"
                            maxlength="20"
                            autocomplete="off"
                    /></label>
                    <label class="min-w-0"
                        ><span class="mb-1 field-label block">Sem impostos</span
                        ><input
                            v-model="line.net"
                            class="form-input tabular-nums"
                            inputmode="decimal"
                            maxlength="23"
                            autocomplete="off"
                    /></label>
                </div>
                <p
                    v-if="!positions[index]"
                    class="text-xs text-[var(--ui-critical)]"
                >
                    Confirme o artigo, a unidade, a quantidade (até 3 decimais)
                    e o valor líquido da linha.
                </p>
            </fieldset>
            <AppButton
                variant="quiet"
                size="sm"
                :disabled="disabled || lines.length >= maxCaptureLines"
                @click="addLine"
                ><Plus class="size-4" aria-hidden="true" />Adicionar
                linha</AppButton
            >
            <dl
                class="space-y-1 rounded-lg bg-[var(--ui-head)] p-3 tabular-nums"
                aria-live="polite"
            >
                <div class="flex flex-wrap justify-between gap-x-3">
                    <dt>Soma dos artigos</dt>
                    <dd>{{ displayMoney(sum, currency) }}</dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-3">
                    <dt>Sem impostos na AGT</dt>
                    <dd>{{ displayMoney(net, currency) }}</dd>
                </div>
                <div
                    v-if="difference !== 0n"
                    class="flex flex-wrap justify-between gap-x-3 font-semibold text-[var(--ui-critical)]"
                >
                    <dt>{{ difference > 0n ? 'Em falta' : 'A mais' }}</dt>
                    <dd>
                        {{
                            displayMoney(
                                difference > 0n ? difference : -difference,
                                currency,
                            )
                        }}
                    </dd>
                </div>
                <div
                    v-else
                    class="flex items-center gap-1.5 font-semibold text-[var(--ui-positive)]"
                >
                    <Check class="size-4" aria-hidden="true" />Os totais
                    coincidem
                </div>
            </dl>
            <label
                class="flex items-start gap-2.5"
                :class="valid ? 'cursor-pointer' : 'text-[var(--ui-ink-3)]'"
            >
                <input
                    v-model="confirmed"
                    type="checkbox"
                    class="form-checkbox mt-0.5 shrink-0 self-start! checked:border-blue-600! checked:bg-blue-600! dark:checked:border-blue-500! dark:checked:bg-blue-500!"
                    :disabled="!valid || disabled"
                />
                <span
                    ><strong class="font-semibold"
                        >Conferi a factura e os artigos.</strong
                    >
                    <span class="mt-1 block text-[var(--ui-ink-2)]"
                        >Guardar os artigos no histórico de compras. Nomes,
                        tipos e unidades iguais são agrupados. O stock não
                        muda.</span
                    >
                </span>
            </label>
        </div>
    </section>
</template>
