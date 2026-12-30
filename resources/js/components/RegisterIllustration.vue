<script setup lang="ts">
import {
    BookUser,
    Box,
    CalendarDays,
    Bell,
    ReceiptText,
    Truck,
} from '@lucide/vue';
import type { Component } from 'vue';

const symbols = {
    book: BookUser,
    box: Box,
    calendar: CalendarDays,
    receipt: ReceiptText,
    truck: Truck,
    bell: Bell,
};

defineProps<{ kind?: keyof typeof symbols; icon: Component }>();
</script>

<template>
    <svg
        viewBox="0 0 96 68"
        :class="{ 'register-art': kind }"
        fill="none"
        aria-hidden="true"
        focusable="false"
        stroke-linecap="round"
        stroke-linejoin="round"
        class="empty-papers"
    >
        <g transform="rotate(-14 43 50)">
            <rect
                x="14"
                y="13"
                width="38"
                height="44"
                rx="6"
                class="paper back"
            />
            <path d="M21 22h13m-13 6h9m-9 6h17" class="ink" />
        </g>
        <g transform="rotate(13 53 50)">
            <rect
                x="44"
                y="13"
                width="38"
                height="44"
                rx="6"
                class="paper back"
            />
            <path d="M61 22h14m-7 6h7m-12 6h12" class="ink" />
        </g>
        <rect x="26" y="6" width="44" height="54" rx="7" class="paper front" />
        <component
            :is="kind ? symbols[kind] : icon"
            x="37"
            y="18"
            :size="22"
            :stroke-width="1.6"
        />
        <path
            d="M39 48h18"
            stroke="currentColor"
            stroke-opacity=".35"
            stroke-width="2"
        />
    </svg>
</template>

<style scoped>
.empty-papers {
    overflow: visible;
}
.paper {
    fill: var(--ui-pop);
    stroke: var(--ui-line-strong);
}
.back {
    fill: color-mix(in srgb, currentColor 3%, var(--ui-pop));
    stroke: color-mix(in srgb, currentColor 10%, var(--ui-hairline));
}
.ink {
    stroke: color-mix(in srgb, currentColor 12%, var(--ui-line-strong));
    stroke-width: 1.5;
}
.front {
    stroke: color-mix(in srgb, currentColor 16%, var(--ui-line-strong));
    filter: drop-shadow(0 2px 3px rgb(23 46 79 / 0.08));
}
</style>
