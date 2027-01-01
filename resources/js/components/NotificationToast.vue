<script setup lang="ts">
import { X } from '@lucide/vue';
import { onBeforeUnmount, onMounted } from 'vue';
import type { NotificationEntry } from '@/types/notification';

defineProps<{ entry: NotificationEntry }>();
const emit = defineEmits<{ dismiss: []; open: [] }>();
let timer: number | undefined;

function pause() {
    window.clearTimeout(timer);
}

function resume(event?: Event) {
    pause();
    const panel = event?.currentTarget as HTMLElement | undefined;

    if (panel?.matches(':hover, :focus-within')) {
        return;
    }

    timer = window.setTimeout(() => emit('dismiss'), 9000);
}

onMounted(resume);
onBeforeUnmount(pause);
</script>

<template>
    <div
        data-notification-toast
        class="fixed inset-e-3 inset-bs-[calc(var(--app-bar-height)+0.75rem)] z-10 flex max-h-[min(22rem,65dvh)] w-[min(24rem,calc(100vw-1.5rem))] items-start gap-1 overflow-y-auto menu-panel p-1.5 sm:inset-e-6 lg:inset-e-8"
        @pointerenter="pause"
        @pointerleave="resume"
        @focusin="pause"
        @focusout="resume"
        @keydown.esc.stop.prevent="emit('dismiss')"
    >
        <button
            type="button"
            class="flex min-w-0 flex-1 items-start gap-3 rounded-xl p-2.5 text-left focus-ring hover:bg-[var(--ui-wash)]"
            @click="emit('open')"
        >
            <slot />
            <span class="grid min-w-0 gap-1 [overflow-wrap:anywhere]">
                <span
                    class="text-sm leading-5 font-semibold text-[var(--ui-ink)]"
                    >{{ entry.title }}</span
                >
                <span
                    class="text-[0.8125rem] leading-5 text-[var(--ui-ink-2)]"
                    >{{
                        entry.body.trim() ||
                        'Consulte os detalhes nas notificações.'
                    }}</span
                >
            </span>
        </button>
        <button
            type="button"
            class="grid size-10 shrink-0 place-items-center rounded-full text-[var(--ui-ink-2)] focus-ring hover:bg-[var(--ui-wash)] pointer-coarse:size-11"
            aria-label="Dispensar notificação"
            @click="emit('dismiss')"
        >
            <X class="size-4" aria-hidden="true" />
        </button>
    </div>
</template>
