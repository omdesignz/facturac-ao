<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Files, ArrowUpRight } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import { chartShare } from '@/lib/chart-axis';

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
        note: 'Não há valor por cobrar nestes documentos.',
    },
    {
        key: 'current',
        label: 'Por vencer',
        note: 'Ainda dentro do prazo de pagamento.',
    },
    {
        key: 'overdue',
        label: 'Em atraso',
        note: 'O prazo de pagamento já terminou.',
    },
    { key: 'drafts', label: 'Rascunhos', note: 'Guardados, ainda por emitir.' },
] as const;
type Status = (typeof statuses)[number]['key'];

const groups = computed(() =>
    statuses.map((status) => ({
        ...status,
        count: props.summary[status.key],
        share: chartShare(props.summary[status.key], props.summary.total),
    })),
);
const segments = computed(() => groups.value.filter(({ count }) => count > 0));
const hovered = ref<Status | null>(null);
const pinned = ref<Status | null>(null);
const active = computed(() =>
    groups.value.find((group) => group.key === (hovered.value ?? pinned.value)),
);

function preview(key: Status, event: PointerEvent): void {
    if (event.pointerType !== 'touch') {
        hovered.value = key;
    }
}

function toggle(key: Status): void {
    hovered.value = null;
    pinned.value = pinned.value === key ? null : key;
}

function reset(): void {
    hovered.value = null;
    pinned.value = null;
}
</script>

<template>
    <section class="balance" :aria-labelledby="id" @keydown.esc="reset">
        <h2 :id="id">
            <Link :href="href" class="focus-ring">
                Documentos de venda de {{ period }}
                <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
            </Link>
        </h2>
        <div class="balance-total">
            <span class="wrap-anywhere">{{ number(summary.total) }}</span>
            <span>{{ summary.total === 1 ? 'documento' : 'documentos' }}</span>
        </div>
        <div class="balance-track" aria-hidden="true">
            <span
                v-for="group in segments"
                :key="group.key"
                :data-balance="group.key"
                :style="{ flexGrow: group.count }"
                :class="{ faded: active && group.key !== active.key }"
            />
        </div>
        <ul role="list">
            <li v-for="group in groups" :key="group.key">
                <button
                    type="button"
                    class="balance-line focus-ring"
                    :class="{ highlighted: active?.key === group.key }"
                    :aria-pressed="pinned === group.key"
                    :aria-label="
                        [group.label, number(group.count), group.share].join(
                            ', ',
                        )
                    "
                    :aria-describedby="id + '-' + group.key"
                    @pointerenter="preview(group.key, $event)"
                    @pointerleave="hovered = null"
                    @click="toggle(group.key)"
                >
                    <span class="balance-label">
                        <span :data-balance="group.key" aria-hidden="true" />
                        {{ group.label }}
                    </span>
                    <span class="balance-count">{{ number(group.count) }}</span>
                    <span class="balance-share">{{ group.share }}</span>
                </button>
                <span :id="id + '-' + group.key" hidden>{{ group.note }}</span>
            </li>
        </ul>
        <EmptyState
            v-if="!summary.total"
            :icon="Files"
            size="inline"
            title="Ainda não há documentos de venda neste mês."
        />
        <p v-else>
            <template v-if="active">{{ active.note }}</template>
            <template v-else
                >{{ number(summary.issued) }}
                {{ summary.issued === 1 ? 'emitido' : 'emitidos' }} e
                {{ number(summary.drafts) }}
                {{ summary.drafts === 1 ? 'rascunho' : 'rascunhos' }}.</template
            >
        </p>
    </section>
</template>

<style scoped>
.balance {
    container-type: inline-size;
    min-inline-size: 0;
    font-variant-numeric: tabular-nums;
}
h2 a {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    min-block-size: 2rem;
    line-height: 1.4;
    font-size: 0.9375rem;
    font-weight: 600;
    letter-spacing: -0.02em;
    border-radius: 0.3rem;
}
h2 svg {
    color: var(--ui-ink-3);
}
.balance-total {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem 0.5rem;
    align-items: baseline;
    margin-block-start: 0.5rem;
    font-size: 0.875rem;
    color: var(--ui-ink-3);
}
.balance-total span:first-child {
    color: var(--ui-ink);
    font-size: 1.75rem;
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.04em;
}
.balance-track {
    display: flex;
    gap: 2px;
    block-size: 0.625rem;
    margin-block: 1.25rem 1rem;
    border-radius: 0.1875rem;
    overflow: clip;
}
.balance-track:empty {
    background: var(--ui-well);
}
.balance-track span {
    flex-basis: 0;
    min-inline-size: 1px;
    transition: opacity 140ms;
}
.faded {
    opacity: 0.28;
}
li + li {
    border-block-start: 1px solid var(--ui-line);
}
.balance-line {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto 4.25rem;
    gap: 0.625rem;
    align-items: center;
    inline-size: calc(100% + 0.75rem);
    margin-inline: -0.375rem;
    padding: 0.5rem 0.375rem;
    line-height: 1.5;
    min-block-size: 2.5rem;
    border-radius: 0.375rem;
    font-size: 0.84375rem;
    text-align: end;
    overflow-wrap: anywhere;
}
.balance-line.highlighted {
    background: var(--ui-head);
}
.balance-label {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    text-align: start;
    color: var(--ui-ink-2);
}
.balance-label span {
    display: block;
    flex: none;
    inline-size: 0.5rem;
    block-size: 0.5rem;
    border-radius: 0.125rem;
}
.balance-count {
    font-weight: 500;
}
.balance-share {
    color: var(--ui-ink-3);
}
p {
    color: var(--ui-ink-3);
    font-size: 0.78125rem;
    line-height: 1.45;
    margin-block-start: 0.75rem;
    overflow-wrap: anywhere;
}
@container (inline-size < 16rem) {
    .balance-line {
        grid-template-columns: minmax(0, 1fr) 4.25rem;
        gap: 0.125rem 0.375rem;
    }
    .balance-label {
        grid-column: span 2;
    }
    .balance-count {
        text-align: start;
        padding-inline-start: 1.125rem;
    }
}
@media (pointer: coarse) {
    .balance-line {
        min-block-size: 2.75rem;
    }
}
@media (hover: hover) {
    h2 a:hover {
        text-decoration: underline;
        text-underline-offset: 0.2rem;
    }
}
</style>
