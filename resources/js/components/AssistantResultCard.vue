<script setup lang="ts">
import { computed } from 'vue';
import {
    assistantHeadline,
    assistantLines,
    assistantTimestamp,
} from '@/lib/assistant';
import type { AssistantContext, AssistantResult } from '@/lib/assistant';
/**
 * `context` is still passed by the page, which shows it once under
 * "Detalhes técnicos" instead of repeating it on every card.
 */
const props = defineProps<{
    result: AssistantResult;
    context: AssistantContext;
}>();
const lines = computed(() => assistantLines(props.result));
const headline = computed(() => assistantHeadline(props.result));
</script>
<template>
    <article class="rounded-lg bg-[var(--ui-wash)] p-5">
        <h2 class="font-semibold text-[var(--ui-ink)]">Factos consultados</h2>
        <template v-if="headline.length > 0">
            <div class="mt-3 space-y-2">
                <p
                    v-for="(line, index) in headline"
                    :key="index"
                    class="text-base break-words whitespace-pre-wrap text-[var(--ui-ink)] [unicode-bidi:plaintext]"
                >
                    {{ line }}
                </p>
            </div>
            <p class="mt-2 text-xs text-[var(--ui-ink-3)]">
                {{ lines[1] }}
            </p>
            <details class="mt-4 text-sm">
                <summary
                    class="-my-2 cursor-pointer rounded py-2 text-[var(--ui-ink-2)] focus-ring select-none"
                >
                    Ver detalhe
                </summary>
                <ul class="mt-3 space-y-2 text-sm">
                    <li
                        v-for="(line, index) in lines"
                        :key="index"
                        class="break-words whitespace-pre-wrap [unicode-bidi:plaintext]"
                    >
                        {{ line }}
                    </li>
                </ul>
            </details>
        </template>
        <ul v-else class="mt-3 space-y-2 text-sm">
            <li
                v-for="(line, index) in lines"
                :key="index"
                class="break-words whitespace-pre-wrap [unicode-bidi:plaintext]"
            >
                {{ line }}
            </li>
        </ul>
        <p class="mt-4 text-xs break-all text-[var(--ui-ink-3)]">
            Fonte: {{ result.tool }} · {{ result.result_id }} ·
            {{ assistantTimestamp(result.read_at) }}
        </p>
    </article>
</template>
