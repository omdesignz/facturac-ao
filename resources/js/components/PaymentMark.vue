<script setup lang="ts">
import { useId } from 'vue';

defineProps<{ url: string; name: string }>();
const maskId = useId();
</script>
<template>
    <span class="payment-mark">
        <svg
            v-if="url === '/brand/payments/ekwanza.png'"
            width="0"
            height="0"
            class="absolute"
            aria-hidden="true"
        >
            <defs>
                <filter :id="maskId" color-interpolation-filters="sRGB">
                    <feColorMatrix
                        type="matrix"
                        values="0 0 0 0 1  0 0 0 0 1  0 0 0 0 1  0 5.3 -5.3 0 -1.55"
                    />
                </filter>
            </defs>
        </svg>
        <svg
            v-if="url === '/brand/payments/afrimoney.webp'"
            class="afri hidden dark:block"
            viewBox="43 191 425 120"
            role="img"
            :aria-label="name"
        >
            <defs>
                <filter :id="maskId" color-interpolation-filters="sRGB">
                    <feColorMatrix
                        type="matrix"
                        values="0 0 0 0 1  0 0 0 0 1  0 0 0 0 1  0 1.1 0 0 -.1"
                    />
                </filter>
            </defs>
            <image
                href="/brand/payments/afrimoney-app.png"
                width="512"
                height="512"
                :filter="'url(#' + maskId + ')'"
            />
        </svg>
        <img
            :src="url"
            :alt="name"
            :title="name"
            :class="{ 'dark:hidden': url === '/brand/payments/afrimoney.webp' }"
            :style="{ '--ink-mark': 'url(#' + maskId + ')' }"
            width="100"
            height="32"
            loading="lazy"
            decoding="async"
        />
    </span>
</template>
<style scoped>
.payment-mark {
    display: grid;
    place-items: center;
    min-width: 0;
}
img,
.afri {
    width: 82%;
    max-width: 6.25rem;
    height: 1.875rem;
    object-fit: contain;
}
img[src$='/ekwanza.png'] {
    content: url('/brand/payments/ekwanza-compacta.png');
    max-width: 5.125rem;
}
img[src$='/paypay.png'] {
    width: 93%;
}
/* Keep the colour originals for light surfaces and canvas exports.
   On ink, preserve the counters of the solid marks and the lettering of é-Kwanza. */
:global(.dark .payment-mark) {
    mix-blend-mode: screen;
}
:global(.dark .payment-mark img) {
    filter: grayscale(1) invert(1) brightness(215%) contrast(135%);
}
:global(.dark .payment-mark img[src$='/express.svg']) {
    filter: brightness(0) invert(1);
}
:global(.dark .payment-mark img[src$='/paypay.png']) {
    filter: grayscale(1) invert(1) brightness(515%) contrast(110%);
}
:global(.dark .payment-mark img[src$='/multicaixa.svg']) {
    content: url('/brand/payments/multicaixa-white.svg');
    filter: none;
}
:global(.dark .payment-mark img[src$='/ekwanza.png']) {
    content: normal;
    width: 90%;
    max-width: 6.25rem;
    height: 2.375rem;
    filter: var(--ink-mark);
}
</style>
