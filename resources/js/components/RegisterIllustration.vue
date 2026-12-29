<script setup lang="ts">
defineProps<{
    kind: 'receipt' | 'book' | 'box' | 'calendar' | 'truck' | 'bell';
}>();
</script>
<template>
    <svg
        class="register-art"
        viewBox="0 0 180 120"
        fill="none"
        aria-hidden="true"
        focusable="false"
        stroke-linecap="round"
        stroke-linejoin="round"
        stroke-width="1.5"
    >
        <ellipse
            cx="92"
            cy="104"
            rx="60"
            ry="5"
            class="fill-[var(--ui-wash)]"
        />
        <path
            d="M25 67C4 27 60 14 82 31s23 42 57 42c27 0 29-34 10-39"
            stroke-dasharray="2 6"
            class="stroke-[var(--ui-line-strong)]"
        />
        <path
            d="M36 29v10m-5-5h10M146 17v12m-6-6h12"
            stroke="#f8a215"
            stroke-width="2.5"
        />
        <circle cx="158" cy="58" r="2" fill="#abb7d9" />
        <circle cx="17" cy="77" r="2.5" fill="#abb7d9" />
        <g v-if="kind === 'book'" transform="rotate(-8 92 62)">
            <path d="M66 28h59q7 0 7 7v57q0 8-8 8H66Z" class="amber" />
            <rect x="58" y="20" width="68" height="77" rx="7" class="paper" />
            <path d="M116 36h12v10h-12ZM116 53h12v10h-12Z" class="amber" />
            <path
                d="M53 39h10M53 55h10M53 71h10"
                class="ink"
                stroke-width="3"
            />
            <circle cx="90" cy="42" r="8" class="amber" />
            <path d="M74 65q2-13 16-13t16 13Z" class="gold" />
            <path d="M76 76h28m-28 8h19" class="line" stroke-width="3" />
        </g>
        <g v-else-if="kind === 'truck'">
            <path
                d="M39 82H25m11-10H15m31-10H32"
                class="line"
                stroke-width="2.5"
            />
            <path d="M107 48h23q5 0 8 5l11 18v19h-42Z" class="amber" />
            <path d="M116 54h14l10 16h-24Z" class="paper" />
            <rect x="48" y="31" width="59" height="55" rx="5" class="paper" />
            <path d="M44 84h106v8H44z" class="ink" />
            <path d="m66 50 12-6 12 6v14l-12 6-12-6z" class="gold" />
            <path d="m66 50 12 6 12-6m-12 6v14m-6-23 12 6" stroke="#d8890b" />
            <g v-for="x in [66, 130]" :key="x">
                <circle
                    :cx="x"
                    cy="93"
                    r="11"
                    class="fill-[var(--ui-ink-2)] stroke-[var(--surface-page)]"
                    stroke-width="2.5"
                />
                <circle
                    :cx="x"
                    cy="93"
                    r="4"
                    class="fill-[var(--surface-page)]"
                />
            </g>
        </g>
        <g v-else-if="kind === 'calendar'" transform="rotate(-6 92 61)">
            <rect x="49" y="27" width="84" height="68" rx="8" class="paper" />
            <path
                d="M49 46v-11a8 8 0 0 1 8-8h68a8 8 0 0 1 8 8v11Z"
                class="amber"
            />
            <path d="M69 20v14m43-14v14" stroke-width="4" class="ink" />
            <g
                v-for="y in [57, 70, 83]"
                :key="y"
                class="fill-[var(--ui-line-strong)]"
            >
                <rect
                    v-for="x in [66, 82, 98, 114]"
                    :key="x"
                    :x="x - 4"
                    :y="y - 3"
                    width="9"
                    height="7"
                    rx="2"
                />
            </g>
            <rect x="75" y="64" width="14" height="13" rx="4" class="gold" />
        </g>
        <g v-else-if="kind === 'bell'">
            <g transform="rotate(10 91 61)">
                <circle cx="91" cy="23" r="6" class="paper" />
                <circle cx="91" cy="85" r="11" class="gold" />
                <path
                    d="M56 77q11-10 11-27a24 24 0 0 1 48 0q0 17 11 27z"
                    class="gold"
                />
                <path d="M77 52q0-12 11-16" stroke="white" stroke-width="3" />
                <rect
                    x="52"
                    y="74"
                    width="78"
                    height="11"
                    rx="5.5"
                    class="amber"
                />
            </g>
            <path
                d="M43 69q-6-13 1-27m7 19q-2-8 2-15m83-5q6 8 6 18"
                class="line"
                stroke-width="2.5"
            />
        </g>
        <g v-else-if="kind === 'box'">
            <path d="m48 41 41-18 43 18v43l-42 19-42-19Z" class="gold" />
            <path d="M48 41 90 60l42-19-43-18Z" class="paper" />
            <path d="M90 60v43l42-19V41Z" class="amber" />
            <path d="m63 34 42 19v16l6-6 5 1V48L74 30Z" class="paper" />
            <path
                d="m58 66 8 4m-8 4 17 8"
                stroke="#ba7918"
                stroke-width="2.5"
            />
        </g>
        <g v-else>
            <rect
                x="51"
                y="25"
                width="62"
                height="71"
                rx="7"
                transform="rotate(-15 82 60)"
                class="gold"
            />
            <g transform="rotate(6 96 62)">
                <path
                    d="M66 96V24q0-6 6-6h47q6 0 6 6v72l-7-6-7 6-8-6-7 6-8-6-7 6-7-6Z"
                    class="paper"
                />
                <path d="M79 35h13m-13 43h8" class="ink" stroke-width="3" />
                <path
                    d="M79 48h32m-32 9h16m10 0h6M79 66h32"
                    class="line"
                    stroke-width="3"
                />
            </g>
        </g>
        <g v-if="kind !== 'truck'">
            <circle
                cx="123"
                cy="85"
                r="16"
                fill="#16a481"
                class="stroke-[var(--surface-page)]"
                stroke-width="3"
            />
            <path
                v-if="kind === 'bell' || kind === 'receipt'"
                d="m117 85 4 4 8-8"
                stroke="white"
                stroke-width="3"
            />
            <path
                v-else-if="kind === 'calendar'"
                d="M116 85a7 7 0 0 1 12-4l2 2m0-4v4h-4m4 2a7 7 0 0 1-12 4l-2-2m4 0h-4v4"
                stroke="white"
                stroke-width="2"
            />
            <path
                v-else
                d="M123 79v12m-6-6h12"
                stroke="white"
                stroke-width="2.8"
            />
        </g>
    </svg>
</template>
<style scoped>
.paper {
    fill: var(--surface-raised);
    stroke: var(--ui-line-strong);
}
.line {
    stroke: var(--ui-line-strong);
}
.ink {
    stroke: var(--ui-ink-2);
}
.gold {
    fill: #ffe0a2;
    stroke: #e79b1a;
}
.amber {
    fill: #ffbf4f;
    stroke: #cf8208;
}
:global(.dark .register-art .gold) {
    fill: #935e19;
    stroke: #f6ab28;
}
:global(.dark .register-art .amber) {
    fill: #714716;
    stroke: #eeb459;
}
</style>
