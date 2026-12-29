<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import {
    ArrowDownLeft,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FileInput from '@/components/FileInput.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import { displayDate } from '@/lib/dates';
import { displayMoney } from '@/lib/purchases';
import { preview, store } from '@/routes/bank';

interface Preview {
    token: string;
    account: string;
    currency: string;
    newCount: number;
    incoming: string;
    outgoing: string;
    rows: {
        line: number;
        date: string;
        description: string;
        reference: string | null;
        amount: number;
        duplicate: boolean;
    }[];
}
const props = defineProps<{
    open: boolean;
    company: string;
    currency: string;
    accounts: { value: string; label: string; currency: string }[];
    account: string | null;
}>();
const emit = defineEmits<{ close: [] }>();
const upload = useForm({
    company: props.company,
    account: '',
    currency: props.currency,
    file: null as File | null,
    preview: '',
    confirmed: false,
});
const inspect = useHttp<Record<string, never>, Preview>({});
const result = ref<Preview | null>(null);
const error = ref('');
const selected = ref('');
const page = ref(0);
const chunk = 12;
const excerpt = computed(
    () =>
        result.value?.rows.slice(
            page.value * chunk,
            (page.value + 1) * chunk,
        ) ?? [],
);
const busy = computed(() => upload.processing || inspect.processing);
const existing = computed(() => [
    ...props.accounts.map((a) => ({
        value: a.value,
        label: a.label + ' · ' + a.currency,
    })),
    { value: '', label: 'Outra conta' },
]);
const currencies = computed(() =>
    Array.from(new Set([props.currency, 'AOA', 'EUR', 'USD', 'GBP'])).map(
        (value) => ({ value, label: value === 'AOA' ? 'AOA · Kwanza' : value }),
    ),
);
function select(id: string) {
    selected.value = id;
    const record = props.accounts.find((account) => account.value === id);
    upload.account = record?.label ?? '';
    upload.currency = record?.currency ?? props.currency;
    error.value = '';
}
function reset() {
    inspect.cancel();
    inspect.response = null;
    upload.reset();
    upload.clearErrors();
    error.value = '';
    result.value = null;
    page.value = 0;
}
watch(
    () => props.open,
    (open) => {
        if (open) {
            reset();
            select(
                props.account ??
                    (props.accounts.length === 1
                        ? props.accounts[0].value
                        : ''),
            );
        }
    },
);
onBeforeUnmount(() => inspect.cancel());
function change(event: Event) {
    upload.file = (event.target as HTMLInputElement).files?.[0] ?? null;
    error.value = '';
}
async function inspectFile() {
    if (busy.value || !upload.file || upload.account.trim().length < 2) {
        return;
    }

    error.value = '';
    page.value = 0;

    try {
        const response = await inspect
            .transform(() => ({
                company: props.company,
                account: upload.account,
                currency: upload.currency,
                file: upload.file,
            }))
            .submit(preview(), {
                onError: (errors) => {
                    error.value = String(
                        Object.values(errors)[0] ?? 'Reveja o ficheiro.',
                    );
                },
                onHttpException: ({ status }) => {
                    error.value =
                        status === 429
                            ? 'Aguarde um minuto antes de voltar a tentar.'
                            : status === 413
                              ? 'Escolha um ficheiro até 4 MB.'
                              : 'Confirme o acesso à empresa.';

                    return false;
                },
            });

        if (!response?.token || !response.rows?.length) {
            throw new Error();
        }

        result.value = response;
    } catch {
        if (!error.value) {
            error.value =
                'Não foi possível ler o extracto. Verifique a ligação e volte a tentar.';
        }
    } finally {
        inspect.response = null;
        inspect.transform(() => ({}));
    }
}
function confirm() {
    const visible = result.value;

    if (!visible?.newCount || busy.value) {
        return;
    }

    error.value = '';
    upload.preview = visible.token;
    upload.confirmed = true;
    upload.submit(store(), {
        preserveScroll: false,
        onSuccess: () => {
            reset();
            emit('close');
        },
        onError: (errors) => {
            error.value = String(
                Object.values(errors)[0] ?? 'Volte a conferir o extracto.',
            );
            result.value = null;
            upload.confirmed = false;
            upload.preview = '';
        },
    });
}
</script>
<template>
    <RecordDialog
        :open="open"
        eyebrow="Reconciliação bancária"
        :title="result ? 'Conferir movimentos' : 'Importar extracto'"
        :description="
            result
                ? 'Só serão guardados os movimentos novos. A importação não regista pagamentos nem emite recibos.'
                : 'Escolha o ficheiro que descarregou do banco. A pré-visualização não guarda movimentos.'
        "
        @close="!busy && emit('close')"
        @after-leave="reset"
    >
        <form v-show="!result" class="space-y-5" @submit.prevent="inspectFile">
            <FormField
                v-if="accounts.length"
                for="statement-account"
                label="Conta"
            >
                <SelectInput
                    id="statement-account"
                    :model-value="selected"
                    :options="existing"
                    :disabled="busy"
                    @update:model-value="select"
                />
            </FormField>
            <div
                v-if="!selected"
                class="grid min-w-0 gap-4 sm:grid-cols-[1fr_12rem]"
            >
                <FormField label="Nome da conta" for="statement-label">
                    <input
                        id="statement-label"
                        v-model="upload.account"
                        class="form-input"
                        maxlength="80"
                        minlength="2"
                        required
                        :disabled="busy"
                        placeholder="Ex. Conta principal"
                        autocomplete="off"
                    />
                </FormField>
                <FormField label="Moeda" for="statement-currency">
                    <SelectInput
                        id="statement-currency"
                        v-model="upload.currency"
                        :options="currencies"
                        :disabled="busy"
                    />
                </FormField>
            </div>
            <FormField label="Extracto bancário" for="statement-file">
                <FileInput
                    id="statement-file"
                    accept=".csv,.xlsx"
                    required
                    dropzone
                    label="Escolher extracto"
                    empty-label="CSV ou Excel (.xlsx) · até 4 MB"
                    :disabled="busy"
                    @change="change"
                />
            </FormField>
            <div class="space-y-1.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                <p>
                    Uma folha com até 2 000 movimentos. Inclua data, descrição e
                    montante ou duas colunas para débito e crédito. Exporte
                    apenas os valores, sem fórmulas.
                </p>
                <p>
                    Use sempre a mesma conta para reconhecer movimentos já
                    importados. Não inclua credenciais bancárias.
                </p>
            </div>
            <div class="flex flex-wrap justify-end gap-2">
                <AppButton
                    :disabled="busy"
                    variant="quiet"
                    @click="emit('close')"
                    >Cancelar</AppButton
                >
                <AppButton
                    type="submit"
                    variant="ink"
                    :disabled="
                        busy || !upload.file || upload.account.trim().length < 2
                    "
                    >{{
                        inspect.processing ? 'A ler…' : 'Pré-visualizar'
                    }}</AppButton
                >
            </div>
        </form>
        <div v-if="result" class="space-y-4">
            <div>
                <h3 class="font-semibold wrap-anywhere">
                    {{ result.account }} · {{ result.currency }}
                </h3>
                <p
                    role="status"
                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                >
                    {{ result.newCount }} de {{ result.rows.length }} por
                    importar · {{ result.rows.length - result.newCount }} já
                    registados
                </p>
            </div>
            <div class="grid grid-cols-2 gap-3 text-sm">
                <div
                    v-for="direction in ['incoming', 'outgoing'] as const"
                    :key="direction"
                >
                    <span
                        class="flex items-center gap-1 text-[var(--ui-ink-3)]"
                    >
                        <ArrowDownLeft
                            v-if="direction === 'incoming'"
                            class="size-4 text-emerald-600"
                            aria-hidden="true"
                        />
                        <ArrowUpRight
                            v-else
                            class="size-4"
                            aria-hidden="true"
                        />
                        {{ direction === 'incoming' ? 'Entradas' : 'Saídas' }}
                    </span>
                    <p
                        class="mt-1 text-base font-semibold wrap-anywhere tabular-nums"
                    >
                        {{ displayMoney(result[direction], result.currency) }}
                    </p>
                </div>
            </div>
            <ol
                class="max-h-[34dvh] divide-y divide-[var(--ui-line)] overflow-y-auto border-y border-[var(--ui-line)] text-[0.8125rem]"
                :key="page"
                tabindex="0"
                aria-label="Movimentos do extracto"
            >
                <li
                    v-for="row in excerpt"
                    :key="row.line"
                    class="flex flex-wrap justify-between gap-2 py-2.5 pr-2"
                >
                    <div class="min-w-[7rem] flex-1 wrap-anywhere">
                        <p class="font-medium">{{ row.description }}</p>
                        <p class="mt-0.5 text-xs text-[var(--ui-ink-3)]">
                            {{ displayDate(row.date)
                            }}<span v-if="row.reference">
                                · {{ row.reference }}</span
                            >
                        </p>
                    </div>
                    <div class="text-right font-medium tabular-nums">
                        <p
                            :class="
                                row.amount > 0
                                    ? 'text-emerald-700 dark:text-emerald-400'
                                    : ''
                            "
                        >
                            {{ row.amount > 0 ? '+' : ''
                            }}{{ displayMoney(row.amount, result.currency) }}
                        </p>
                        <span
                            v-if="row.duplicate"
                            class="text-xs text-[var(--ui-ink-3)]"
                            >Já registado</span
                        >
                    </div>
                </li>
            </ol>
            <nav
                v-if="result.rows.length > chunk"
                class="flex items-center justify-between gap-2"
                aria-label="Páginas da pré-visualização"
            >
                <AppButton
                    size="sm"
                    :disabled="page === 0"
                    aria-label="Página anterior"
                    @click="page--"
                    ><ChevronLeft class="size-4"
                /></AppButton>
                <span class="text-xs" aria-live="polite"
                    >{{ page + 1 }} de
                    {{ Math.ceil(result.rows.length / chunk) }}</span
                >
                <AppButton
                    size="sm"
                    :disabled="(page + 1) * chunk >= result.rows.length"
                    aria-label="Página seguinte"
                    @click="page++"
                    ><ChevronRight class="size-4"
                /></AppButton>
            </nav>
            <div class="flex flex-wrap justify-end gap-2">
                <AppButton
                    :disabled="busy"
                    variant="quiet"
                    @click="result = null"
                    >Voltar</AppButton
                >
                <AppButton
                    v-if="result.newCount"
                    variant="ink"
                    :disabled="busy"
                    @click="confirm"
                    >{{
                        upload.processing
                            ? 'A importar…'
                            : 'Importar ' +
                              result.newCount +
                              (result.newCount === 1
                                  ? ' movimento'
                                  : ' movimentos')
                    }}</AppButton
                >
                <AppButton v-else variant="ink" @click="emit('close')"
                    >Fechar</AppButton
                >
            </div>
        </div>
        <p
            v-if="error"
            role="alert"
            class="mt-3 text-sm text-red-700 dark:text-red-300"
        >
            {{ error }}
        </p>
    </RecordDialog>
</template>
