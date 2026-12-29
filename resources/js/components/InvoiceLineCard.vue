<script setup lang="ts">
import { ChevronDown, Trash2 } from '@lucide/vue';
import { computed, nextTick } from 'vue';

export interface InvoiceLineSummary {
    title: string;
    quantity: string;
    unitPrice: string;
    discount: string | null;
    treatment: string;
    total: string;
}

const props = defineProps<{
    lineKey: string;
    position: number;
    summary: InvoiceLineSummary | null;
    removable: boolean;
}>();
const folded = defineModel<boolean>('folded');
defineEmits<{ remove: [] }>();
const collapsed = computed(() => Boolean(folded.value && props.summary));

async function toggle(event: MouseEvent): Promise<void> {
    const header = event.currentTarget as HTMLButtonElement;
    folded.value = !collapsed.value;
    await nextTick();

    if (
        !collapsed.value &&
        header.getBoundingClientRect().top > window.innerHeight / 2
    ) {
        header.scrollIntoView({ block: 'start' });
    }
}
</script>

<template>
    <article
        :class="['min-w-0 px-4 sm:px-5', collapsed ? 'py-1.5' : 'pt-2 pb-5']"
    >
        <div class="flex items-center justify-between gap-2">
            <button
                v-if="summary"
                :id="'line-toggle-' + lineKey"
                type="button"
                :aria-expanded="!collapsed"
                :aria-controls="'line-fields-' + lineKey"
                class="flex min-h-11 min-w-0 flex-1 scroll-mt-32 items-center gap-2.5 rounded-lg text-start focus-ring"
                @click="toggle"
            >
                <template v-if="collapsed">
                    <span
                        class="my-3 grid size-7 shrink-0 place-items-center self-start rounded-lg bg-[var(--ui-well)] text-xs font-semibold text-[var(--ui-ink-2)]"
                    >
                        <span class="sr-only">Editar linha </span>{{ position }}
                    </span>
                    <span class="flex min-w-0 flex-1 flex-col gap-1 py-3">
                        <span
                            class="grid grid-cols-[minmax(0,1fr)_fit-content(48%)] items-baseline gap-x-2"
                        >
                            <span
                                class="line-clamp-2 min-w-0 text-sm/5 font-semibold wrap-anywhere"
                                >{{ summary.title }}</span
                            >
                            <span
                                class="text-end numeric text-sm/5 font-semibold wrap-anywhere"
                                >{{ summary.total }}</span
                            >
                        </span>
                        <span
                            class="flex flex-wrap items-baseline gap-x-1.5 gap-y-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                        >
                            <span class="numeric wrap-anywhere"
                                >{{ summary.quantity }} ×
                                {{ summary.unitPrice }}</span
                            >
                            <span v-if="summary.discount" class="numeric"
                                >−{{ summary.discount }}%</span
                            >
                            <span
                                class="text-xs font-medium text-[var(--ui-ink-3)]"
                                ><span aria-hidden="true" class="me-1.5">·</span
                                >{{ summary.treatment }}</span
                            >
                        </span>
                    </span>
                </template>
                <template v-else>
                    <span class="flex-1 text-sm font-semibold"
                        >Linha {{ position }}</span
                    >
                    <span
                        class="text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                        >Recolher</span
                    >
                </template>
                <ChevronDown
                    :class="[
                        'size-4 shrink-0 text-[var(--ui-ink-3)] motion-safe:transition-transform',
                        !collapsed && 'rotate-180',
                    ]"
                    aria-hidden="true"
                />
            </button>
            <p v-else class="flex min-h-11 items-center text-sm font-semibold">
                Linha {{ position }}
            </p>
            <button
                v-if="removable && !collapsed"
                :id="'mobile-remove-line-' + lineKey"
                type="button"
                class="icon-button text-[var(--ui-ink-3)] focus-ring transition hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)]"
                @click="$emit('remove')"
            >
                <span class="sr-only">Remover linha {{ position }}</span>
                <Trash2 class="size-4" aria-hidden="true" />
            </button>
        </div>
        <div
            :id="'line-fields-' + lineKey"
            v-show="!collapsed"
            class="mt-2 space-y-4"
        >
            <slot />
        </div>
    </article>
</template>
