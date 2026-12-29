<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, ArrowUpRight, Moon, Sun } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import ConnectionNotice from '@/components/ConnectionNotice.vue';
import CookieConsent from '@/components/CookieConsent.vue';
import {
    applyAppearance,
    getStoredAppearance,
    storeAppearance,
} from '@/lib/appearance';

defineProps<{
    eyebrow?: string;
    title: string;
    description?: string;
}>();

const page = usePage();

/** Reachable before sign-up, so the terms can be read before agreeing to them. */
const legalLinks = computed(() => page.props.legal.links);

const year = new Date().getFullYear();

const isDark = ref(false);
const showDashboard = ref(false);

function refreshThemeState(): void {
    isDark.value = document.documentElement.classList.contains('dark');
}

function toggleAppearance(): void {
    const appearance = isDark.value ? 'light' : 'dark';

    storeAppearance(appearance);
    applyAppearance(appearance);
    refreshThemeState();
}

onMounted(() => {
    applyAppearance(getStoredAppearance());
    refreshThemeState();

    // Opening the on-screen keyboard on arrival would hide the rest of the form.
    if (window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
        document
            .getElementById('conteudo')
            ?.querySelector<HTMLInputElement>('[data-auth-autofocus]')
            ?.focus();
    }
});
</script>

<template>
    <div class="access-page">
        <ConnectionNotice />
        <a
            href="#conteudo"
            class="sr-only focus-ring focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-[100] focus:rounded-lg focus:bg-[var(--surface-raised)] focus:px-4 focus:py-2 focus:text-sm focus:font-semibold"
            >Saltar para o conteúdo</a
        >
        <div class="access-wrap">
            <header class="flex items-center justify-between gap-5">
                <Link
                    href="/"
                    class="inline-flex min-h-11 items-center rounded focus-ring"
                    aria-label="facturac.ao, página inicial"
                >
                    <BrandWordmark class="w-32" />
                </Link>
                <button
                    type="button"
                    class="grid size-11 place-items-center rounded-full text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]"
                    :aria-label="
                        isDark ? 'Usar tema claro' : 'Usar tema escuro'
                    "
                    @click="toggleAppearance"
                >
                    <Sun
                        class="hidden size-[1.125rem] dark:block"
                        aria-hidden="true"
                    />
                    <Moon
                        class="size-[1.125rem] dark:hidden"
                        aria-hidden="true"
                    />
                </button>
            </header>
            <div class="access-body">
                <main
                    id="conteudo"
                    tabindex="-1"
                    class="access-main focus:outline-hidden"
                >
                    <p
                        v-if="eyebrow"
                        class="mb-2 text-sm text-[var(--ui-ink-2)]"
                    >
                        {{ eyebrow }}
                    </p>
                    <h1>{{ title }}</h1>
                    <p
                        v-if="description"
                        class="mt-2 text-[0.9375rem]/6 [overflow-wrap:anywhere] text-[var(--ui-ink-2)]"
                    >
                        {{ description }}
                    </p>
                    <div class="mt-7"><slot /></div>
                    <div
                        v-if="$slots.footer"
                        class="mt-6 text-center text-sm/5 text-[var(--ui-ink-2)]"
                    >
                        <slot name="footer" />
                    </div>
                </main>

                <aside class="access-scene" aria-label="Conheça a facturac.ao">
                    <div id="access-example" class="grid w-full items-center">
                        <div v-if="!showDashboard" class="cafe">
                            <img
                                class="dark:hidden"
                                width="1440"
                                height="960"
                                alt=""
                                loading="lazy"
                                decoding="async"
                                src="/images/auth/baia-768.webp"
                                srcset="
                                    /images/auth/baia-768.webp   768w,
                                    /images/auth/baia-1440.webp 1440w
                                "
                                sizes="(min-width: 84rem) 640px, 48vw"
                            />
                            <img
                                class="hidden dark:block"
                                width="1440"
                                height="960"
                                alt=""
                                loading="lazy"
                                decoding="async"
                                src="/images/auth/baia-noite-768.webp"
                                srcset="
                                    /images/auth/baia-noite-768.webp   768w,
                                    /images/auth/baia-noite-1440.webp 1440w
                                "
                                sizes="(min-width: 84rem) 640px, 48vw"
                            />
                        </div>
                        <figure v-show="showDashboard" class="example">
                            <img
                                src="/images/auth/today-light-1200.webp"
                                srcset="
                                    /images/auth/today-light-1200.webp 1200w,
                                    /images/auth/today-light-2400.webp 2400w
                                "
                                sizes="(min-width: 84rem) 640px, 48vw"
                                width="2400"
                                height="1500"
                                alt="Painel Hoje com a facturação, os pagamentos por receber e os documentos de venda."
                                class="dark:hidden"
                                loading="lazy"
                                decoding="async"
                            />
                            <img
                                src="/images/auth/today-dark-1200.webp"
                                srcset="
                                    /images/auth/today-dark-1200.webp 1200w,
                                    /images/auth/today-dark-2400.webp 2400w
                                "
                                sizes="(min-width: 84rem) 640px, 48vw"
                                width="2400"
                                height="1500"
                                alt="Painel Hoje com a facturação, os pagamentos por receber e os documentos de venda."
                                class="hidden dark:block"
                                loading="lazy"
                                decoding="async"
                            />
                            <figcaption class="sr-only">
                                Empresa de demonstração. Os valores são
                                fictícios.
                            </figcaption>
                        </figure>
                    </div>
                    <button
                        type="button"
                        class="example-switch focus-ring"
                        aria-controls="access-example"
                        :aria-expanded="showDashboard"
                        @click="showDashboard = !showDashboard"
                    >
                        <ArrowLeft
                            v-if="showDashboard"
                            aria-hidden="true"
                            class="size-4"
                        />
                        {{
                            showDashboard
                                ? 'Voltar à ilustração'
                                : 'Ver o painel de exemplo'
                        }}
                        <ArrowUpRight
                            v-if="!showDashboard"
                            aria-hidden="true"
                            class="size-4"
                        />
                    </button>
                </aside>
            </div>
            <footer>
                <nav aria-label="Documentos legais">
                    <span>© {{ year }} VAP Soluções</span>
                    <Link
                        v-for="link in legalLinks"
                        :key="link.slug"
                        :href="`/${link.slug}`"
                        class="rounded focus-ring hover:text-[var(--ui-ink)] hover:underline"
                        >{{ link.label }}</Link
                    >
                </nav>
            </footer>
        </div>
        <CookieConsent inline />
    </div>
</template>
<style scoped>
.access-page {
    display: flex;
    flex-direction: column;
    min-block-size: 100svh;
    background: var(--surface-page);
    color: var(--ui-ink);
}
.access-wrap {
    display: grid;
    grid-template-rows: auto 1fr auto;
    flex: 1;
    inline-size: min(100%, 80rem);
    padding: clamp(1rem, 3vw, 2rem) clamp(1.25rem, 5vw, 4rem) 1.5rem;
    margin-inline: auto;
}
.access-body {
    display: grid;
    align-items: center;
    padding-block: clamp(2rem, 5svh, 4rem);
}
.access-main {
    min-inline-size: 0;
    inline-size: min(100%, 25.5rem);
    margin-inline: auto;
    overflow-wrap: anywhere;
}
.access-main h1 {
    font-size: clamp(1.75rem, 2.4vw, 2.125rem);
    font-weight: 650;
    line-height: 1.16;
    letter-spacing: -0.04em;
    text-wrap: balance;
}
.access-main :deep(.field-label) {
    font-size: 0.875rem;
    font-weight: 550;
    color: var(--ui-ink);
}
.access-main :deep(.form-input) {
    min-block-size: 2.875rem;
    border-radius: 0.625rem;
    padding-inline-start: 0.875rem;
    font-size: 1rem;
}
.access-main :deep(button[type='submit']),
.access-main :deep(.access-provider) {
    block-size: auto;
    min-block-size: 2.875rem;
    border-radius: 0.625rem;
    line-height: 1.375rem;
    padding-block: 0.625rem;
    white-space: normal;
}
.access-main :deep(a) {
    text-underline-offset: 0.2em;
}
.access-scene {
    display: none;
}
footer nav {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.375rem 1.25rem;
    color: var(--ui-ink-3);
    font-size: 0.75rem;
    line-height: 1.5rem;
}
@media (min-width: 62rem) {
    .access-body {
        grid-template-columns: minmax(22rem, 25.5rem) minmax(0, 1fr);
        column-gap: clamp(3rem, 7vw, 7.5rem);
    }
    .access-scene {
        display: grid;
        justify-items: center;
        align-content: center;
        min-inline-size: 0;
    }
    #access-example {
        aspect-ratio: 3/2;
    }
    .access-scene img {
        inline-size: 100%;
        block-size: auto;
    }
    .example {
        overflow: clip;
        border-radius: 0.75rem;
        box-shadow: var(--ui-card-shadow);
    }
    .cafe {
        mix-blend-mode: multiply;
    }
    :global(.dark .access-scene .cafe) {
        mix-blend-mode: lighten;
    }
    .example-switch {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.375rem;
        margin-block-start: 1rem;
        padding-inline: 0.75rem;
        min-block-size: 2.75rem;
        border-radius: 0.5rem;
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--ui-ink-2);
    }
    .example-switch:hover {
        background: var(--ui-wash);
        color: var(--ui-ink);
    }
}
@media (max-width: 61.999rem) {
    .access-wrap {
        max-inline-size: 32rem;
    }
    .access-body {
        padding-block: 2rem 3rem;
    }
    footer nav {
        justify-content: center;
        gap: 0.25rem 1rem;
    }
    footer nav span {
        inline-size: 100%;
        text-align: center;
        order: 1;
    }
}
@media (prefers-reduced-motion: no-preference) {
    .access-scene :is(.example, .cafe) {
        animation: reveal 0.2s ease-out both;
    }
}
@keyframes reveal {
    from {
        opacity: 0;
        transform: translateY(0.25rem);
    }
}
</style>
