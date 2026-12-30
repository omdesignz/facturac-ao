<script setup lang="ts">
import type { ProofKind } from '@/lib/print-preview';

defineProps<{ paper: string; logo: string; kind: ProofKind }>();
</script>
<template>
    <span
        class="page-proof"
        role="img"
        :aria-label="
            'Amostra de ' +
            kind +
            ' com o logótipo da empresa, sem valor fiscal.'
        "
    >
        <img :src="paper" class="paper" width="1488" height="2105" alt="" />
        <img :key="logo" :src="logo" class="proof-logo" alt="" />
    </span>
</template>
<style scoped>
.page-proof {
    position: relative;
    display: block;
    width: 100%;
    aspect-ratio: 210/297;
    background: #fff;
    color-scheme: light;
    box-shadow:
        0 1px 3px #16234212,
        0 6px 22px -8px #1623421a;
}
.paper {
    width: 100%;
    height: 100%;
    display: block;
}
/* A4 in mm. The v9 masthead has 10 mm margins and centres the logo
   vertically in the 45 × 18 mm PrintFormat::logoBox envelope. */
.proof-logo {
    position: absolute;
    left: calc(10 / 210 * 100%);
    top: calc(10 / 297 * 100%);
    width: calc(45 / 210 * 100%);
    height: calc(18 / 297 * 100%);
    object-fit: contain;
    object-position: left center;
    image-orientation: none;
}
@keyframes settle-logo {
    from {
        opacity: 0;
        transform: translateY(-3px) scale(0.97);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .proof-logo {
        transform-origin: left center;
        animation: settle-logo 230ms cubic-bezier(0.15, 0.83, 0.3, 1);
    }
}
</style>
