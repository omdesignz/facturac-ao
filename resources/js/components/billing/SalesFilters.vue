<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import {
    CalendarRange,
    ChevronDown,
    FileSpreadsheet,
    LoaderCircle,
    X,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import PeriodShortcuts from '@/components/PeriodShortcuts.vue';
import { formatSalesPeriod } from '@/lib/packages';
import type { SalesPeriod } from '@/lib/packages';

const props = defineProps<{
    title: string;
    description?: string;
    filters: SalesPeriod;
    baseUrl: string;
    recentUrl: string;
    exportUrl: string;
    exportLabel?: string;
    empty?: boolean;
}>();

const page = usePage();
const form = useForm({ ...props.filters });
const expanded = ref(false);
const trigger = ref<HTMLElement | null>(null);
const edited = ref(false);
const pending = computed(() => edited.value || form.isDirty || form.processing);
const reversed = computed(() =>
    Boolean(form.from && form.to && form.from > form.to),
);
const monthFormatter = new Intl.DateTimeFormat('pt-PT', {
    month: 'short',
    timeZone: 'Africa/Luanda',
});
const today = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Africa/Luanda',
}).format(new Date());
function shortDay(iso: string, withYear = true, withMonth = true): string {
    const month = monthFormatter
        .format(new Date(iso + 'T12:00:00+01:00'))
        .replace('.', '');

    return [
        Number(iso.slice(8)),
        withMonth && month,
        withYear && iso.slice(0, 4),
    ]
        .filter(Boolean)
        .join(' ');
}
const periodLabel = computed(() => {
    const { from, to } = props.filters;

    if (from && to) {
        if (from === to) {
            return shortDay(to);
        }

        const sameMonth = from.slice(0, 7) === to.slice(0, 7);

        return (
            shortDay(from, from.slice(0, 4) !== to.slice(0, 4), !sameMonth) +
            (sameMonth ? '–' : ' – ') +
            shortDay(to)
        );
    }

    return from
        ? 'Desde ' + shortDay(from)
        : to
          ? 'Até ' + shortDay(to)
          : 'Todo o histórico';
});
const errorMessage = computed(() =>
    reversed.value
        ? 'A data final não pode ser anterior à data inicial.'
        : (form.errors.from ?? form.errors.to),
);
watch(
    () => props.filters,
    (next) => {
        form.defaults({ ...next });
        form.resetAndClearErrors();
        edited.value = false;
        expanded.value = false;
    },
);

function choosePeriod(from: string, to: string): void {
    form.clearErrors();
    form.from = from;
    form.to = to;
}

function togglePeriod(): void {
    if (form.processing) {
        return;
    }

    if (expanded.value) {
        form.resetAndClearErrors();
        edited.value = false;
        trigger.value?.querySelector('button')?.focus({ preventScroll: true });
    }

    expanded.value = !expanded.value;
}

async function apply(event: SubmitEvent): Promise<void> {
    const element = event.currentTarget as HTMLFormElement;
    await nextTick();
    const invalid = element.querySelector<HTMLInputElement>(
        'input[aria-invalid="true"]',
    );

    if (invalid) {
        form.setError(
            invalid.id === 'sales-from' ? 'from' : 'to',
            'Indique uma data válida.',
        );
        invalid.focus();

        return;
    }

    if (reversed.value || form.processing) {
        return;
    }

    form.transform(({ from, to }) => ({
        from: from || undefined,
        to: to || undefined,
    })).get(props.baseUrl, { preserveScroll: true, preserveState: 'errors' });
}
</script>

<template>
    <div class="@container/report">
        <header
            class="flex flex-wrap items-center justify-between gap-x-5 gap-y-3"
        >
            <div class="min-w-0">
                <h1
                    class="text-page-title leading-[1.2] font-[650] tracking-[-0.03em] wrap-anywhere text-[var(--ui-ink)]"
                >
                    {{ title }}
                </h1>
                <p
                    v-if="description || $slots.meta"
                    class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                >
                    <slot name="meta" />{{ description }}
                </p>
            </div>
            <div
                class="flex min-w-0 flex-wrap items-center gap-2 @max-[36rem]/report:w-full"
            >
                <template v-if="!empty">
                    <div
                        ref="trigger"
                        class="min-w-0 @max-[36rem]/report:flex-1"
                        :class="{
                            '@max-[19rem]/report:basis-full':
                                $slots.actions && periodLabel.length > 15,
                        }"
                    >
                        <AppButton
                            class="max-w-full @max-[36rem]/report:w-full @max-[24rem]/report:gap-1.5! @max-[24rem]/report:px-2!"
                            :aria-expanded="expanded"
                            aria-controls="sales-period"
                            :title="
                                filters.from && filters.to
                                    ? formatSalesPeriod({
                                          from: filters.from,
                                          to: filters.to,
                                      })
                                    : periodLabel
                            "
                            :aria-label="'Período de vendas · ' + periodLabel"
                            @click="togglePeriod"
                        >
                            <CalendarRange
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span
                                class="text-balance tabular-nums @max-[25rem]/report:text-[0.8125rem]"
                                >{{ periodLabel }}</span
                            >
                            <ChevronDown
                                class="size-3.5 shrink-0 text-[var(--ui-ink-3)] motion-safe:transition-transform @max-[23rem]/report:hidden"
                                :class="{ 'rotate-180': expanded }"
                                aria-hidden="true"
                            />
                        </AppButton>
                    </div>
                    <AppButton
                        :href="pending ? undefined : exportUrl"
                        :disabled="pending"
                        :aria-label="exportLabel ?? 'Exportar Excel'"
                        :title="exportLabel ?? 'Exportar Excel'"
                        class="@max-[32rem]/report:size-10! @max-[32rem]/report:min-w-0! @max-[32rem]/report:px-0!"
                        external
                    >
                        <FileSpreadsheet
                            class="size-4 text-[var(--ui-positive)]"
                            aria-hidden="true"
                        />
                        <span class="@max-[32rem]/report:sr-only">{{
                            exportLabel ?? 'Exportar Excel'
                        }}</span>
                    </AppButton>
                </template>
                <slot name="actions" />
            </div>
        </header>
        <div
            v-if="!empty && !filters.from && !expanded"
            class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
        >
            <Link
                :href="recentUrl"
                class="rounded font-semibold text-[var(--ui-ink)] underline underline-offset-4 focus-ring hover:text-[var(--ui-gold-ink)]"
                >Comparar os últimos 30 dias</Link
            >
            ou escolha uma data inicial.
        </div>
        <form
            v-show="expanded"
            id="sales-period"
            class="mt-4 rounded-2xl border border-[var(--ui-hairline)] bg-[var(--surface-raised)] p-4 sm:p-5"
            aria-label="Filtrar vendas por data de pagamento"
            @submit.prevent="apply"
            @input="edited = true"
            @keydown.esc="!$event.defaultPrevented && togglePeriod()"
        >
            <div
                class="flex flex-wrap items-start justify-between gap-2 @max-[31rem]/report:[&_a]:px-1! @max-[31rem]/report:[&_button]:px-1!"
            >
                <div
                    class="flex flex-1 flex-wrap items-center gap-1.5 @max-[31rem]/report:grid @max-[31rem]/report:grid-cols-2"
                >
                    <PeriodShortcuts
                        class="@max-[31rem]/report:contents"
                        :today="today"
                        :start="form.from"
                        :end="form.to"
                        @select="choosePeriod"
                    />
                    <Link
                        :href="recentUrl"
                        class="inline-flex items-center justify-center rounded-lg bg-[var(--ui-head)] px-3 py-2 text-center text-[0.8125rem] font-medium text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] pointer-coarse:min-h-11"
                        >Últimos 30 dias</Link
                    >
                </div>
                <button
                    class="icon-button focus-ring @max-[31rem]/report:hidden"
                    type="button"
                    aria-label="Fechar período sem aplicar"
                    @click="togglePeriod"
                >
                    <X class="size-4" aria-hidden="true" />
                </button>
            </div>
            <div
                class="mt-4 grid grid-cols-2 items-end gap-x-3 gap-y-4 @min-[40rem]/report:flex"
            >
                <FormField
                    class="min-w-0 @max-[27rem]/report:col-span-2 @min-[40rem]/report:w-48"
                    for="sales-from"
                    label="De"
                >
                    <DateInput
                        id="sales-from"
                        v-model="form.from"
                        placeholder="Início"
                        aria-label="Data inicial"
                        describedby="sales-period-message"
                        :max-date="form.to ?? undefined"
                        @update:model-value="form.clearErrors('from')"
                    />
                </FormField>
                <FormField
                    class="min-w-0 @max-[27rem]/report:col-span-2 @min-[40rem]/report:w-48"
                    for="sales-to"
                    label="Até"
                >
                    <DateInput
                        id="sales-to"
                        v-model="form.to"
                        placeholder="Hoje"
                        aria-label="Data final"
                        describedby="sales-period-message"
                        :min-date="form.from ?? undefined"
                        @update:model-value="form.clearErrors('to')"
                    />
                </FormField>
                <div class="col-span-2 flex flex-wrap items-center gap-2">
                    <AppButton
                        type="submit"
                        variant="ink"
                        :disabled="form.processing || reversed"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            aria-hidden="true"
                            class="size-4 animate-spin"
                        />Aplicar período
                    </AppButton>
                    <AppButton variant="quiet" :href="baseUrl"
                        >Limpar</AppButton
                    >
                </div>
            </div>
            <div id="sales-period-message" class="mt-2" aria-live="polite">
                <FormError v-if="errorMessage" :message="errorMessage" />
                <p v-else class="text-xs/5 text-[var(--ui-ink-3)]">
                    {{
                        pending
                            ? 'Aplique as datas para actualizar as vendas e exportar.'
                            : 'Data de confirmação do pagamento, à hora de Luanda.'
                    }}
                </p>
            </div>
        </form>
        <FormError
            v-if="page.props.errors.export"
            class="mt-3"
            :message="page.props.errors.export"
        />
    </div>
</template>
