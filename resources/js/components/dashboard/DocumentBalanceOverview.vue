<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    Check,
    Clock3,
    CircleAlert,
    Files,
    FilePenLine,
} from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import { chartShare } from '@/lib/chart-axis';
import { balanceTicks, documentSectors } from '@/lib/document-sectors';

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

const props = defineProps<{
    summary: DocumentOverview;
    period: string;
    href: string;
}>();
const number = new Intl.NumberFormat('pt-AO').format;
const id = useId();
const statuses = [
    {
        key: 'cleared',
        label: 'Sem saldo',
        icon: Check,
        start: '#05866b',
        end: '#28ce9c',
        ink: '#047356',
    },
    {
        key: 'current',
        label: 'Por vencer',
        icon: Clock3,
        start: '#f3970c',
        end: '#ffd369',
        ink: '#915000',
    },
    {
        key: 'overdue',
        label: 'Em atraso',
        icon: CircleAlert,
        start: '#e24863',
        end: '#ff8a84',
        ink: '#b42341',
    },
    {
        key: 'drafts',
        label: 'Rascunhos',
        icon: FilePenLine,
        start: '#8294af',
        end: '#c4d2e7',
        ink: '#52617b',
    },
] as const;
type Status = (typeof statuses)[number]['key'];

const groups = computed(() =>
    statuses.map((status) => ({
        ...status,
        count: props.summary[status.key],
        share: chartShare(props.summary[status.key], props.summary.total),
        style: { '--ink': status.ink, '--tint': status.end },
    })),
);
const plot = computed(() => documentSectors(groups.value));
const legendColumns = computed(() => {
    const largest = Math.max(...groups.value.map((group) => group.count));

    if (largest >= 100_000) {
        return 'grid-cols-1';
    }

    if (largest >= 10_000) {
        return 'grid-cols-1 @min-[20rem]/balance:grid-cols-2';
    }

    return largest >= 100
        ? 'grid-cols-1 @min-[18.5rem]/balance:grid-cols-2'
        : 'grid-cols-2';
});
const hovered = ref<Status | null>(null);
const pinned = ref<Status | null>(null);
const active = computed(() =>
    groups.value.find((group) => group.key === (hovered.value ?? pinned.value)),
);
const count = computed(() => active.value?.count ?? props.summary.total);

const countSize = computed(() => {
    if (count.value >= 10_000_000) {
        return 'text-sm';
    }

    if (count.value >= 100_000) {
        return 'text-xl';
    }

    return count.value >= 10_000 ? 'text-2xl' : 'text-[2.125rem]';
});

function preview(key: Status, event: PointerEvent) {
    if (event.pointerType !== 'touch') {
        hovered.value = key;
    }
}

function toggle(key: Status) {
    hovered.value = null;
    pinned.value = pinned.value === key ? null : key;
}
</script>

<template>
    <section
        aria-labelledby="balance-overview"
        @keydown.esc="
            pinned = null;
            hovered = null;
        "
        class="@container/balance flex min-w-0 flex-col gap-1.5 rounded-2xl bg-[var(--surface-raised)] p-5 shadow-[var(--ui-card-shadow)]"
    >
        <header class="flex min-h-8 items-center justify-between gap-2">
            <h2
                id="balance-overview"
                class="text-[0.9375rem] font-semibold tracking-[-0.02em]"
            >
                Documentos de venda de {{ period }}
            </h2>
            <Link
                :href="href"
                aria-label="Ver documentos"
                class="inline-flex min-h-8 min-w-8 shrink-0 items-center justify-center gap-1 rounded-lg text-[0.78125rem] font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)] @max-[22rem]/balance:hover:bg-[var(--ui-wash)]"
                ><span class="hidden @min-[22rem]/balance:inline"
                    >Ver todos</span
                >
                <ArrowUpRight
                    class="size-4 @min-[22rem]/balance:size-3.5"
                    aria-hidden="true"
            /></Link>
        </header>

        <div
            class="relative flex min-h-[13.25rem] flex-1 items-center justify-center overflow-hidden"
        >
            <svg
                class="absolute h-[13.25rem] w-[20.25rem] max-w-none"
                viewBox="-162 -106 324 212"
                fill="none"
                aria-hidden="true"
            >
                <defs>
                    <linearGradient
                        v-for="arc in plot.arcs"
                        :id="id + arc.key"
                        :key="arc.key"
                        gradientUnits="userSpaceOnUse"
                        :x1="arc.from[0]"
                        :y1="arc.from[1]"
                        :x2="arc.to[0]"
                        :y2="arc.to[1]"
                    >
                        <stop :stop-color="arc.start" />
                        <stop offset="1" :stop-color="arc.end" />
                    </linearGradient>
                </defs>
                <path
                    :d="balanceTicks"
                    stroke="var(--ui-ink-3)"
                    stroke-linecap="round"
                    opacity=".32"
                />
                <g v-if="!summary.total">
                    <circle
                        r="71.5"
                        stroke="var(--ui-well)"
                        stroke-width="27"
                    />
                    <circle
                        r="71.5"
                        stroke="var(--ui-ink-3)"
                        stroke-width="25"
                        stroke-dasharray="1 3"
                        opacity=".12"
                    />
                </g>
                <g
                    v-for="arc in plot.arcs"
                    :key="arc.key"
                    :style="arc.style"
                    class="text-[var(--ink)] dark:text-[var(--tint)]"
                >
                    <path
                        :data-sector="arc.key"
                        :d="arc.path"
                        :fill="'url(#' + id + arc.key + ')'"
                        fill-rule="evenodd"
                        :stroke="'url(#' + id + arc.key + ')'"
                        :stroke-width="active?.key === arc.key ? 5 : 0"
                        stroke-opacity=".38"
                        stroke-linejoin="round"
                        paint-order="stroke"
                        class="cursor-pointer transition-[stroke-width,opacity] duration-150 ease-out motion-reduce:transition-none"
                        :class="
                            active && active.key !== arc.key && 'opacity-45'
                        "
                        @pointerenter="preview(arc.key, $event)"
                        @pointerleave="hovered = null"
                        @click="toggle(arc.key)"
                    />
                    <g
                        v-if="plot.labelsFit"
                        class="pointer-events-none hidden @min-[19.5rem]/balance:inline"
                    >
                        <path
                            :d="arc.leader"
                            stroke="currentColor"
                            stroke-linecap="round"
                            opacity=".52"
                        />
                        <circle
                            :cx="arc.dot[0]"
                            :cy="arc.dot[1]"
                            r="2"
                            fill="currentColor"
                        />
                        <text
                            :x="arc.side * 112"
                            :y="arc.y + 4"
                            :text-anchor="arc.side > 0 ? 'start' : 'end'"
                            font-size="12"
                            font-weight="600"
                            fill="currentColor"
                        >
                            {{ arc.share }}
                        </text>
                    </g>
                </g>
            </svg>
            <div
                class="pointer-events-none relative grid justify-items-center gap-0.5 text-center"
                aria-hidden="true"
            >
                <span
                    v-if="active"
                    :style="active.style"
                    class="inline-flex h-5 items-center rounded-full bg-[color-mix(in_srgb,var(--tint)_18%,transparent)] px-2 text-xs font-semibold text-[var(--ink)] tabular-nums dark:text-[var(--tint)]"
                    >{{ active.share }}</span
                >
                <Files v-else class="my-0.5 size-4 text-[var(--ui-ink-3)]" />
                <span
                    class="leading-[1.1] font-semibold tracking-[-0.045em] tabular-nums"
                    :class="countSize"
                    >{{ number(count) }}</span
                >
                <span class="text-xs text-[var(--ui-ink-3)]">{{
                    active?.label ??
                    (summary.total === 1 ? 'Documento' : 'Documentos')
                }}</span>
            </div>
            <span class="sr-only"
                >{{ number(summary.total) }}
                {{ summary.total === 1 ? 'documento' : 'documentos' }}</span
            >
        </div>
        <dl
            v-if="summary.total"
            :class="legendColumns"
            class="grid gap-x-3 gap-y-0.5 border-t border-[var(--ui-line)] pt-2 @min-[20rem]/balance:gap-x-5"
        >
            <div
                v-for="group in groups"
                :key="group.key"
                :style="group.style"
                class="relative flex min-h-8 items-center justify-between gap-1 rounded-lg text-[0.8125rem] hover:bg-[var(--ui-wash)] pointer-coarse:min-h-11"
                :class="pinned === group.key && 'bg-[var(--ui-wash)]'"
                @pointerenter="preview(group.key, $event)"
                @pointerleave="hovered = null"
            >
                <dt>
                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg text-start font-medium text-[var(--ui-ink-2)] focus-ring after:absolute after:inset-0"
                        :aria-pressed="pinned === group.key"
                        :aria-label="
                            group.label +
                            ', ' +
                            number(group.count) +
                            ', ' +
                            group.share
                        "
                        @click="toggle(group.key)"
                        @focus="hovered = group.key"
                        @blur="hovered = null"
                    >
                        <span
                            class="grid size-[1.375rem] shrink-0 place-items-center rounded-md bg-[color-mix(in_srgb,var(--tint)_18%,transparent)] text-[var(--ink)] dark:text-[var(--tint)]"
                            aria-hidden="true"
                            ><component :is="group.icon" class="size-3.5"
                        /></span>
                        <span class="grid">
                            {{ group.label }}
                            <span
                                aria-hidden="true"
                                class="text-[0.71875rem]/4 text-[var(--ui-ink-3)] tabular-nums"
                                :class="
                                    plot.labelsFit &&
                                    '@min-[19.5rem]/balance:hidden'
                                "
                                >{{ group.share }}</span
                            >
                        </span>
                    </button>
                </dt>
                <dd class="font-semibold whitespace-nowrap tabular-nums">
                    {{ number(group.count) }}
                </dd>
            </div>
        </dl>
        <p v-else class="text-center text-[0.8125rem] text-[var(--ui-ink-3)]">
            Ainda não há documentos de venda neste mês.
        </p>
        <p class="sr-only">
            Sem saldo inclui pagamentos, compensações e documentos sem cobrança.
            Saldos actuais na moeda da empresa.
        </p>
    </section>
</template>
