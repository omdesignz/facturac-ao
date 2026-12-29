<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { CircleCheck, CircleDashed } from '@lucide/vue';
import { computed } from 'vue';
import { show as agtConnection } from '@/routes/agt/connection';

const agt = computed(() => usePage().props.currentWorkspace?.legal_entity?.agt);
const status = computed(() =>
    agt.value?.verified ? 'AGT ligada' : 'AGT por verificar',
);
</script>

<template>
    <Link
        v-if="agt"
        :href="agtConnection.url()"
        :aria-label="status"
        :title="status"
        class="flex h-9 shrink-0 items-center justify-center gap-1.5 rounded-lg px-2 text-xs font-medium text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)] pointer-coarse:h-11"
    >
        <component
            :is="agt.verified ? CircleCheck : CircleDashed"
            aria-hidden="true"
            class="size-4"
            :class="
                agt.verified
                    ? 'text-[var(--ui-positive)]'
                    : 'text-[var(--ui-warning)]'
            "
        />
        <span class="hidden min-[30rem]:inline">{{ status }}</span>
        <span class="min-[30rem]:hidden">AGT</span>
    </Link>
</template>
