<script setup lang="ts">
/** The same business, from a street cart to a shop and a larger premises. */
defineProps<{ level: number }>();
</script>

<template>
    <svg
        aria-hidden="true"
        focusable="false"
        viewBox="0 0 96 64"
        fill="none"
        stroke="currentColor"
        stroke-width="1.45"
        stroke-linecap="round"
        stroke-linejoin="round"
        class="plan-mark"
    >
        <path d="M5 57.5h84" opacity=".58" />
        <path d="M11 61h15m4 0h4m28 0h19" opacity=".14" />
        <g v-if="level === 0">
            <path
                d="M29 33V21m31 12V21M18 34l-5-5H8m8 7h52v13H19l-3-13Z"
                fill="var(--surface-raised)"
            />
            <path
                d="M22 39h42v6H23l-1-6Z"
                fill="var(--color-accent-400)"
                stroke="none"
            />
            <path
                d="M16 33.5h52v3H16zm47 16v8m-43-8h43"
                fill="var(--surface-raised)"
            />
            <circle
                cx="31"
                cy="50"
                r="7"
                fill="var(--surface-raised)"
                stroke-width="2"
            />
            <circle cx="31" cy="50" r="2" fill="currentColor" />
            <path d="m31 43v14m-7-7h14m-12-5 10 10m0-10-10 10" opacity=".32" />
            <path
                d="M37 33v-6h7v6m1-4h2a1.4 1.4 0 0 1-1 2.5h-2m6 1.5v-8h6v8M40 23v1m13-3v1"
            />
            <path d="M17 18 27 9h33l10 9Z" fill="var(--surface-raised)" />
            <path
                d="m17 18 10-9h6.6l-6 9h-10.6Zm21.2 0 2-9h6.6l2 9Zm21.2 0-6-9h6.6l10 9Z"
                fill="var(--color-accent-400)"
                stroke="none"
            />
            <path d="M17 18 27 9h33l10 9z" />
            <path
                v-for="i in 5"
                :key="i"
                :transform="`translate(${17 + (i - 1) * 10.6} 18)`"
                d="M0 0h10.6v1.8C10.6 6 0 6 0 1.8Z"
                :fill="
                    i % 2 ? 'var(--color-accent-400)' : 'var(--surface-raised)'
                "
            />
            <path d="M40 9V6h7v3M74 57l3-14h7l3 14m-9-10h4m-5 4h6" />
        </g>
        <g v-else>
            <g v-if="level > 1">
                <path
                    d="M43 57V7h38v50M40 4h43v4H40zm6 16h35m-39 1h41v3H42z"
                    fill="var(--surface-raised)"
                />
                <path
                    v-for="x in [49, 59, 69]"
                    :key="x"
                    :transform="`translate(${x} 11)`"
                    d="M0 8V0h6v8M0 4h6m-3-4v8"
                />
                <path d="M68 57V30h9v27M68 41h9m-4.5-11v27m-6-30h12" />
                <path d="M75 26h11v9H75z" fill="var(--color-accent-400)" />
                <path d="M77 29h7m-7 3h4" />
            </g>
            <g :transform="level > 1 ? 'translate(-7 0)' : 'translate(2 0)'">
                <path
                    d="M19 57V19h48v38M16 15h54v4H16z"
                    fill="var(--surface-raised)"
                />
                <path
                    d="M24 33h20v15H24zm27 24V33h11v24M34 33v15m17-4h11m-9 4h1m-32 3h24M21 54h24m4 1h15"
                />
                <path d="m26 40 4-4m6 8 6-7m12 2 3-3" opacity=".38" />
                <path d="M16 27h54l-4-7H20Z" fill="var(--surface-raised)" />
                <path
                    d="M16 27h8l3-7h-7Zm15.5 0h7.7l.6-7h-6.7Zm15.3 0h7.7l-1.6-7h-6.7Zm15.2 0h8l-4-7h-7Z"
                    stroke="none"
                    fill="var(--color-accent-400)"
                />
                <path
                    v-for="i in 7"
                    :key="i"
                    :transform="`translate(${16 + ((i - 1) * 54) / 7} 27)`"
                    d="M0 0h7.72v1.4C7.72 5 0 5 0 1.4Z"
                    :fill="
                        i % 2
                            ? 'var(--color-accent-400)'
                            : 'var(--surface-raised)'
                    "
                />
                <path
                    d="m16 27 4-7h46l4 7m-46 0 3-7m4.5 7 1.6-7m6.1 7 .6-7m7 7-.6-7m8.3 7-1.6-7m9.1 7-3-7"
                />
                <path d="M26 15V9h15v6m-12-3h9" v-if="level <= 1" />
            </g>
            <g :transform="level > 1 ? 'translate(6 0)' : 'translate(78 0)'">
                <path d="M-3.5 50h7l-1 7h-5ZM0 50v-9m0 4-2-2m2 0 2-3" />
                <path d="M-2 48c-6-3-1-14 2-14s8 11 2 14" />
            </g>
        </g>
    </svg>
</template>
<style scoped>
.plan-mark {
    display: block;
    flex-shrink: 0;
    color: var(--ui-ink);
}
</style>
