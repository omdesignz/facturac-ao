<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowUpRight,
    Check,
    Download,
    Maximize2,
    RotateCcw,
    Share2,
    ImageOff,
} from '@lucide/vue';
import {
    computed,
    onMounted,
    onBeforeUnmount,
    ref,
    shallowRef,
    watch,
} from 'vue';
import AppButton from '@/components/AppButton.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import CopyButton from '@/components/CopyButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import {
    asFile,
    formats,
    loadArtwork,
    paintArtwork,
    publicLink,
    featured,
    features,
} from '@/lib/share-artwork';
import type { Artwork } from '@/lib/share-artwork';
import { dashboard, home } from '@/routes';

const props = defineProps<{ payments: { name: string; url: string }[] }>();
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
const backTo = computed(() => (signedIn.value ? dashboard.url() : home.url()));
const groups = ['Destaques', 'Funcionalidades'] as const;
const group = ref<(typeof groups)[number]>('Destaques');
const templates = computed<readonly Artwork[]>(() =>
    group.value === 'Destaques'
        ? featured.filter(
              (t) => t.id !== 'pagamentos' || props.payments.length > 0,
          )
        : features,
);
const design = shallowRef<Artwork>(templates.value[0]);
const alt = computed(() =>
    design.value.id === 'pagamentos'
        ? design.value.alt +
          ' ' +
          props.payments.map((p) => p.name).join(', ') +
          '.'
        : design.value.alt,
);
const format = ref<(typeof formats)[number]>(formats[0]);
const edits = ref<Partial<Record<Artwork['id'], string>>>({});
const customCaption = computed({
    get: () => edits.value[design.value.id] ?? null,
    set: (value: string | null) => {
        if (value === null) {
            delete edits.value[design.value.id];
        } else {
            edits.value[design.value.id] = value;
        }
    },
});
const caption = computed({
    get: () => customCaption.value ?? design.value.caption,
    set: (value: string) => {
        customCaption.value = value;
    },
});
const text = computed(() =>
    [caption.value.trim(), publicLink].filter(Boolean).join('\n\n'),
);
const whatsapp = computed(
    () => 'https://wa.me/?text=' + encodeURIComponent(text.value),
);
const linkedin =
    'https://www.linkedin.com/sharing/share-offsite/?url=' +
    encodeURIComponent(publicLink);
const expanded = ref(false);
const thumbs = ref<string[]>([]);
const imageUrl = ref('');
const file = shallowRef<File>();
const fileShare = ref(false);
const busy = ref(true);
const sending = ref(false);
const failed = ref(false);
const message = ref('');
const captionField = ref<HTMLTextAreaElement>();
let assets: Awaited<ReturnType<typeof loadArtwork>> | undefined;
let version = 0;
let loading = 0;
let disposed = false;

async function render() {
    if (!assets) {
        return;
    }

    const current = ++version;
    busy.value = true;
    message.value = '';
    failed.value = false;

    try {
        const canvas = paintArtwork(design.value, format.value, assets);
        const result = await asFile(canvas, design.value.id);

        if (current !== version) {
            return;
        }

        if (imageUrl.value) {
            URL.revokeObjectURL(imageUrl.value);
        }

        imageUrl.value = URL.createObjectURL(result);
        file.value = result;

        try {
            fileShare.value =
                typeof navigator.share === 'function' &&
                !!navigator.canShare?.({ files: [result] });
        } catch {
            fileShare.value = false;
        }
    } catch {
        if (current === version) {
            failed.value = true;
        }
    } finally {
        if (current === version) {
            busy.value = false;
        }
    }
}

async function prepare() {
    const request = ++loading;
    version++;
    busy.value = true;
    failed.value = false;
    assets = undefined;
    thumbs.value = [];
    message.value = '';

    try {
        const loaded = await loadArtwork(templates.value, props.payments);

        if (disposed || request !== loading) {
            return;
        }

        assets = loaded;
        thumbs.value = templates.value.map((template) => {
            try {
                return paintArtwork(
                    template,
                    formats[0],
                    loaded,
                    true,
                ).toDataURL();
            } catch {
                return '';
            }
        });
        await render();
    } catch {
        if (disposed || request !== loading) {
            return;
        }

        busy.value = false;
        failed.value = true;
    }
}

function changeGroup(next: typeof group.value) {
    if (group.value === next) {
        return;
    }

    group.value = next;
    design.value = templates.value[0];
    void prepare();
}

function download() {
    if (busy.value || failed.value || !file.value) {
        return;
    }

    const anchor = document.createElement('a');
    anchor.download = file.value.name;
    anchor.href = imageUrl.value;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    message.value = 'Descarga iniciada. Copie a legenda para a sua publicação.';
}

async function shareImage() {
    if (busy.value || failed.value || sending.value || !file.value) {
        return;
    }

    message.value = '';
    sending.value = true;

    try {
        await navigator.share({ files: [file.value], text: text.value });
    } catch (error) {
        if ((error as Error).name !== 'AbortError') {
            message.value =
                'A partilha directa não está disponível. Descarregue o PNG e copie a legenda.';
        }
    } finally {
        sending.value = false;
    }
}

watch([design, format], render);
watch(
    () => props.payments,
    () => {
        if (!templates.value.some((t) => t.id === design.value.id)) {
            design.value = templates.value[0];
        }

        void prepare();
    },
);
onMounted(prepare);
onBeforeUnmount(() => {
    disposed = true;
    version++;

    if (imageUrl.value) {
        URL.revokeObjectURL(imageUrl.value);
    }
});
</script>
<template>
    <div class="studio min-h-dvh bg-[var(--surface-page)] text-[var(--ui-ink)]">
        <Head title="Estúdio de partilha" />
        <header class="border-b border-[var(--ui-hairline)]">
            <div class="wrap flex min-h-17 items-center justify-between gap-5">
                <Link :href="backTo" class="focus-ring" aria-label="facturac.ao"
                    ><BrandWordmark class="w-32"
                /></Link>
                <Link
                    :href="backTo"
                    class="flex min-h-11 items-center gap-2 text-sm font-medium text-[var(--ui-ink-2)] focus-ring hover:text-[var(--ui-ink)]"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />{{
                        signedIn ? 'Voltar a Hoje' : 'Página inicial'
                    }}
                </Link>
            </div>
        </header>
        <main class="wrap">
            <div class="intro">
                <h1>Estúdio de partilha</h1>
                <p>
                    Escolha uma imagem e dê a conhecer o facturac a quem tem um
                    negócio.
                </p>
            </div>
            <div class="workbench">
                <section class="min-w-0" aria-label="Pré-visualização">
                    <div class="stage" :aria-busy="busy">
                        <EmptyState
                            v-if="failed"
                            title="Não foi possível preparar a imagem."
                            :icon="ImageOff"
                            size="panel"
                        >
                            <AppButton class="mt-4" @click="prepare"
                                >Tentar novamente</AppButton
                            >
                        </EmptyState>
                        <template v-else>
                            <button
                                type="button"
                                class="art focus-ring"
                                :disabled="busy"
                                aria-label="Ampliar imagem"
                                @click="expanded = true"
                            >
                                <img
                                    v-if="imageUrl"
                                    :key="imageUrl"
                                    :src="imageUrl"
                                    :alt="alt"
                                    :width="format.width"
                                    :height="format.height"
                                />
                                <span v-else class="motion-safe:animate-pulse"
                                    >A preparar a imagem…</span
                                >
                            </button>
                            <button
                                class="zoom focus-ring"
                                aria-label="Ver em tamanho grande"
                                :disabled="busy"
                                type="button"
                                @click="expanded = true"
                            >
                                <Maximize2 class="size-4" aria-hidden="true" />
                            </button>
                        </template>
                    </div>
                    <div
                        class="mt-3 flex flex-wrap items-center justify-between gap-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                    >
                        <span aria-live="polite"
                            >{{ design.name }} · {{ format.name }}</span
                        >
                        <span class="tabular-nums"
                            >PNG &nbsp; {{ format.width }} ×
                            {{ format.height }} px</span
                        >
                    </div>
                </section>

                <div class="tools min-w-0 text-sm">
                    <fieldset>
                        <legend class="sr-only">Modelo</legend>
                        <div class="collections">
                            <button
                                v-for="name in groups"
                                :key="name"
                                class="focus-ring"
                                type="button"
                                :aria-pressed="group === name"
                                @click="changeGroup(name)"
                            >
                                {{ name }}
                            </button>
                        </div>
                        <div class="mt-4 grid grid-cols-3 gap-x-2 gap-y-3">
                            <button
                                v-for="(item, i) in templates"
                                :key="item.id"
                                class="template focus-ring"
                                type="button"
                                :aria-pressed="design.id === item.id"
                                @click="design = item"
                            >
                                <span class="mini"
                                    ><img
                                        v-if="thumbs[i]"
                                        alt=""
                                        :src="thumbs[i]"
                                        width="252"
                                        height="252"
                                    />
                                    <ImageOff
                                        v-else-if="thumbs.length"
                                        class="absolute inset-0 m-auto size-5"
                                        aria-hidden="true"
                                    />
                                    <span
                                        v-else
                                        class="absolute inset-0 rounded-[inherit] bg-[var(--ui-hairline)] motion-safe:animate-pulse"
                                    />
                                    <span
                                        v-if="design.id === item.id"
                                        class="tick"
                                        ><Check
                                            class="size-3"
                                            :stroke-width="3"
                                            aria-hidden="true"
                                    /></span>
                                </span>
                                <span>{{ item.name }}</span>
                            </button>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>Formato</legend>
                        <div class="formats">
                            <button
                                v-for="size in formats"
                                :key="size.ratio"
                                type="button"
                                class="focus-ring"
                                :aria-pressed="format.height === size.height"
                                @click="format = size"
                            >
                                <span
                                    class="ratio"
                                    :style="{
                                        aspectRatio:
                                            size.width + '/' + size.height,
                                    }"
                                    aria-hidden="true"
                                />
                                {{ size.name }}
                                <span class="sr-only">{{ size.ratio }}</span>
                            </button>
                        </div>
                    </fieldset>
                    <div>
                        <div class="flex items-center justify-between gap-1">
                            <label for="caption" class="font-semibold"
                                >Legenda</label
                            >
                            <AppButton
                                v-if="customCaption !== null"
                                variant="quiet"
                                size="xs"
                                @click="
                                    customCaption = null;
                                    captionField?.focus();
                                "
                                ><RotateCcw
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                Repor texto</AppButton
                            >
                        </div>
                        <div class="caption">
                            <textarea
                                id="caption"
                                ref="captionField"
                                v-model="caption"
                                rows="3"
                                maxlength="400"
                                aria-describedby="caption-note"
                            />
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <span class="px-1 text-[var(--ui-ink-3)]"
                                    >facturac.ao</span
                                >
                                <CopyButton
                                    :value="text"
                                    label="Copiar legenda"
                                    size="xs"
                                />
                            </div>
                        </div>
                        <p
                            id="caption-note"
                            class="mt-2 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Ao descarregar o PNG, copie a legenda à parte.
                        </p>
                    </div>
                    <div>
                        <div class="flex flex-wrap gap-2">
                            <AppButton
                                v-if="fileShare"
                                size="lg"
                                class="grow"
                                variant="ink"
                                :disabled="busy || failed || sending"
                                @click="shareImage"
                                ><Share2 class="size-4" aria-hidden="true" />
                                Partilhar</AppButton
                            >
                            <AppButton
                                size="lg"
                                class="grow"
                                :variant="fileShare ? 'outline' : 'ink'"
                                :disabled="busy || failed || sending"
                                @click="download"
                                ><Download class="size-4" aria-hidden="true" />
                                Descarregar PNG</AppButton
                            >
                        </div>
                        <p
                            role="status"
                            class="mt-2 text-[0.8125rem] text-[var(--ui-ink-2)] empty:hidden"
                        >
                            {{ message }}
                        </p>
                    </div>
                    <div
                        class="space-y-2 border-t border-[var(--ui-hairline)] pt-5"
                    >
                        <p class="font-semibold">Partilhar só a ligação</p>
                        <div class="flex flex-wrap items-start gap-x-4 gap-y-1">
                            <CopyButton
                                link
                                :value="publicLink"
                                label="Copiar ligação"
                                variant="outline"
                            />
                            <a
                                class="intent focus-ring"
                                :href="whatsapp"
                                rel="noopener noreferrer"
                                target="_blank"
                                >WhatsApp
                                <ArrowUpRight
                                    aria-hidden="true"
                                    class="size-3.5"
                            /></a>
                            <a
                                class="intent focus-ring"
                                :href="linkedin"
                                rel="noopener noreferrer"
                                target="_blank"
                                >LinkedIn
                                <ArrowUpRight
                                    aria-hidden="true"
                                    class="size-3.5"
                            /></a>
                        </div>
                    </div>
                </div>
            </div>
        </main>
        <RecordDialog
            :open="expanded"
            :title="design.name + ' · ' + format.name"
            @close="expanded = false"
        >
            <img
                class="mx-auto max-h-[72dvh] object-contain"
                :src="imageUrl"
                :alt="alt"
            />
        </RecordDialog>
    </div>
</template>
<style scoped>
.wrap {
    width: min(calc(100% - 6rem), 68rem);
    margin-inline: auto;
}
main {
    padding-block: clamp(2rem, 6vh, 4.5rem) 4rem;
}
.intro {
    margin-bottom: clamp(1.75rem, 4vh, 3rem);
}
h1 {
    font-size: clamp(1.875rem, 3vw, 2.625rem);
    line-height: 1.13;
    font-weight: 600;
    letter-spacing: -0.055em;
}
.intro p {
    margin-block-start: 0.625rem;
    color: var(--ui-ink-2);
    font-size: 0.9375rem;
    line-height: 1.55;
    text-wrap: pretty;
}
.workbench {
    display: grid;
    grid-template-columns: minmax(0, 1.52fr) minmax(21rem, 1fr);
    gap: clamp(2rem, 6vw, 5.25rem);
    align-items: start;
}
.stage {
    position: relative;
    display: grid;
    place-items: center;
    padding: clamp(1.75rem, 4vw, 3.75rem);
    aspect-ratio: 1/1;
    border-radius: 1rem;
    background-color: color-mix(
        in oklch,
        var(--ui-ink) 4.2%,
        var(--surface-page)
    );
    box-shadow: inset 0 0 0 1px var(--ui-hairline);
}
.art {
    position: absolute;
    inset: 9%;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: zoom-in;
    font-size: 0.875rem;
}
.art img {
    width: auto;
    height: auto;
    max-height: 100%;
    max-width: 100%;
    box-shadow:
        0 12px 30px -12px #17171633,
        0 2px 6px #17171610;
}
.zoom {
    position: absolute;
    top: 0.75rem;
    right: 0.75rem;
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    box-shadow: var(--ui-control-shadow);
    border-radius: 50%;
    background-color: var(--surface-raised);
}
.tools {
    display: grid;
    gap: 1.5rem;
}
legend {
    font-weight: 600;
}
.collections {
    display: flex;
    align-items: center;
    gap: 1.5rem;
    border-bottom: 1px solid var(--ui-hairline);
}
.collections button {
    font-size: 0.875rem;
    min-height: 2.75rem;
    margin-bottom: -1px;
    border-bottom: 2px solid transparent;
    font-weight: 500;
    color: var(--ui-ink-2);
}
.collections button[aria-pressed='true'] {
    border-color: currentColor;
    color: var(--ui-ink);
    font-weight: 600;
}
.template {
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--ui-ink-2);
    border-radius: 0.5rem;
}
.template[aria-pressed='true'] {
    color: var(--ui-ink);
    font-weight: 600;
}
.mini {
    position: relative;
    display: block;
    border-radius: 0.4375rem;
    margin: 0.1875rem 0.1875rem 0.625rem;
    aspect-ratio: 1;
    background: var(--ui-wash);
}
.mini img {
    width: 100%;
    border-radius: inherit;
}
.template[aria-pressed='true'] .mini {
    outline: 2px solid var(--ui-ink);
    outline-offset: 2px;
}
.tick {
    position: absolute;
    display: grid;
    place-items: center;
    bottom: 0.375rem;
    right: 0.375rem;
    width: 1.3125rem;
    height: 1.3125rem;
    background: #fff;
    color: #181816;
    border-radius: 50%;
    box-shadow: 0 1px 5px #12121831;
}
.formats {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    margin-top: 0.625rem;
    gap: 0.25rem;
    border-radius: 0.625rem;
    background: var(--ui-wash);
    padding: 0.25rem;
}
.formats button {
    height: 2.125rem;
    display: flex;
    justify-content: center;
    gap: 0.5rem;
    align-items: center;
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--ui-ink-2);
    border-radius: 0.425rem;
}
.formats [aria-pressed='true'] {
    background: var(--surface-raised);
    box-shadow: var(--ui-control-shadow);
    color: var(--ui-ink);
}
.ratio {
    height: 0.875rem;
    border-radius: 2px;
    border: 1.5px solid currentColor;
}
.caption {
    margin-top: 0.625rem;
    border: 1px solid var(--ui-hairline);
    border-radius: 0.625rem;
    background: var(--surface-raised);
    padding: 0.75rem 0.625rem 0.5rem;
    font-size: 0.8125rem;
}
.caption:focus-within {
    border-color: var(--ui-ink-3);
    box-shadow: 0 0 0 3px var(--ui-wash);
}
textarea {
    display: block;
    min-height: 4rem;
    width: 100%;
    padding-inline: 0.25rem;
    line-height: 1.55;
    resize: vertical;
    margin-bottom: 0.625rem;
    outline: none;
}
.intent {
    display: inline-flex;
    align-items: center;
    min-height: 2rem;
    gap: 0.25rem;
    font-weight: 500;
    font-size: 0.8125rem;
}
.intent:hover {
    text-decoration: underline;
    text-underline-offset: 0.25em;
}
@media (min-width: 54rem) {
    .workbench section {
        position: sticky;
        top: 2rem;
    }
}
@media (max-width: 54rem) {
    .wrap {
        width: min(calc(100% - 2.5rem), 32rem);
    }
    main {
        padding-block-start: 1.75rem;
    }
    .intro {
        margin-block-end: 1.25rem;
    }
    .workbench {
        grid-template-columns: minmax(0, 1fr);
        gap: 1.5rem;
    }
    .stage {
        aspect-ratio: auto;
        height: min(87vw, 46svh, 27rem);
        min-height: 14rem;
    }
    .art {
        inset: 7%;
    }
    .zoom {
        width: 2.75rem;
        height: 2.75rem;
        top: 0.5rem;
        right: 0.5rem;
    }
    textarea {
        font-size: 1rem;
    }
    .formats button {
        font-size: 0.75rem;
        gap: 0.3rem;
    }
}
@media (max-width: 23rem) {
    .ratio {
        display: none;
    }
    .template {
        font-size: 0.725rem;
    }
    .collections {
        gap: 0.875rem;
    }
}
@media (pointer: coarse) {
    .formats button,
    .intent {
        min-height: 2.75rem;
    }
}
@keyframes unveil {
    from {
        opacity: 0.55;
        transform: translateY(7px) rotate(-1deg) scale(0.98);
    }
}
@keyframes pop {
    from {
        opacity: 0;
        transform: scale(0.7);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .art img {
        animation: unveil 260ms cubic-bezier(0.2, 0.8, 0.2, 1);
    }
    .mini,
    .formats button {
        transition:
            transform 155ms ease-out,
            background-color 145ms ease-out;
    }
    .tick {
        animation: pop 170ms cubic-bezier(0.18, 0.75, 0.32, 1.33);
    }
}
@media (hover: hover) and (prefers-reduced-motion: no-preference) {
    .template:hover .mini {
        transform: translateY(-2px);
    }
    .template:active .mini {
        transform: translateY(0) scale(0.98);
    }
}
</style>
