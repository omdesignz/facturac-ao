<script setup lang="ts">
defineProps<{ verified: boolean }>();
</script>
<template>
    <svg viewBox="0 0 202 142" fill="none" aria-hidden="true" focusable="false">
        <ellipse
            cx="97"
            cy="126"
            rx="68"
            ry="5"
            class="fill-[var(--ui-wash)]"
        />
        <g stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
            <g transform="rotate(-12 94 82)">
                <rect
                    x="43"
                    y="24"
                    width="79"
                    height="90"
                    rx="8"
                    class="fill-[var(--ui-well)] stroke-[var(--ui-line-strong)]"
                />
                <path
                    d="M56 42h30M56 52h45M56 62h38M56 72h42"
                    class="stroke-[var(--ui-line-strong)]"
                    stroke-width="3"
                />
            </g>
            <g transform="rotate(6 100 61)">
                <path
                    d="M62 105V20q0-8 8-8h51l19 19v74q0 8-8 8H70q-8 0-8-8Z"
                    class="fill-[var(--surface-raised)] stroke-[var(--ui-line-strong)]"
                />
                <path
                    d="M121 12v13q0 6 6 6h13"
                    class="stroke-[var(--ui-line-strong)]"
                />
                <path
                    d="M77 31h16"
                    class="stroke-[var(--ui-ink-2)]"
                    stroke-width="4"
                />
                <path
                    d="M77 46h47M77 55h35M77 64h21"
                    class="stroke-[var(--ui-line-strong)]"
                    stroke-width="3"
                />
                <path
                    d="M75 91c15-5 24-19 18-21-6-2-22 27-9 24 6-1 16-14 15-10l-1 6c2-1 4-5 6-4 3 2 3 4 9 2"
                    class="stroke-[var(--ui-ink-2)]"
                    stroke-width="1.8"
                />
            </g>
            <path
                d="m138 64 28 10v20c0 12-10 23-28 31-18-8-28-19-28-31V74Z"
                :class="
                    verified
                        ? 'fill-[#38b89a] stroke-[#208c74]'
                        : 'fill-[#ffc55c] stroke-[#da880b]'
                "
            />
            <path
                d="m138 69 23 8v17c0 9-9 19-23 26-15-7-23-17-23-26V77Z"
                stroke="white"
                opacity=".58"
            />
            <Transition name="approved">
                <path
                    v-if="verified"
                    d="m126 93 8 8 16-18"
                    stroke="white"
                    stroke-width="4"
                />
            </Transition>
            <g v-if="!verified" stroke="#89520a">
                <path d="M131 92v-5a7 7 0 1 1 14 0v5" stroke-width="2.3" />
                <rect
                    x="127"
                    y="90"
                    width="22"
                    height="17"
                    rx="4"
                    fill="#fff6e3"
                />
                <path d="M138 97v3" stroke-width="3.5" />
            </g>
            <path
                d="M21 62h11m-5.5-5.5v11M157 25h14m-7-7v14"
                stroke="#efa62a"
                stroke-width="2.6"
            />
            <circle cx="181" cy="51" r="2" fill="#aebad3" />
            <circle cx="31" cy="101" r="2" fill="#aebad3" />
        </g>
    </svg>
</template>
<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .approved-enter-active {
        transform-origin: center;
        transform-box: fill-box;
        transition:
            transform 275ms cubic-bezier(0.16, 0.76, 0.32, 1.35),
            opacity 150ms ease-out;
    }
    .approved-enter-from {
        transform: translateY(3px) scale(0.65);
        opacity: 0;
    }
}
</style>
