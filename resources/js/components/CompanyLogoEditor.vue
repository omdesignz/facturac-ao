<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    Image as ImageIcon,
    LoaderCircle,
    Maximize2,
    ZoomIn,
    ZoomOut,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DocumentLogoProof from '@/components/DocumentLogoProof.vue';
import FileInput from '@/components/FileInput.vue';
import FormError from '@/components/FormError.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import { confirmAction } from '@/lib/confirm';
import { renderPrintProof } from '@/lib/print-preview';
import type { ProofKind } from '@/lib/print-preview';
import { destroy, show, store } from '@/routes/company/logo';

const props = defineProps<{
    canUpdate: boolean;
    hasLogo: boolean;
    version: number | null;
    hasProfile: boolean;
}>();
const emit = defineEmits<{ pending: [changed: boolean] }>();
const input = ref<InstanceType<typeof FileInput>>();
const form = useForm({ logo: null as File | null });
const local = ref('');
const selected = computed(
    () =>
        local.value ||
        (props.hasLogo ? show.url({ query: { v: props.version ?? '' } }) : ''),
);
const checking = ref(false);
const busy = computed(() => checking.value || form.processing);
const open = ref(false);
const zoomed = ref(false);
const kind = ref<ProofKind>('factura');
const kinds = [
    { id: 'factura', name: 'Factura' },
    { id: 'recibo', name: 'Recibo' },
] as const;
const pages = ref<Partial<Record<ProofKind, string>>>({});
const proof = computed(() => pages.value[kind.value]);
const proofError = ref('');
const loading = ref(false);
let request: AbortController | undefined;
let selection = 0;

function release() {
    selection++;

    if (local.value) {
        URL.revokeObjectURL(local.value);
    }

    local.value = '';
    form.logo = null;
    checking.value = false;
    emit('pending', false);
}

function forgetProofs() {
    request?.abort();
    request = undefined;
    Object.values(pages.value).forEach((url) => URL.revokeObjectURL(url));
    pages.value = {};
    loading.value = false;
    proofError.value = '';
}

function reset() {
    open.value = false;
    zoomed.value = false;
    release();
    forgetProofs();
    input.value?.reset();
    form.clearErrors();
    kind.value = 'factura';
}

async function selectFile(event: Event) {
    const file = (event.target as HTMLInputElement).files?.[0];

    if (form.processing) {
        return;
    }

    release();
    form.clearErrors();

    if (!file) {
        return;
    }

    const id = selection;

    if (
        file.size > 2 * 1024 * 1024 ||
        !['image/png', 'image/jpeg'].includes(file.type)
    ) {
        input.value?.reset();
        form.setError('logo', 'Escolha uma imagem PNG ou JPEG até 2 MB.');

        return;
    }

    const url = URL.createObjectURL(file);
    checking.value = true;

    try {
        const image = new Image();
        image.src = url;
        await image.decode();

        if (id !== selection) {
            return;
        }

        if (
            !image.naturalWidth ||
            !image.naturalHeight ||
            image.naturalWidth > 2000 ||
            image.naturalHeight > 2000
        ) {
            input.value?.reset();
            form.setError('logo', 'Use uma imagem até 2000 × 2000 píxeis.');

            return;
        }

        local.value = url;
        form.logo = file;
        emit('pending', true);
        void showProof('factura');
    } catch {
        if (id === selection) {
            input.value?.reset();
            form.setError(
                'logo',
                'Não foi possível ler a imagem. Escolha outro ficheiro.',
            );
        }
    } finally {
        if (local.value !== url) {
            URL.revokeObjectURL(url);
        }

        if (id === selection) {
            checking.value = false;
        }
    }
}

async function showProof(next: ProofKind) {
    if (!selected.value || !props.canUpdate) {
        return;
    }

    request?.abort();
    zoomed.value = false;
    kind.value = next;
    proofError.value = '';
    loading.value = false;

    if (pages.value[next]) {
        return;
    }

    const task = new AbortController();
    request = task;
    loading.value = true;

    try {
        const blob = await renderPrintProof(next, task.signal);

        if (!task.signal.aborted) {
            pages.value[next] = URL.createObjectURL(blob);
        }
    } catch {
        if (!task.signal.aborted) {
            proofError.value = 'Não foi possível abrir a amostra.';
        }
    } finally {
        if (!task.signal.aborted) {
            loading.value = false;
            request = undefined;
        }
    }
}

function expand() {
    open.value = true;

    if (!loading.value) {
        void showProof(kind.value);
    }
}

function save() {
    if (!form.logo || busy.value || !props.canUpdate) {
        return;
    }

    form.post(store.url(), {
        preserveState: true,
        preserveScroll: true,
        onSuccess: reset,
    });
}

async function remove() {
    if (busy.value || form.logo || !props.hasLogo || !props.canUpdate) {
        return;
    }

    const confirmed = await confirmAction({
        title: 'Remover o logótipo?',
        message:
            'Nos próximos documentos, só o nome da empresa aparece no cabeçalho. As cópias anteriores mantêm o logótipo.',
        confirmLabel: 'Remover logótipo',
    });

    if (confirmed) {
        form.delete(destroy.url(), {
            preserveState: true,
            preserveScroll: true,
            onSuccess: reset,
        });
    }
}

watch(
    () => props.canUpdate,
    (allowed) => {
        if (!allowed) {
            reset();
        }
    },
);
watch(
    () => props.version,
    () => {
        forgetProofs();

        if (!form.processing && (local.value || open.value)) {
            void showProof(kind.value);
        }
    },
);
onBeforeUnmount(() => {
    release();
    forgetProofs();
});
</script>

<template>
    <section class="p-5 text-sm" aria-labelledby="logo-title">
        <h2
            id="logo-title"
            class="flex items-center gap-3 text-base font-semibold text-[var(--ui-ink)]"
        >
            <span
                class="grid size-9 shrink-0 place-items-center rounded-xl bg-[var(--ui-wash)] text-[var(--ui-ink-2)]"
            >
                <ImageIcon class="size-[1.125rem]" aria-hidden="true" />
            </span>
            Logótipo
        </h2>
        <template v-if="canUpdate">
            <p class="mt-3 mb-4 leading-5 text-pretty text-[var(--ui-ink-2)]">
                Veja a sua marca numa factura e num recibo antes de guardar. Uma
                imagem horizontal aproveita melhor o espaço.
            </p>
            <FileInput
                ref="input"
                dropzone
                aria-label="Escolher o logótipo"
                accept="image/png,image/jpeg"
                :label="
                    form.logo || hasLogo ? 'Trocar imagem' : 'Escolher imagem'
                "
                :disabled="busy"
                :invalid="!!form.errors.logo"
                describedby="logo-error"
                @change="selectFile"
            >
                <template #hint
                    ><span
                        v-if="local"
                        class="font-medium text-[var(--ui-ink)] underline underline-offset-4"
                        >Trocar imagem</span
                    ><template v-else
                        >PNG ou JPEG até 2 MB · 2000 × 2000 px</template
                    ></template
                >
            </FileInput>
            <FormError id="logo-error" :message="form.errors.logo" />
            <p
                v-if="checking"
                class="mt-3 text-[var(--ui-ink-2)]"
                role="status"
            >
                A verificar a imagem…
            </p>
            <div v-if="selected" class="mt-4">
                <p
                    v-if="local"
                    class="mb-3 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                    role="status"
                >
                    A imagem só é enviada quando escolher «Guardar logótipo».
                </p>
                <button
                    type="button"
                    class="preview-band focus-ring"
                    aria-label="Ver no documento"
                    :aria-busy="loading"
                    @click="expand"
                >
                    <span v-if="proof" class="paper-edge" aria-hidden="true">
                        <DocumentLogoProof
                            :paper="proof"
                            :logo="selected"
                            :kind="kind"
                        />
                    </span>
                    <span v-else class="logo-chip" aria-hidden="true"
                        ><img :src="selected" alt=""
                    /></span>
                    <span
                        class="flex min-h-11 items-center justify-center gap-2 px-1 text-[0.8125rem] font-semibold"
                    >
                        <LoaderCircle
                            v-if="loading"
                            class="size-4 motion-safe:animate-spin"
                            aria-hidden="true"
                        />
                        <Maximize2 v-else class="size-3.5" aria-hidden="true" />
                        {{
                            loading
                                ? 'A preparar a amostra…'
                                : 'Ver no documento'
                        }}
                    </span>
                </button>
                <p
                    v-if="proofError && !open"
                    role="status"
                    class="mt-2 text-[0.8125rem] text-[var(--ui-ink-2)]"
                >
                    {{ proofError }} Abra para tentar de novo.
                </p>
                <div
                    v-if="local"
                    class="mt-4 flex flex-wrap items-center gap-1.5"
                >
                    <AppButton
                        variant="ink"
                        class="grow"
                        :disabled="busy"
                        @click="save"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 motion-safe:animate-spin"
                            aria-hidden="true"
                        />
                        Guardar logótipo
                    </AppButton>
                    <AppButton variant="quiet" :disabled="busy" @click="reset"
                        >Cancelar</AppButton
                    >
                </div>
                <AppButton
                    v-else
                    variant="quiet"
                    size="sm"
                    class="mt-3"
                    :disabled="busy"
                    @click="remove"
                    >Remover logótipo</AppButton
                >
            </div>
        </template>
        <template v-else>
            <img
                v-if="hasLogo"
                :src="selected"
                alt="Logótipo actual"
                class="mt-4 h-16 max-w-full rounded-lg bg-white object-contain p-2"
            />
            <p class="mt-3 text-sm/5 text-[var(--ui-ink-2)]">
                {{
                    hasProfile
                        ? 'A alteração do logótipo não está disponível nesta conta.'
                        : 'Guarde o perfil da empresa para adicionar o logótipo.'
                }}
            </p>
        </template>
        <RecordDialog
            :open="open"
            title="O seu logótipo no documento"
            description="Amostra sem valor fiscal. A imagem ocupa até 45 × 18 mm no papel."
            @close="
                open = false;
                zoomed = false;
            "
        >
            <div class="flex items-center justify-between gap-1.5">
                <div
                    class="inline-flex items-center gap-1 rounded-lg bg-[var(--ui-wash)] p-1"
                    role="group"
                    aria-label="Tipo de documento"
                >
                    <button
                        v-for="option in kinds"
                        :key="option.id"
                        type="button"
                        :aria-pressed="kind === option.id"
                        class="rounded-md px-3 py-2 text-sm font-medium text-[var(--ui-ink-2)] focus-ring aria-pressed:bg-[var(--surface-raised)] aria-pressed:text-[var(--ui-ink)] aria-pressed:shadow-xs pointer-coarse:min-h-11"
                        @click="showProof(option.id)"
                    >
                        {{ option.name }}
                    </button>
                </div>
                <AppButton
                    size="sm"
                    :disabled="!proof"
                    variant="quiet"
                    :aria-label="zoomed ? 'Reduzir página' : 'Ampliar página'"
                    :aria-pressed="zoomed"
                    @click="zoomed = !zoomed"
                >
                    <ZoomOut v-if="zoomed" class="size-4" aria-hidden="true" />
                    <ZoomIn v-else class="size-4" aria-hidden="true" />
                </AppButton>
            </div>
            <div
                :key="kind"
                class="proof-scroll mt-3 overflow-auto rounded-xl bg-[var(--ui-wash)] p-3 focus-ring sm:p-5"
                :aria-busy="loading"
                role="region"
                aria-label="Amostra do documento"
                tabindex="0"
            >
                <DocumentLogoProof
                    v-if="proof"
                    :paper="proof"
                    :logo="selected"
                    :kind="kind"
                    class="mx-auto"
                    :class="zoomed ? 'min-w-[48rem]' : 'fit-page'"
                />
                <div
                    v-else-if="proofError"
                    class="grid min-h-56 place-content-center justify-items-center gap-3 text-center text-sm"
                    role="alert"
                >
                    {{ proofError }}
                    <AppButton @click="showProof(kind)"
                        >Tentar novamente</AppButton
                    >
                </div>
                <p
                    v-else
                    class="flex min-h-56 items-center justify-center gap-2 text-sm text-[var(--ui-ink-2)]"
                    role="status"
                >
                    <LoaderCircle
                        class="size-4 motion-safe:animate-spin"
                        aria-hidden="true"
                    />
                    A preparar a amostra…
                </p>
            </div>
        </RecordDialog>
    </section>
</template>
<style scoped>
.preview-band {
    display: block;
    width: 100%;
    padding: 0.75rem 0.75rem 0;
    background: var(--ui-wash);
    color: var(--ui-ink);
    border-radius: 0.75rem;
    box-shadow: inset 0 0 0 1px var(--ui-hairline);
    text-align: left;
}
.paper-edge {
    display: block;
    overflow: hidden;
    aspect-ratio: 210/90;
    background: white;
    box-shadow: var(--ui-control-shadow);
}
.logo-chip {
    display: grid;
    place-items: center;
    min-height: 6rem;
    padding: 1rem;
    background: #fff;
}
.logo-chip img {
    max-height: 4rem;
    max-width: 100%;
    object-fit: contain;
}
.proof-scroll {
    --height: min(64dvh, max(15rem, 100dvh - 16rem));
    max-height: var(--height);
    overscroll-behavior: contain;
}
.fit-page {
    max-width: calc((var(--height) - 2.5rem) * 210 / 297);
}
@media (hover: hover) and (prefers-reduced-motion: no-preference) {
    .preview-band :deep(.page-proof) {
        transform-origin: top left;
        transition: transform 230ms cubic-bezier(0.2, 0.8, 0.25, 1);
    }
    .preview-band:hover :deep(.page-proof) {
        transform: scale(1.025);
    }
}
</style>
