<script setup lang="ts">
import { CircleCheck, Mail, PackageMinus, ShieldAlert } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import type { Component } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import type { Decision } from '@/lib/today-decisions';

const props = defineProps<{
    decisions: Decision[];
    currencyLabel: string;
    formatAmount: (minor: number) => string;
}>();

const emit = defineEmits<{
    remind: [customer: { public_id: string; name: string }];
}>();

/**
 * What needs deciding today, one verb per row. "Mais tarde" puts a row away
 * until tomorrow on this device; nothing about the document or the debt moves.
 */
const storageKey = `facturac:hoje-later:${new Date().toISOString().slice(0, 10)}`;
const later = ref<string[]>([]);

function readLater(): string[] {
    try {
        const stored: unknown = JSON.parse(
            window.localStorage.getItem(storageKey) ?? '[]',
        );

        return Array.isArray(stored)
            ? stored.filter((key): key is string => typeof key === 'string')
            : [];
    } catch {
        return [];
    }
}

function putAway(decision: Decision): void {
    later.value = [...later.value, decision.key];

    try {
        window.localStorage.setItem(storageKey, JSON.stringify(later.value));
    } catch {
        // Private windows refuse storage; the row is still put away for now.
    }
}

const visible = computed(() =>
    props.decisions.filter((decision) => !later.value.includes(decision.key)),
);

onMounted(() => {
    later.value = readLater();
});

const marks: Record<Decision['key'], Component> = {
    fiscal: ShieldAlert,
    collection: Mail,
    stock: PackageMinus,
};
</script>

<template>
    <section
        aria-labelledby="decisions-title"
        class="flex w-full min-w-0 flex-col self-start"
    >
        <div class="flex min-h-7 items-center gap-2 pb-3.5">
            <h2
                id="decisions-title"
                class="text-[0.9375rem] font-semibold tracking-[-0.02em] text-[var(--ui-ink)]"
            >
                A tratar
            </h2>
            <span
                v-if="visible.length > 0"
                class="text-[0.8125rem] text-[var(--ui-ink-3)] tabular-nums"
                >{{ visible.length }}</span
            >
        </div>

        <EmptyState
            v-if="visible.length === 0"
            :icon="CircleCheck"
            size="inline"
            :title="
                later.length
                    ? 'As tarefas adiadas voltam amanhã.'
                    : 'Sem tarefas pendentes.'
            "
        />

        <ul v-else role="list">
            <li
                v-for="decision in visible"
                :key="decision.key"
                class="flex gap-3 border-t border-[var(--ui-line)] py-4 first:border-t-0 first:pt-1 last:pb-0"
            >
                <span
                    class="mt-0.5 shrink-0"
                    :class="
                        decision.key === 'fiscal'
                            ? 'text-[var(--ui-critical)]'
                            : 'text-[var(--ui-ink-2)]'
                    "
                    aria-hidden="true"
                >
                    <component
                        :is="marks[decision.key]"
                        class="size-4"
                        :stroke-width="1.9"
                    />
                </span>
                <div class="min-w-0 flex-1">
                    <p
                        class="text-sm/5 font-medium wrap-anywhere text-[var(--ui-ink)]"
                    >
                        {{ decision.headline }}
                        <span
                            v-if="decision.amountMinor !== undefined"
                            class="numeric"
                            >{{ formatAmount(decision.amountMinor) }}
                            {{ currencyLabel }}</span
                        >
                    </p>
                    <p
                        v-if="decision.detail"
                        class="mt-1 text-[0.8125rem]/5 wrap-anywhere text-[var(--ui-ink-3)] first-letter:uppercase"
                    >
                        {{ decision.detail }}
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <AppButton
                            v-if="
                                decision.kind === 'remind' && decision.customer
                            "
                            variant="outline"
                            size="sm"
                            @click="emit('remind', decision.customer)"
                        >
                            {{ decision.action }}
                        </AppButton>
                        <AppButton
                            v-else-if="decision.href"
                            variant="outline"
                            size="sm"
                            :href="decision.href"
                        >
                            {{ decision.action }}
                        </AppButton>

                        <AppButton
                            v-if="decision.secondary.href"
                            variant="quiet"
                            size="sm"
                            class="px-2"
                            :href="decision.secondary.href"
                        >
                            {{ decision.secondary.label }}
                        </AppButton>
                        <AppButton
                            v-else
                            variant="quiet"
                            size="sm"
                            class="px-2"
                            @click="putAway(decision)"
                        >
                            {{ decision.secondary.label }}
                        </AppButton>
                    </div>
                </div>
            </li>
        </ul>
    </section>
</template>
