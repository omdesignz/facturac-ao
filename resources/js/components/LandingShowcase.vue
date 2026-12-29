<script setup lang="ts">
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/vue';
import {
    ArrowLeft,
    ArrowRight,
    Files,
    LayoutDashboard,
    Maximize2,
    ReceiptText,
    X,
} from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';

const views = [
    {
        name: 'Hoje',
        icon: LayoutDashboard,
        image: '/images/landing/today-1440.webp',
        large: '/images/landing/today-2880.webp',
        phone: '/images/landing/iphone-today.webp',
        alt: 'Hoje na Kianda Comercial, com a evolução da facturação e os valores por receber.',
        description:
            'Veja quanto facturou, o que falta receber e os pagamentos em atraso.',
    },
    {
        name: 'Documentos',
        icon: Files,
        image: '/images/landing/documents-1440.webp',
        large: '/images/landing/documents-2880.webp',
        phone: '/images/landing/documents-compact.webp',
        alt: 'Registo de facturas da Kianda Comercial com o estado da cobrança e a resposta da AGT.',
        description:
            'Encontre uma factura pelo cliente ou pelo número e veja a resposta da AGT.',
    },
    {
        name: 'Despesas',
        icon: ReceiptText,
        image: '/images/landing/expenses-1440.webp',
        large: '/images/landing/expenses-2880.webp',
        phone: '/images/landing/expenses-compact.webp',
        alt: 'Despesas da Kianda Comercial por categoria, com fornecedores e totais em kwanzas.',
        description:
            'Importe facturas recebidas na Caixa AGT. O mesmo NIF identifica o fornecedor nas compras seguintes.',
    },
] as const;
const selected = ref(0);
const enlarged = ref(false);
const view = computed(() => views[selected.value]!);

let previewTrigger: HTMLButtonElement | null = null;

function openPreview(event: MouseEvent): void {
    previewTrigger = event.currentTarget as HTMLButtonElement;
    enlarged.value = true;
}

async function closePreview(): Promise<void> {
    enlarged.value = false;
    await nextTick();
    previewTrigger?.focus({ preventScroll: true });
    previewTrigger = null;
}

function move(by: number): void {
    selected.value = (selected.value + by + views.length) % views.length;
}
</script>

<template>
    <figure id="dia" aria-label="Demonstração da aplicação">
        <div class="showcase-tools">
            <div
                class="screens"
                role="group"
                aria-label="Escolher ecrã da aplicação"
            >
                <button
                    v-for="(item, index) in views"
                    :key="item.name"
                    type="button"
                    class="focus-ring"
                    :aria-pressed="selected === index"
                    @click="selected = index"
                >
                    <component
                        :is="item.icon"
                        aria-hidden="true"
                        class="size-4 shrink-0"
                        :stroke-width="1.7"
                    />
                    {{ item.name }}
                </button>
            </div>
            <button
                type="button"
                class="enlarge focus-ring"
                aria-haspopup="dialog"
                @click="openPreview"
            >
                <Maximize2 class="size-4" aria-hidden="true" />
                <span>Ampliar</span>
            </button>
        </div>
        <button
            type="button"
            aria-haspopup="dialog"
            class="showcase-window focus-ring"
            :aria-label="'Ampliar o ecrã ' + view.name"
            @click="openPreview"
        >
            <picture :key="view.name">
                <source
                    media="(max-width: 39.99rem)"
                    :srcset="view.phone"
                    width="786"
                    height="1554"
                />
                <img
                    :src="view.image"
                    :srcset="view.image + ' 1440w, ' + view.large + ' 2880w'"
                    sizes="(max-width: 80rem) 94vw, 1220px"
                    width="1440"
                    height="900"
                    :alt="view.alt"
                    decoding="async"
                />
            </picture>
        </button>
        <figcaption>
            <span aria-live="polite">{{ view.description }}</span>
            <span>Imagens da aplicação com dados de demonstração.</span>
        </figcaption>
        <Dialog
            :open="enlarged"
            class="relative z-[80]"
            @close="closePreview"
            @keydown.left.prevent="move(-1)"
            @keydown.right.prevent="move(1)"
        >
            <div class="fixed inset-0 dialog-scrim" aria-hidden="true" />
            <div
                class="fixed inset-0 grid place-items-center overflow-y-auto p-2 sm:p-5"
            >
                <DialogPanel class="viewer dialog-panel">
                    <header
                        class="flex items-center gap-1 border-b border-[var(--ui-line)] px-3 py-1 text-[var(--ui-ink)] sm:px-5"
                    >
                        <DialogTitle
                            class="me-auto text-sm font-medium"
                            aria-live="polite"
                            >{{ view.name }}
                            <span
                                class="ms-2 text-xs text-[var(--ui-ink-3)] tabular-nums"
                                >{{ selected + 1 }} / {{ views.length }}</span
                            ></DialogTitle
                        >
                        <button
                            class="icon-button focus-ring hover:bg-[var(--ui-wash)]"
                            type="button"
                            aria-label="Ecrã anterior"
                            @click="move(-1)"
                        >
                            <ArrowLeft class="size-4" aria-hidden="true" />
                        </button>
                        <button
                            class="icon-button focus-ring hover:bg-[var(--ui-wash)]"
                            type="button"
                            aria-label="Ecrã seguinte"
                            @click="move(1)"
                        >
                            <ArrowRight class="size-4" aria-hidden="true" />
                        </button>
                        <button
                            class="icon-button focus-ring hover:bg-[var(--ui-wash)]"
                            type="button"
                            aria-label="Fechar"
                            @click="closePreview"
                        >
                            <X class="size-5" aria-hidden="true" />
                        </button>
                    </header>
                    <div
                        class="viewer-body"
                        tabindex="0"
                        role="region"
                        aria-label="Ecrã ampliado da aplicação"
                    >
                        <picture :key="view.name">
                            <source
                                media="(max-width: 39.99rem)"
                                :srcset="view.phone"
                                width="786"
                                height="1554"
                            />
                            <img
                                :src="view.large"
                                width="1440"
                                height="900"
                                :alt="view.alt"
                            />
                        </picture>
                    </div>
                </DialogPanel>
            </div>
        </Dialog>
    </figure>
</template>

<style scoped>
.showcase-tools,
.screens,
.showcase-tools button,
figcaption {
    display: flex;
    align-items: center;
}
.showcase-tools,
figcaption {
    justify-content: space-between;
    gap: 1rem;
}
.screens {
    gap: clamp(1rem, 2.5vw, 2rem);
}
.showcase-tools button {
    position: relative;
    gap: 0.55rem;
    min-block-size: 3.25rem;
    font-size: 0.875rem;
    font-weight: 500;
    color: var(--ui-ink-3);
    transition: color 0.14s;
}
.showcase-tools button[aria-pressed='true'] {
    color: var(--ui-ink);
}
.screens button[aria-pressed='true']::after {
    content: '';
    position: absolute;
    inset-inline: 0;
    inset-block-end: 0;
    block-size: 2px;
    background: currentColor;
}
.enlarge {
    margin-inline-start: auto;
}
.showcase-window {
    display: block;
    cursor: zoom-in;
    position: relative;
    inline-size: 100%;
    overflow: clip;
    margin-block-start: 1rem;
    border-radius: 0.875rem;
    box-shadow:
        0 0 0 1px var(--ui-hairline),
        0 3px 6px rgb(15 22 38/0.035),
        0 22px 65px -24px rgb(22 28 51/0.2);
    background-color: white;
    aspect-ratio: 8/5;
}
picture,
img {
    display: block;
    inline-size: 100%;
    block-size: auto;
}
figcaption {
    margin-block-start: 1.5rem;
    font-size: 0.8125rem;
    line-height: 1.55;
    color: var(--ui-ink-3);
    align-items: baseline;
}
figcaption span:first-child {
    font-size: 0.9375rem;
    color: var(--ui-ink-2);
}
figcaption span:last-child {
    flex-shrink: 0;
}
.viewer {
    display: flex;
    flex-direction: column;
    inline-size: min(100%, 100rem);
    max-block-size: calc(100dvh - 2.5rem);
    overflow: clip;
    margin-inline: auto;
}
.viewer-body {
    overflow: auto;
    overscroll-behavior: contain;
}
.viewer-body picture {
    min-inline-size: 68rem;
}
@media (hover: hover) {
    .showcase-tools button:hover {
        color: var(--ui-ink);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .showcase-window picture {
        animation: picture-in 0.18s ease-out;
    }
}
@keyframes picture-in {
    from {
        opacity: 0.65;
    }
}
@media (max-width: 57rem) {
    figcaption {
        align-items: flex-start;
        flex-direction: column;
        gap: 0.5rem;
    }
}
@media (max-width: 39.99rem) {
    .showcase-tools {
        gap: 0.375rem;
    }
    .screens {
        flex: 1;
        justify-content: space-between;
        gap: 0.25rem;
    }
    .screens svg {
        display: none;
    }
    .showcase-tools button {
        font-size: 0.8125rem;
        min-block-size: 2.75rem;
    }
    .enlarge {
        min-inline-size: 2.75rem;
        justify-content: center;
    }
    .enlarge span {
        position: absolute;
        inline-size: 1px;
        block-size: 1px;
        overflow: clip;
        clip-path: inset(50%);
    }
    .showcase-window {
        max-inline-size: 21rem;
        aspect-ratio: 393/777;
        margin-inline: auto;
        border-radius: 1rem;
        margin-block-start: 1.25rem;
    }
    .viewer {
        max-block-size: calc(100dvh - 1rem);
    }
    .viewer-body picture {
        min-inline-size: 0;
    }
}
@media (max-width: 22rem) {
    .showcase-tools button {
        font-size: 0.75rem;
    }
}
</style>
