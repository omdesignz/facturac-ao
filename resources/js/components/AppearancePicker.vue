<script setup lang="ts">
import { Check, Monitor, Moon, Sun } from '@lucide/vue';
import { useAppearance } from '@/lib/appearance';

const { appearance, changeAppearance } = useAppearance();
const options = [
    { value: 'light', label: 'Claro', icon: Sun, panels: [false] },
    { value: 'dark', label: 'Escuro', icon: Moon, panels: [true] },
    { value: 'system', label: 'Sistema', icon: Monitor, panels: [false, true] },
] as const;
</script>

<template>
    <div
        role="group"
        aria-label="Aparência"
        class="grid max-w-3xl grid-cols-3 gap-2 sm:gap-4"
    >
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            :aria-pressed="appearance === option.value"
            :class="[
                'group flex min-w-0 flex-col gap-2 rounded-xl border p-1.5 text-[0.8125rem] font-medium focus-ring transition-colors sm:gap-3 sm:p-2 sm:text-sm',
                appearance === option.value
                    ? 'border-amber-500 bg-[var(--ui-select)] text-[var(--ui-ink)] ring-1 ring-amber-500/25'
                    : 'border-[var(--ui-hairline)] text-[var(--ui-ink-2)] hover:border-[var(--ui-line-strong)] hover:bg-[var(--ui-wash)]',
            ]"
            @click="changeAppearance(option.value)"
        >
            <svg
                aria-hidden="true"
                viewBox="0 0 208 90"
                class="w-full overflow-hidden rounded-md ring-1 ring-black/5 dark:ring-white/10"
            >
                <svg
                    v-for="(dark, index) in option.panels"
                    :key="index"
                    :x="104 * index"
                    :width="208 / option.panels.length"
                    height="90"
                    :viewBox="
                        [104 * index, 0, 208 / option.panels.length, 90].join(
                            ' ',
                        )
                    "
                    :style="{
                        '--paper': dark ? '#16171a' : '#fff',
                        '--line': dark ? '#303136' : '#e7e8eb',
                        '--text': dark ? '#ededef' : '#2c2e34',
                        '--rail': dark ? '#111113' : '#f8f8f9',
                    }"
                >
                    <path d="M0 0H208V90H0Z" fill="var(--paper)" />
                    <rect width="43" height="90" fill="var(--rail)" />
                    <path
                        d="M43 0v90M43 14H208"
                        fill="none"
                        stroke="var(--line)"
                    />
                    <g fill="var(--text)">
                        <rect x="7" y="7" width="22" height="4" rx="2" />
                        <rect x="52" y="21" width="39" height="5" rx="2.5" />
                        <rect x="176" y="20" width="24" height="7" rx="2" />
                        <path
                            d="M55 6h27M166 6h15"
                            stroke="var(--line)"
                            stroke-width="3"
                            stroke-linecap="round"
                        />
                    </g>
                    <rect
                        x="4"
                        y="18"
                        width="35"
                        height="9"
                        rx="2.5"
                        fill="#ffb222"
                        opacity=".36"
                    />
                    <g
                        v-for="row in 6"
                        :key="row"
                        :transform="'translate(8 ' + (row * 10 + 12) + ')'"
                        fill="var(--text)"
                        :opacity="row === 1 ? 1 : 0.45"
                    >
                        <circle r="1.7" cx="1" cy=".5" />
                        <rect
                            x="6"
                            y="-.7"
                            :width="row % 2 ? 18 : 22"
                            height="2.4"
                            rx="1.2"
                        />
                    </g>
                    <g fill="none" stroke="var(--line)">
                        <rect x="52" y="33" width="45" height="15" rx="3" />
                        <rect x="103" y="33" width="46" height="15" rx="3" />
                        <rect x="155" y="33" width="45" height="15" rx="3" />
                        <rect x="52" y="55" width="95" height="38" rx="4" />
                        <rect x="154" y="55" width="46" height="38" rx="4" />
                    </g>
                    <path
                        d="M60 40h18m33 0h19m33 0h17"
                        stroke="var(--text)"
                        stroke-width="3"
                        stroke-linecap="round"
                        opacity=".65"
                    />
                    <path
                        d="M59 82q9-15 17-11t16 5 15-9 12 3 21-8"
                        fill="none"
                        stroke="var(--text)"
                        stroke-linecap="round"
                        stroke-width="2.2"
                    />
                    <g aria-hidden="true">
                        <rect
                            x="160"
                            y="62"
                            width="17"
                            height="3.5"
                            rx=".8"
                            fill="var(--text)"
                        />
                        <rect
                            x="178"
                            y="62"
                            width="8"
                            height="3.5"
                            rx=".5"
                            fill="#ffb222"
                        />
                        <rect
                            x="187"
                            y="62"
                            width="3.5"
                            height="3.5"
                            rx=".5"
                            fill="#ed6453"
                        />
                        <rect
                            x="191.5"
                            y="62"
                            width="3"
                            height="3.5"
                            rx=".5"
                            fill="var(--line)"
                        />
                        <path
                            d="M161 72h15m14 0h3m-32 6h12m17 0h3m-32 6h17m12 0h3"
                            stroke="var(--text)"
                            stroke-width="2.25"
                            opacity=".58"
                            stroke-linecap="round"
                        />
                    </g>
                </svg>
            </svg>
            <span
                class="flex w-full min-w-0 items-center justify-center gap-1.5 pb-0.5 sm:justify-start sm:gap-2 sm:px-2"
            >
                <component
                    :is="option.icon"
                    class="hidden size-4 sm:block"
                    aria-hidden="true"
                />
                {{ option.label }}
                <span
                    v-if="appearance === option.value"
                    class="ms-auto hidden size-4 place-items-center rounded-full bg-[var(--ui-ink)] text-[var(--surface-raised)] sm:grid"
                    ><Check
                        class="size-3"
                        :stroke-width="2.6"
                        aria-hidden="true"
                /></span>
            </span>
        </button>
    </div>
</template>
