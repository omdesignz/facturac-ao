<script setup lang="ts">
import { ChevronDown, X } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import { chartShare } from '@/lib/chart-axis';
import { categoryColor, displayMoney } from '@/lib/purchases';
import type { Category, ExpenseTotal } from '@/lib/purchases';

const props = defineProps<{
    total: ExpenseTotal;
    categories: Category[];
    active: string;
    filtered: boolean;
    supplier?: boolean;
}>();
const emit = defineEmits<{ filter: [category: string] }>();
const listId = useId();
const expanded = ref(false);
const highlighted = ref('');
const segments = computed(() =>
    props.total.categories.map(({ category, gross }) => ({
        category,
        name:
            props.categories.find((item) => item.value === category)?.label ??
            'Por classificar',
        amount: displayMoney(gross, props.total.currency),
        share: chartShare(gross, props.total.gross),
        weight: Number(gross),
        color: categoryColor(category),
    })),
);

function filter(category: string) {
    highlighted.value = '';
    emit('filter', props.active === category ? '' : category);
}
</script>

<template>
    <section
        :aria-label="'Despesas em ' + total.currency"
        class="grid items-center gap-4 rounded-2xl border border-[var(--ui-hairline)] bg-[var(--surface-raised)] p-4 sm:gap-5 sm:p-6 xl:grid-cols-[minmax(15rem,0.42fr)_minmax(0,1fr)] xl:gap-8"
    >
        <div class="min-w-0">
            <h2 class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]">
                {{
                    filtered
                        ? 'Total da selecção'
                        : supplier
                          ? 'Total deste fornecedor'
                          : 'Total das despesas'
                }}
            </h2>
            <p
                class="mt-1 text-[1.65rem] font-semibold tracking-[-0.04em] wrap-anywhere tabular-nums"
            >
                {{ displayMoney(total.gross, total.currency) }}
            </p>
            <p class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]">
                Impostos · {{ displayMoney(total.tax, total.currency) }}
            </p>
        </div>
        <div
            class="@container min-w-0 xl:border-s xl:border-[var(--ui-line)] xl:ps-8"
        >
            <template v-if="segments.length > 1">
                <!-- Each visual segment extends the pointer target of the corresponding filter below. -->
                <div
                    class="-my-2 flex h-7 gap-[3px] overflow-hidden rounded-md"
                    aria-hidden="true"
                >
                    <div
                        v-for="part in segments"
                        :key="part.category"
                        class="flex min-w-[2px] cursor-pointer items-center"
                        :style="{ flexGrow: part.weight }"
                        @mouseenter="highlighted = part.category"
                        @mouseleave="highlighted = ''"
                        @click="filter(part.category)"
                    >
                        <span
                            class="h-3 w-full rounded-[2px] transition-opacity motion-reduce:transition-none"
                            :class="
                                highlighted && part.category !== highlighted
                                    ? 'opacity-40'
                                    : 'opacity-100'
                            "
                            :style="{ backgroundColor: part.color }"
                        />
                    </div>
                </div>
                <button
                    type="button"
                    class="mt-2 flex min-h-10 w-full items-center justify-between rounded-md text-[0.8125rem] font-medium text-[var(--ui-ink-2)] focus-ring md:hidden"
                    :aria-expanded="expanded"
                    :aria-controls="listId"
                    @click="expanded = !expanded"
                >
                    {{ expanded ? 'Ocultar categorias' : 'Ver por categoria' }}
                    <ChevronDown
                        :class="[
                            'size-4 transition-transform',
                            expanded && 'rotate-180',
                        ]"
                        aria-hidden="true"
                    />
                </button>
            </template>
            <div
                :id="listId"
                :class="[
                    '-mx-2 grid gap-x-3 gap-y-1',
                    segments.length > 1 &&
                        'md:mt-3 @min-[26rem]:grid-cols-2 @min-[40rem]:grid-cols-3',
                    segments.length > 1 && !expanded && 'max-md:hidden',
                ]"
            >
                <button
                    v-for="part in segments"
                    :key="part.category"
                    type="button"
                    class="grid min-h-11 grid-cols-[0.5rem_minmax(0,1fr)] content-center items-baseline gap-x-2 gap-y-0.5 rounded-lg px-2 py-1 text-start text-xs leading-5 focus-ring transition-colors hover:bg-[var(--ui-wash)] focus-visible:bg-[var(--ui-wash)]"
                    :aria-pressed="active === part.category"
                    @focus="highlighted = part.category"
                    @blur="highlighted = ''"
                    @mouseenter="highlighted = part.category"
                    @mouseleave="highlighted = ''"
                    @click="filter(part.category)"
                >
                    <span
                        class="size-2 rounded-full"
                        :style="{ backgroundColor: part.color }"
                        aria-hidden="true"
                    />
                    <span
                        class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5"
                    >
                        <span class="text-[var(--ui-ink-2)]">{{
                            part.name
                        }}</span>
                        <span
                            v-if="segments.length > 1"
                            class="flex w-full flex-wrap items-baseline justify-between gap-x-2"
                        >
                            <span
                                class="text-[0.875rem] font-semibold wrap-anywhere tabular-nums"
                                >{{ part.amount }}</span
                            >
                            <span class="text-[var(--ui-ink-3)] tabular-nums">{{
                                part.share
                            }}</span>
                        </span>
                        <span
                            v-else-if="active === part.category"
                            class="inline-flex items-center gap-1 font-medium"
                        >
                            Retirar filtro
                            <X class="size-3.5" aria-hidden="true" />
                        </span>
                        <span v-else class="font-medium tabular-nums">{{
                            part.share
                        }}</span>
                    </span>
                </button>
            </div>
        </div>
    </section>
</template>
