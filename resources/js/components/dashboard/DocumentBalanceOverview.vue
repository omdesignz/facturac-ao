<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import { computed, ref } from 'vue';

export interface DocumentOverview {
    from: string;
    to: string;
    cleared: number;
    current: number;
    overdue: number;
    drafts: number;
    issued: number;
    total: number;
}

interface Group {
    key: string;
    label: string;
    count: number;
    colour: string;
    hollow?: boolean;
}

const props = defineProps<{
    summary: DocumentOverview;
    period: string;
    href: string;
}>();

const groups = computed<Group[]>(() => [
    {
        key: 'cleared',
        label: 'Sem saldo',
        count: props.summary.cleared,
        colour: 'var(--color-accent-400)',
    },
    {
        key: 'current',
        label: 'Por vencer',
        count: props.summary.current,
        colour: 'var(--color-accent-200)',
    },
    {
        key: 'overdue',
        label: 'Em atraso',
        count: props.summary.overdue,
        colour: 'var(--ui-critical)',
    },
    {
        key: 'drafts',
        label: 'Rascunhos',
        count: props.summary.drafts,
        colour: 'var(--ui-ink-3)',
        /** Not issued yet, so an outline waiting to be filled. */
        hollow: true,
    },
]);

/**
 * One dot per document, up to a bounded plot; past that each dot stands for the
 * same number of documents in every group, so the shares stay comparable.
 */
const capacity = 240;
const unit = computed(() =>
    Math.max(1, Math.ceil(props.summary.total / capacity)),
);
const dots = computed(() =>
    groups.value.flatMap((group) =>
        Array.from(
            { length: Math.ceil(group.count / unit.value) },
            (_, at) => ({
                id: `${group.key}-${at}`,
                group: group.key,
                style: group.hollow
                    ? { boxShadow: `inset 0 0 0 1.5px ${group.colour}` }
                    : { background: group.colour },
            }),
        ),
    ),
);

/** The state the pointer is on; the other dots step back. */
const picked = ref<string | null>(null);

const number = (value: number): string =>
    new Intl.NumberFormat('pt-AO').format(value);
</script>

<template>
    <section
        class="flex min-w-0 flex-col gap-5 rounded-xl bg-[var(--surface-raised)] p-5 shadow-[var(--ui-card-shadow)]"
        aria-labelledby="document-overview-title"
    >
        <header class="flex flex-wrap items-center gap-2">
            <h2 id="document-overview-title" class="text-sm font-semibold">
                Documentos de venda de {{ period }}
            </h2>
            <span class="numeric text-xs text-[var(--ui-ink-3)]">{{
                number(summary.total)
            }}</span>
            <Link
                :href="href"
                class="-my-1 ms-auto -me-2 inline-flex min-h-8 items-center gap-1 rounded-lg px-2 text-xs font-medium text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] active:bg-[var(--ui-well)]"
            >
                Ver documentos
                <ArrowUpRight class="size-3.5" aria-hidden="true" />
            </Link>
        </header>

        <p
            v-if="summary.total === 0"
            class="text-[0.8125rem] text-[var(--ui-ink-3)]"
        >
            Ainda não há documentos de venda neste mês.
        </p>
        <div v-else class="flex flex-wrap gap-2" aria-hidden="true">
            <span
                v-for="dot in dots"
                :key="dot.id"
                class="size-3 rounded-full transition-opacity"
                :class="picked && picked !== dot.group ? 'opacity-20' : ''"
                :style="dot.style"
            />
        </div>

        <dl
            class="grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-4"
            @pointerleave="picked = null"
        >
            <div
                v-for="group in groups"
                :key="group.key"
                class="flex min-w-0 flex-col-reverse gap-1"
                @pointerenter="picked = group.count > 0 ? group.key : null"
            >
                <dt
                    class="flex items-center gap-1.5 text-xs text-[var(--ui-ink-2)]"
                >
                    <span
                        class="size-2 shrink-0 rounded-full"
                        :style="
                            group.hollow
                                ? {
                                      boxShadow: `inset 0 0 0 1.5px ${group.colour}`,
                                  }
                                : { background: group.colour }
                        "
                        aria-hidden="true"
                    />
                    {{ group.label }}
                </dt>
                <dd
                    class="numeric text-lg leading-none font-semibold tracking-[-0.02em]"
                    :class="
                        group.count === 0
                            ? 'text-[var(--ui-ink-3)]'
                            : 'text-[var(--ui-ink)]'
                    "
                >
                    {{ number(group.count) }}
                </dd>
            </div>
        </dl>

        <p class="text-xs/5 text-[var(--ui-ink-3)]">
            <template v-if="summary.total > 0">{{
                unit === 1
                    ? 'Cada ponto é um documento.'
                    : `Cada ponto representa até ${number(unit)} documentos.`
            }}</template>
            Sem saldo inclui pagamentos, compensações e documentos sem cobrança.
        </p>
    </section>
</template>
