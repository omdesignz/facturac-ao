<script setup lang="ts">
import { ChartNoAxesCombined, Table2 } from '@lucide/vue';
import { ref } from 'vue';
import type { Component } from 'vue';
import EmptyState from '@/components/EmptyState.vue';

/**
 * The shell every chart sits in: title, legend, and the table view.
 *
 * The table is not a fallback — it is the readable-another-way relief that the
 * light-mode contrast check requires, and the answer to "a tooltip as the only
 * way to read a value".
 */
defineProps<{
    title: string;
    subtitle?: string;
    /** Column headers for the table view. */
    columns: string[];
    /** One row of already-formatted strings per data point. */
    rows: string[][];
    flush?: boolean;
    empty?: boolean;
    emptyMessage?: string;
    emptyIcon?: Component;
    emptySize?: 'panel' | 'inline';
}>();

const showTable = ref(false);
</script>

<template>
    <section
        class="viz"
        :class="{
            'overflow-clip rounded-2xl surface': !flush,
            'flex flex-col': empty,
        }"
    >
        <header
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3"
            :class="{ 'px-5 pt-5': !flush }"
        >
            <div class="min-w-0" :class="{ 'flex-1': !$slots.legend }">
                <h2
                    class="text-[0.9375rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]"
                >
                    {{ title }}
                </h2>
                <p
                    v-if="subtitle"
                    class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                >
                    {{ subtitle }}
                </p>
            </div>

            <div
                v-if="!empty || $slots.legend"
                class="ms-auto flex min-w-0 items-center gap-3"
            >
                <slot name="legend" />

                <button
                    v-if="!empty"
                    type="button"
                    :aria-pressed="showTable"
                    class="icon-button text-[var(--ui-ink-3)] focus-ring hover:bg-[var(--ui-well)] hover:text-[var(--ui-ink)] aria-pressed:bg-[var(--ui-well)] aria-pressed:text-[var(--ui-ink)]"
                    :title="showTable ? 'Ver gráfico' : 'Ver tabela'"
                    @click="showTable = !showTable"
                >
                    <span class="sr-only">{{
                        showTable ? 'Ver gráfico' : 'Ver tabela'
                    }}</span>
                    <Table2 class="size-4" aria-hidden="true" />
                </button>
            </div>
            <div v-if="$slots.lead" class="min-w-0 basis-full">
                <slot name="lead" />
            </div>
        </header>

        <EmptyState
            v-if="empty"
            class="flex-1"
            :class="emptySize === 'inline' ? 'min-h-24' : 'min-h-44'"
            :size="emptySize"
            :icon="emptyIcon ?? ChartNoAxesCombined"
            :title="emptyMessage ?? 'Sem dados para este período.'"
        >
            <template v-if="$slots.empty" #default
                ><slot name="empty"
            /></template>
        </EmptyState>

        <div
            v-else-if="showTable"
            class="mt-4 max-h-80 overflow-auto border-t border-[var(--ui-line)]"
        >
            <table
                class="min-w-full text-left text-sm"
                :aria-label="`${title}, em tabela`"
            >
                <thead
                    class="sticky top-0 border-b border-[var(--ui-line)] bg-[var(--surface-raised)]"
                >
                    <tr>
                        <th
                            v-for="(column, index) in columns"
                            :key="column"
                            scope="col"
                            :class="[
                                index === 0 ? 'text-left' : 'text-right',
                                'px-5 py-3 eyebrow text-[var(--ui-ink-3)]',
                            ]"
                        >
                            {{ column }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--ui-line)]">
                    <tr v-for="(row, rowIndex) in rows" :key="rowIndex">
                        <td
                            v-for="(cell, cellIndex) in row"
                            :key="cellIndex"
                            :class="[
                                cellIndex === 0
                                    ? 'text-left text-[var(--ui-ink-2)]'
                                    : 'text-right numeric text-[var(--ui-ink)]',
                                'px-5 py-2.5',
                            ]"
                        >
                            {{ cell }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-else :class="flush ? 'pt-2' : 'px-5 pt-5 pb-4'">
            <slot />
        </div>
    </section>
</template>
