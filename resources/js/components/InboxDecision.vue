<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { FlaskConical, Check } from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import type { DocumentRow } from '@/lib/agt-inbox';
import { displayDate } from '@/lib/dates';
import { displayMoney, purchaseReference } from '@/lib/purchases';
import { finish, review } from '@/routes/agt/simulation';

const props = defineProps<{ company: string; row?: DocumentRow }>();
const source = computed(() => (props.row ? 'listing' : 'example'));
const eligible = computed(() => {
    const row = props.row;

    return (
        !row ||
        (row.listingToken &&
            row.validation === 'V' &&
            row.acceptance === 'N' &&
            row.status === 'N' &&
            !row.summary &&
            row.net != null &&
            row.tax != null &&
            row.gross != null &&
            row.net >= 0 &&
            row.tax >= 0 &&
            row.gross > 0 &&
            row.gross === row.net + row.tax)
    );
});
const trigger = useId();
const open = ref(false);
const action = ref('');
const vat = ref('');
const reason = ref('');
const lines = ref(['', '']);
const choices = [
    { value: 'C', label: 'Confirmar a factura' },
    { value: 'R', label: 'Rejeitar a factura' },
];
const vatChoices = computed(() => [
    { value: 'AD', label: 'Dedução em todas as linhas' },
    { value: 'ND', label: 'Sem dedução' },
    ...(!props.row ? [{ value: 'LD', label: 'Escolher linha a linha' }] : []),
]);
const reasons = [
    { value: 'unknown', label: 'Não reconheço a compra' },
    { value: 'incorrect', label: 'Os dados ou valores estão errados' },
    { value: 'duplicate', label: 'A factura está duplicada' },
    { value: 'other', label: 'Outro motivo' },
];
const lineChoices = [
    { value: 'exclude', label: 'Não deduzir' },
    { value: 'deduct', label: 'Deduzir sem pro rata' },
    { value: 'pro-rata', label: 'Deduzir com pro rata' },
];
const examples = ['Material de escritório', 'Entrega'];
const ready = computed(() =>
    action.value === 'C'
        ? !!vat.value && (vat.value !== 'LD' || lines.value.every(Boolean))
        : action.value === 'R' && !!reason.value,
);
const expectedNumber = computed(() =>
    props.row ? purchaseReference(props.row) : 'Exemplo 01',
);

interface Selection {
    source: string;
    action: string;
    reason?: string;
    vat?: string;
    lines?: { line: number; choice: string }[];
}
interface Result {
    simulation: boolean;
    sent: boolean;
    review?: Selection & {
        invoice: {
            number: string;
            issuer: string;
            gross: number;
            currency: string;
            tax: number;
            date?: string;
        };
    };
    token?: string;
    completed?: boolean;
    action?: string;
    number?: string;
}

const request = useHttp<Record<string, never>, Result>({});
const token = ref('');
const checked = ref<Result['review']>();
const completed = ref(false);
const error = ref('');
const step = ref<HTMLElement>();
const title = computed(() =>
    completed.value
        ? 'Simulação concluída'
        : checked.value
          ? 'Reveja a simulação'
          : 'Simular uma decisão',
);
const heading = computed(
    () => choices.find((option) => option.value === action.value)?.label ?? '',
);
const summary = computed(
    () =>
        (action.value === 'R' ? reasons : vatChoices.value).find(
            (option) =>
                option.value ===
                (action.value === 'R' ? reason.value : vat.value),
        )?.label,
);
const lineSummary = (choice: string) =>
    lineChoices.find((option) => option.value === choice)?.label;

function edit() {
    checked.value = undefined;
    token.value = '';
    error.value = '';
    completed.value = false;
}
function reset() {
    edit();
    action.value = '';
    vat.value = '';
    reason.value = '';
    lines.value = ['', ''];
}
function close() {
    request.cancel();
    open.value = false;
}
watch([() => props.company, () => props.row?.listingToken, eligible], close);
onBeforeUnmount(close);

function selection(): Selection {
    return {
        source: source.value,
        action: action.value,
        ...(action.value === 'R'
            ? { reason: reason.value }
            : {
                  vat: vat.value,
                  ...(vat.value === 'LD'
                      ? {
                            lines: lines.value.map((choice, index) => ({
                                line: index + 1,
                                choice,
                            })),
                        }
                      : {}),
              }),
    };
}
async function submit() {
    if (
        request.processing ||
        !open.value ||
        completed.value ||
        !eligible.value ||
        !ready.value
    ) {
        return;
    }

    error.value = '';
    const confirming = !!checked.value;
    const picked = selection();
    const body = confirming
        ? { confirmed: true, token: token.value }
        : {
              ...picked,
              ...(props.row
                  ? {
                        number: expectedNumber.value,
                        issuer: props.row.supplier,
                        listing_token: props.row.listingToken,
                    }
                  : {}),
          };

    try {
        const result = await request
            .transform(() => ({ company: props.company, ...body }))
            .submit(confirming ? finish() : review(), {
                onError: (errors) => {
                    error.value = String(
                        errors.approval ??
                            errors.token ??
                            'Reveja as opções da simulação.',
                    );
                },
                onHttpException: ({ status }) => {
                    error.value =
                        status === 429
                            ? 'Aguarde um minuto antes de voltar a simular.'
                            : 'Confirme o acesso à empresa e volte a tentar.';

                    return false;
                },
            });

        if (
            !open.value ||
            result?.simulation !== true ||
            result.sent !== false
        ) {
            throw new Error();
        }

        if (confirming) {
            if (
                result.completed !== true ||
                result.action !== picked.action ||
                result.number !== expectedNumber.value
            ) {
                throw new Error();
            }

            completed.value = true;
            token.value = '';
        } else {
            const approval = result.review;

            if (
                !result.token ||
                !approval ||
                approval.invoice.number !== expectedNumber.value ||
                approval.source !== picked.source ||
                approval.action !== picked.action ||
                approval.reason !== picked.reason ||
                approval.vat !== picked.vat ||
                JSON.stringify(approval.lines) !==
                    JSON.stringify(picked.lines) ||
                (props.row &&
                    (approval.invoice.issuer !== props.row.supplier ||
                        approval.invoice.gross !== props.row.gross ||
                        approval.invoice.currency !== props.row.currency ||
                        approval.invoice.date !== props.row.date ||
                        approval.invoice.tax !== props.row.tax))
            ) {
                throw new Error();
            }

            token.value = result.token;
            checked.value = approval;
        }
    } catch {
        if (open.value) {
            token.value = '';
            checked.value = undefined;
            error.value ||=
                'A simulação não foi concluída. Nenhuma decisão foi enviada.';
        }
    } finally {
        request.response = null;
        request.transform(() => ({}));
        await nextTick();
        step.value?.focus();
    }
}
</script>
<template>
    <div v-if="eligible" :class="row ? '' : 'mt-3'">
        <AppButton
            size="sm"
            :variant="row ? 'outline' : 'quiet'"
            @click="
                reset();
                open = true;
            "
        >
            <FlaskConical class="size-4" aria-hidden="true" />
            {{ row ? 'Simular decisão' : 'Simular com uma factura fictícia' }}
        </AppButton>
        <RecordDialog
            :open="open"
            eyebrow="Exercício · Sem valor fiscal"
            :title="title"
            description="Nada é enviado à AGT. O estado da factura, as compras e o IVA da empresa ficam inalterados."
            @close="close"
            @after-leave="reset"
        >
            <form class="space-y-5 text-sm" @submit.prevent="submit">
                <div
                    ref="step"
                    tabindex="-1"
                    class="flex flex-wrap items-center justify-between gap-2 border-y border-[var(--ui-hairline)] py-4 outline-none"
                >
                    <div class="min-w-0">
                        <p class="font-semibold wrap-anywhere">
                            {{ expectedNumber }}
                        </p>
                        <p class="mt-1 wrap-anywhere text-[var(--ui-ink-2)]">
                            {{
                                row
                                    ? row.supplierName || 'Fornecedor'
                                    : 'Fornecedor fictício'
                            }}
                        </p>
                        <p
                            v-if="row"
                            class="mt-0.5 text-xs text-[var(--ui-ink-3)]"
                        >
                            {{ displayDate(row.date) }} · NIF {{ row.supplier }}
                        </p>
                    </div>
                    <div class="sm:text-right">
                        <span class="text-lg font-semibold tabular-nums">{{
                            displayMoney(
                                row?.gross ?? 1140000,
                                row?.currency ?? 'AOA',
                            )
                        }}</span>
                        <p class="mt-0.5 text-xs text-[var(--ui-ink-3)]">
                            Impostos de
                            {{
                                displayMoney(
                                    row?.tax ?? 140000,
                                    row?.currency ?? 'AOA',
                                )
                            }}
                        </p>
                    </div>
                </div>
                <div
                    v-if="completed"
                    role="status"
                    class="flex items-start gap-3"
                >
                    <Check
                        class="mt-0.5 size-5 shrink-0 text-[var(--ui-success)]"
                        aria-hidden="true"
                    />
                    <p>
                        {{
                            action === 'R'
                                ? 'Rejeição simulada.'
                                : 'Confirmação simulada.'
                        }}
                        Esta resposta é fictícia. Nenhuma assinatura foi pedida.
                    </p>
                </div>
                <template v-else-if="checked">
                    <div aria-live="polite">
                        <h3 class="font-semibold">{{ heading }}</h3>
                        <p class="mt-1 text-[var(--ui-ink-2)]">{{ summary }}</p>
                        <p
                            v-for="line in checked.lines"
                            :key="line.line"
                            class="mt-1 text-[var(--ui-ink-2)]"
                        >
                            {{ examples[line.line - 1] }} ·
                            {{ lineSummary(line.choice) }}
                        </p>
                    </div>
                    <p class="text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                        Tem três minutos para concluir este exercício. A
                        resposta é simulada.
                    </p>
                </template>
                <template v-else>
                    <FormField
                        :for="trigger + '-action'"
                        label="Decisão a experimentar"
                    >
                        <SelectInput
                            :id="trigger + '-action'"
                            v-model="action"
                            :options="choices"
                            :disabled="request.processing"
                            placeholder="Escolha uma decisão"
                            @change="
                                vat = '';
                                reason = '';
                                lines = ['', ''];
                                error = '';
                            "
                        />
                    </FormField>
                    <FormField
                        v-if="action === 'C'"
                        :for="trigger + '-vat'"
                        label="Tratamento do IVA"
                    >
                        <SelectInput
                            :id="trigger + '-vat'"
                            v-model="vat"
                            :options="vatChoices"
                            :disabled="request.processing"
                            placeholder="Escolha um tratamento"
                        />
                        <p
                            class="mt-2 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Valide o enquadramento com o contabilista.
                            {{
                                row
                                    ? 'A opção por linha só está disponível no exemplo fictício.'
                                    : ''
                            }}
                        </p>
                    </FormField>
                    <FormField
                        v-if="action === 'R'"
                        :for="trigger + '-reason'"
                        label="Motivo para este exercício"
                    >
                        <SelectInput
                            :id="trigger + '-reason'"
                            v-model="reason"
                            :options="reasons"
                            :disabled="request.processing"
                            placeholder="Escolha o motivo"
                        />
                    </FormField>
                    <div
                        v-if="vat === 'LD' && action === 'C'"
                        class="space-y-4"
                    >
                        <FormField
                            v-for="(label, i) in examples"
                            :key="label"
                            :for="trigger + '-' + i"
                            :label="i + 1 + ' · ' + label"
                        >
                            <SelectInput
                                :id="trigger + '-' + i"
                                v-model="lines[i]"
                                :disabled="request.processing"
                                :options="lineChoices"
                                placeholder="Escolha a dedução"
                            />
                        </FormField>
                    </div>
                </template>
                <p v-if="error" role="alert" class="text-[var(--ui-warning)]">
                    {{ error }}
                </p>
                <div
                    class="flex flex-wrap items-center justify-end gap-2 border-t border-[var(--ui-hairline)] pt-4"
                >
                    <AppButton v-if="completed" variant="ink" @click="close"
                        >Concluir</AppButton
                    >
                    <template v-else>
                        <AppButton
                            variant="quiet"
                            :disabled="request.processing"
                            @click="checked ? edit() : close()"
                            >{{ checked ? 'Editar' : 'Cancelar' }}</AppButton
                        >
                        <AppButton
                            type="submit"
                            variant="ink"
                            :disabled="!ready || request.processing"
                            >{{
                                request.processing
                                    ? 'A verificar…'
                                    : checked
                                      ? 'Concluir simulação'
                                      : 'Rever simulação'
                            }}</AppButton
                        >
                    </template>
                </div>
            </form>
        </RecordDialog>
    </div>
</template>
