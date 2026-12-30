<script setup lang="ts">
import { Download, Files, LoaderCircle, ZoomIn, ZoomOut } from '@lucide/vue';
import { onBeforeUnmount, ref, shallowRef } from 'vue';
import AppButton from '@/components/AppButton.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import { renderSamplePage, requestSample } from '@/lib/print-preview';
import { sample } from '@/routes/company';

type Sample = { value: string; label: string };
const props = defineProps<{ workspace: string; options: Sample[] }>();

const open = ref(false);
const zoomed = ref(false);
const active = shallowRef(props.options[0]);
const loading = ref(false);
const error = ref('');
const paper = ref('');
const pdf = ref('');
let request: AbortController | undefined;

function release() {
    request?.abort();
    request = undefined;

    for (const url of [paper.value, pdf.value]) {
        if (url) {
            URL.revokeObjectURL(url);
        }
    }

    paper.value = '';
    pdf.value = '';
    zoomed.value = false;
    loading.value = false;
    error.value = '';
}

async function view(option: Sample) {
    if (active.value.value === option.value && (loading.value || paper.value)) {
        return;
    }

    release();
    active.value = option;
    open.value = true;
    const task = new AbortController();
    request = task;
    loading.value = true;

    try {
        const file = await requestSample(
            sample.url({
                workspacePublicId: props.workspace,
                type: option.value,
            }),
            task.signal,
        );
        task.signal.throwIfAborted();
        pdf.value = URL.createObjectURL(file);
        const image = await renderSamplePage(file, task.signal);
        task.signal.throwIfAborted();
        paper.value = URL.createObjectURL(image);
    } catch {
        if (!task.signal.aborted) {
            error.value = pdf.value
                ? 'Pode descarregar o PDF para o abrir no seu dispositivo.'
                : 'Não foi possível preparar a amostra. Confirme a empresa e a sessão.';
        }
    } finally {
        if (!task.signal.aborted) {
            loading.value = false;
        }
    }
}

function close() {
    open.value = false;
    release();
}

onBeforeUnmount(release);
</script>

<template>
    <div>
        <AppButton @click="view(options[0])" variant="ink">
            <Files aria-hidden="true" class="size-4" />
            Pré-visualizar PDFs
        </AppButton>
        <RecordDialog
            :open="open"
            title="Amostras em PDF"
            description="Usamos o perfil e o logótipo guardados. Referência e QR de exemplo, sem emissão nem envio à AGT."
            @close="close"
        >
            <div
                class="grid grid-cols-7 gap-0.5 rounded-xl bg-[var(--ui-wash)] p-1"
                role="group"
                aria-label="Tipo de documento"
            >
                <button
                    v-for="option in options"
                    :key="option.value"
                    type="button"
                    class="h-9 min-w-0 rounded-lg text-[0.8125rem] font-semibold text-[var(--ui-ink-2)] focus-ring transition-colors hover:text-[var(--ui-ink)] aria-pressed:bg-[var(--surface-raised)] aria-pressed:text-[var(--ui-ink)] aria-pressed:shadow-xs pointer-coarse:h-11"
                    :title="option.label"
                    :aria-label="option.value + ' · ' + option.label"
                    :aria-pressed="option.value === active.value"
                    @click="view(option)"
                >
                    {{ option.value }}
                </button>
            </div>
            <div class="flex min-h-14 items-center justify-between gap-2">
                <h3
                    class="text-sm font-semibold text-[var(--ui-ink)]"
                    aria-live="polite"
                >
                    {{ active.label }}
                </h3>
                <div class="flex shrink-0 items-center gap-1">
                    <AppButton
                        size="sm"
                        :disabled="!paper"
                        variant="quiet"
                        :aria-label="
                            zoomed ? 'Reduzir página' : 'Ampliar página'
                        "
                        :aria-pressed="zoomed"
                        @click="zoomed = !zoomed"
                    >
                        <ZoomOut
                            v-if="zoomed"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <ZoomIn v-else class="size-4" aria-hidden="true" />
                    </AppButton>
                    <AppButton
                        v-if="pdf"
                        size="sm"
                        external
                        :href="pdf"
                        :download="'amostra-' + active.value + '.pdf'"
                        :aria-label="'Descarregar PDF · ' + active.label"
                    >
                        <Download class="size-4" aria-hidden="true" />
                        <span class="max-sm:sr-only">Descarregar</span> PDF
                    </AppButton>
                </div>
            </div>
            <div
                :key="active.value"
                class="sample-sheet overflow-auto overscroll-contain rounded-xl bg-[var(--ui-wash)] p-2 focus-ring sm:p-4"
                :class="{ 'flex items-center justify-center': !zoomed }"
                role="region"
                aria-label="Pré-visualização sem valor fiscal"
                :aria-busy="loading"
                tabindex="0"
            >
                <img
                    v-if="paper"
                    :src="paper"
                    :alt="active.label + ' · Amostra sem valor fiscal'"
                    class="mx-auto block bg-white shadow-sm"
                    width="1488"
                    height="2105"
                    :class="
                        zoomed
                            ? 'w-[52rem] max-w-none'
                            : 'h-auto w-full max-w-[70cqh]'
                    "
                />
                <div
                    v-else-if="error"
                    role="alert"
                    class="grid place-content-center justify-items-center gap-3 p-4 text-center text-sm"
                >
                    {{ error }}
                    <AppButton @click="view(active)"
                        >Tentar novamente</AppButton
                    >
                </div>
                <p
                    v-else-if="loading"
                    role="status"
                    class="flex items-center justify-center gap-2 text-sm text-[var(--ui-ink-2)]"
                >
                    <LoaderCircle
                        aria-hidden="true"
                        class="size-4 motion-safe:animate-spin"
                    />A preparar a amostra…
                </p>
            </div>
        </RecordDialog>
    </div>
</template>

<style scoped>
.sample-sheet {
    container-type: size;
    height: clamp(12rem, min(64dvh, 100dvh - 20rem), 55rem);
}
</style>
