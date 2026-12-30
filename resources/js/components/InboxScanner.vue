<script setup lang="ts">
import { Camera, ImageUp, LoaderCircle, X } from '@lucide/vue';
import type jsQR from 'jsqr';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FileInput from '@/components/FileInput.vue';
import { readAgtQr } from '@/lib/agt-qr';
import type { InvoiceIdentifier } from '@/lib/agt-qr';

const emit = defineEmits<{
    found: [identifier: InvoiceIdentifier];
    started: [];
}>();
const picker = ref<InstanceType<typeof FileInput> | null>(null);
const preview = ref<HTMLVideoElement | null>(null);
const scanning = ref(false);
const busy = ref(false);
const error = ref('');
let stream: MediaStream | undefined;
let timer: number | undefined;
let session = 0;

function stop() {
    session++;
    window.clearTimeout(timer);
    stream?.getTracks().forEach((track) => track.stop());
    stream = undefined;

    if (preview.value) {
        preview.value.srcObject = null;
    }

    scanning.value = false;
    busy.value = false;
}
function visibility() {
    if (document.hidden && scanning.value) {
        stop();
    }
}
onMounted(() => {
    document.addEventListener('visibilitychange', visibility);
    window.addEventListener('pagehide', stop);
});
onBeforeUnmount(() => {
    stop();
    document.removeEventListener('visibilitychange', visibility);
    window.removeEventListener('pagehide', stop);
});
function frame(
    source: HTMLVideoElement | HTMLImageElement,
    decode: typeof jsQR,
    canvas: HTMLCanvasElement,
) {
    const video = source instanceof HTMLVideoElement;
    const width = video ? source.videoWidth : source.naturalWidth;
    const height = video ? source.videoHeight : source.naturalHeight;

    if (!width || !height) {
        return null;
    }

    const limit = video ? 960 : 2048;
    const scale = Math.min(1, limit / Math.max(width, height));
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    const context = canvas.getContext('2d', { willReadFrequently: true });

    if (!context) {
        throw new Error();
    }

    context.drawImage(source, 0, 0, canvas.width, canvas.height);
    const pixels = context.getImageData(0, 0, canvas.width, canvas.height);

    return (
        decode(pixels.data, pixels.width, pixels.height, {
            inversionAttempts: video ? 'dontInvert' : 'attemptBoth',
        })?.data ?? null
    );
}
function found(value: string | null) {
    stop();
    const identifier = value ? readAgtQr(value) : null;

    if (identifier) {
        emit('found', identifier);
    } else {
        error.value = value
            ? 'Este código não identifica uma factura no formato da AGT. Introduza os dados abaixo.'
            : 'Não foi possível ler o código. Escolha um recorte nítido do QR ou introduza os dados abaixo.';
    }
}
async function camera() {
    stop();
    emit('started');
    const active = session;
    error.value = '';
    scanning.value = true;
    busy.value = true;

    try {
        const [decode, canvas] = [
            (await import('jsqr')).default,
            document.createElement('canvas'),
        ];

        if (active !== session) {
            return;
        }

        const media = await navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1280 },
            },
            audio: false,
        });

        if (active !== session || document.hidden) {
            media.getTracks().forEach((track) => track.stop());

            if (active === session) {
                stop();
            }

            return;
        }

        stream = media;
        await nextTick();

        if (active !== session || !preview.value) {
            return;
        }

        const video = preview.value;
        video.srcObject = media;
        await video.play();

        if (active !== session) {
            return;
        }

        busy.value = false;
        const deadline = Date.now() + 60000;
        const read = () => {
            if (active !== session) {
                return;
            }

            try {
                const value = frame(video, decode, canvas);

                if (value !== null) {
                    found(value);
                } else if (Date.now() >= deadline || !media.active) {
                    stop();
                    error.value =
                        'A câmara foi desligada. Volte a abrir para tentar novamente.';
                } else {
                    timer = window.setTimeout(read, 230);
                }
            } catch {
                stop();
                error.value =
                    'Não foi possível ler a imagem. Escolha uma fotografia ou introduza os dados abaixo.';
            }
        };
        read();
    } catch {
        if (active === session) {
            stop();
            error.value =
                'Câmara indisponível. Verifique a permissão do navegador, escolha uma imagem ou introduza os dados abaixo.';
        }
    }
}

async function photo(event: Event) {
    const file = (event.currentTarget as HTMLInputElement).files?.[0];

    if (!picker.value || !file) {
        return;
    }

    picker.value.reset();
    stop();
    emit('started');
    error.value = '';

    if (
        ![
            'image/png',
            'image/jpeg',
            'image/webp',
            'image/heic',
            'image/heif',
        ].includes(file.type) ||
        file.size > 15 * 1024 * 1024
    ) {
        error.value =
            'Escolha uma fotografia PNG, JPEG, WebP ou HEIC até 15 MB.';

        return;
    }

    const active = session;
    busy.value = true;
    const url = URL.createObjectURL(file);

    try {
        const image = new Image();
        image.src = url;
        const [module] = await Promise.all([import('jsqr'), image.decode()]);

        if (active !== session) {
            return;
        }

        if (image.naturalWidth * image.naturalHeight > 50000000) {
            throw new Error();
        }

        found(frame(image, module.default, document.createElement('canvas')));
    } catch {
        if (active === session) {
            stop();
            error.value =
                'Imagem incompatível. Tente uma captura de ecrã do código QR.';
        }
    } finally {
        URL.revokeObjectURL(url);
    }
}
defineExpose({ stop });
</script>

<template>
    <div class="space-y-3">
        <div
            v-if="scanning"
            class="relative mx-auto max-w-sm overflow-hidden rounded-xl bg-zinc-950 text-white"
        >
            <video
                ref="preview"
                class="aspect-[4/3] w-full object-cover"
                muted
                playsinline
                aria-label="Leitura do código QR"
            ></video>
            <div
                class="pointer-events-none absolute inset-0 grid place-items-center"
            >
                <LoaderCircle
                    v-if="busy"
                    class="size-6 motion-safe:animate-spin"
                    aria-hidden="true"
                />
                <div
                    v-else
                    class="aspect-square w-1/2 rounded-xl border-2 border-white/90 shadow-[0_0_0_100vmax_rgb(0_0_0/0.28)]"
                ></div>
            </div>
            <button
                type="button"
                class="absolute top-2 right-2 grid size-11 place-items-center rounded-full bg-black/50 focus-ring"
                aria-label="Desligar câmara"
                @click="stop"
            >
                <X class="size-5" />
            </button>
            <p
                role="status"
                class="absolute inset-x-0 bottom-2 text-center text-xs font-medium drop-shadow"
            >
                {{
                    busy ? 'A abrir a câmara…' : 'Centre o código QR na moldura'
                }}
            </p>
        </div>
        <div v-else class="flex flex-wrap gap-2">
            <AppButton :disabled="busy" @click="camera"
                ><Camera class="size-4" aria-hidden="true" /> Abrir
                câmara</AppButton
            >
            <AppButton :disabled="busy" @click="picker?.choose()"
                ><LoaderCircle
                    v-if="busy"
                    class="size-4 motion-safe:animate-spin"
                /><ImageUp v-else class="size-4" aria-hidden="true" />
                {{ busy ? 'A ler…' : 'Ler imagem' }}</AppButton
            >
        </div>
        <FileInput
            ref="picker"
            picker-only
            accept="image/png,image/jpeg,image/webp,image/heic,image/heif"
            :disabled="busy"
            @change="photo"
        />
        <p
            v-if="error"
            role="alert"
            class="text-[0.8125rem]/5 text-[var(--ui-warning)]"
        >
            {{ error }}
        </p>
    </div>
</template>
