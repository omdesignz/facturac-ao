<script setup lang="ts">
import {
    ListFilter,
    ChevronLeft,
    ChevronRight,
    Rows3,
    Table2,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { displayDate, isIsoDate } from '@/lib/dates';
import { plural } from '@/lib/plural';

const props = defineProps<{
    result: { count: number; rows: Record<string, string | number | null>[] };
    columns: Record<string, { label: string; format: string }>;
    selected: string[];
}>();

const onPhone = useMediaQuery('(max-width: 47.999rem)');
const tableSelected = ref(false);
const index = ref(0);
const current = computed(() => props.result.rows[index.value]);
const number = new Intl.NumberFormat('pt-AO', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

watch(
    () => props.result,
    () => {
        index.value = 0;
    },
);
function cell(value: string | number | null, key: string): string {
    if (value === null) {
        return '—';
    }

    if (
        props.columns[key].format === 'date' &&
        typeof value === 'string' &&
        isIsoDate(value)
    ) {
        return displayDate(value);
    }

    if (props.columns[key].format === 'money' && typeof value === 'number') {
        return number.format(value);
    }

    return String(value);
}
</script>

<template>
    <div
        class="mt-6 min-w-0 overflow-hidden rounded-xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
    >
        <div
            class="flex items-center justify-between gap-2 border-b border-[var(--ui-hairline)] px-4 py-4 text-[0.84375rem] sm:px-5"
        >
            <div
                role="status"
                class="flex flex-wrap items-baseline gap-x-2 gap-y-1"
            >
                <strong>Pré-visualização</strong>
                <span class="text-[var(--ui-ink-3)]">
                    <template v-if="result.count > result.rows.length"
                        >Primeiros {{ result.rows.length }} de
                        {{
                            plural(result.count, 'documento', 'documentos')
                        }}</template
                    >
                    <template v-else>{{
                        plural(result.count, 'documento', 'documentos')
                    }}</template>
                </span>
            </div>
            <AppButton
                v-if="onPhone && current"
                class="shrink-0"
                size="sm"
                :aria-label="
                    tableSelected
                        ? 'Ver documento a documento'
                        : 'Ver em tabela'
                "
                @click="tableSelected = !tableSelected"
            >
                <component
                    :is="tableSelected ? Rows3 : Table2"
                    class="size-4"
                    aria-hidden="true"
                />
                {{ tableSelected ? 'Ficha' : 'Tabela' }}
            </AppButton>
        </div>
        <div v-if="onPhone && !tableSelected && current">
            <div
                v-if="result.rows.length > 1"
                class="flex items-center justify-between bg-[var(--ui-head)] px-2 py-1 text-[0.8125rem] font-semibold tabular-nums"
            >
                <button
                    type="button"
                    class="icon-button rounded-lg focus-ring hover:bg-[var(--surface-raised)] disabled:opacity-40"
                    :disabled="index === 0"
                    aria-label="Documento anterior"
                    @click="index--"
                >
                    <ChevronLeft class="size-4" aria-hidden="true" />
                </button>
                <span aria-live="polite" aria-atomic="true"
                    >Documento {{ index + 1 }} de {{ result.rows.length }}</span
                >
                <button
                    type="button"
                    class="icon-button rounded-lg focus-ring hover:bg-[var(--surface-raised)] disabled:opacity-40"
                    :disabled="index === result.rows.length - 1"
                    aria-label="Documento seguinte"
                    @click="index++"
                >
                    <ChevronRight class="size-4" aria-hidden="true" />
                </button>
            </div>
            <dl
                class="divide-y divide-[var(--ui-hairline)] px-4 text-[0.8125rem]/5"
            >
                <div
                    v-for="key in selected"
                    :key="key"
                    class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 py-3 [overflow-wrap:anywhere]"
                >
                    <dt class="text-[var(--ui-ink-3)]">
                        {{ columns[key].label }}
                    </dt>
                    <dd class="text-start font-[550] tabular-nums">
                        {{ cell(current[key], key) }}
                    </dd>
                </div>
            </dl>
        </div>
        <div
            v-else-if="result.rows.length"
            class="report-table focus-ring"
            tabindex="0"
            role="region"
            aria-label="Pré-visualização das transacções"
        >
            <table
                class="data-table w-full min-w-max text-start text-[0.8125rem]"
            >
                <thead>
                    <tr>
                        <th
                            v-for="key in selected"
                            scope="col"
                            :key="key"
                            :class="
                                columns[key].format === 'money'
                                    ? 'text-end'
                                    : 'text-start'
                            "
                        >
                            {{ columns[key].label }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--ui-hairline)]">
                    <tr v-for="(row, i) in result.rows" :key="i">
                        <td
                            v-for="key in selected"
                            :key="key"
                            :class="
                                columns[key].format === 'money'
                                    ? 'text-end tabular-nums'
                                    : 'text-start'
                            "
                        >
                            {{ cell(row[key], key) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <EmptyState
            v-else
            :icon="ListFilter"
            title="Sem movimentos para os filtros seleccionados."
            description="Pode descarregar o ficheiro só com os cabeçalhos."
        />
    </div>
</template>
<style scoped>
.report-table {
    overflow: auto;
    max-height: max(14rem, calc(100dvh - 19rem));
    min-height: 4rem;
    scrollbar-color: light-dark(#aab1bf, #676973) transparent;
    overscroll-behavior-x: contain;
}
.report-table th {
    position: sticky;
    top: 0;
    background: var(--ui-head);
    box-shadow: 0 1px var(--ui-hairline);
    z-index: 1;
}
.report-table td {
    max-width: 23rem;
    overflow-wrap: anywhere;
    white-space: normal;
}
.report-table .tabular-nums {
    white-space: nowrap;
}
.report-table tr:hover {
    background-color: var(--ui-wash);
}
</style>
