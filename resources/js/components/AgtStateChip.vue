<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { show as agtConnection } from '@/routes/agt/connection';

/**
 * Whether the AGT link is live, always in view. Green when verified, gold when
 * it still needs checking; either way it opens the connection page, where the
 * state is explained. A phone shows it only while the link needs checking.
 */
const agt = computed(() => usePage().props.currentWorkspace?.legal_entity?.agt);
</script>

<template>
    <Link
        v-if="agt"
        :href="agtConnection.url()"
        class="flex h-9 shrink-0 items-center justify-center gap-1.5 rounded-lg px-2.5 text-xs font-semibold text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)] pointer-coarse:h-11"
        :class="agt.verified ? 'max-[30rem]:hidden' : ''"
    >
        <span
            :class="[
                'size-2 rounded-full',
                agt.verified ? 'bg-[var(--ui-positive)]' : 'bg-accent-400',
            ]"
            aria-hidden="true"
        />
        <!-- A narrow phone sees "AGT" and only while there is something to do. -->
        <span class="hidden max-[30rem]:inline" aria-hidden="true">AGT</span>
        <span class="max-[30rem]:sr-only">{{
            agt.verified ? 'AGT ligada' : 'AGT por verificar'
        }}</span>
    </Link>
</template>
