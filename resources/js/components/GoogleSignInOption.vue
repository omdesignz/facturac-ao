<script setup lang="ts">
import AppButton from '@/components/AppButton.vue';
import GoogleMark from '@/components/GoogleMark.vue';
import { redirect as googleRedirect } from '@/routes/social/google';
</script>

<template>
    <div class="mb-5 space-y-5">
        <AppButton
            variant="outline"
            size="lg"
            external
            :href="googleRedirect.url()"
            class="access-provider w-full"
        >
            <GoogleMark />
            Continuar com Google
        </AppButton>
        <div
            class="flex items-center gap-4 text-[0.8125rem] text-[var(--ui-ink-3)]"
            aria-hidden="true"
        >
            <span class="h-px flex-1 bg-[var(--ui-line)]" />ou<span
                class="h-px flex-1 bg-[var(--ui-line)]"
            />
        </div>
    </div>
</template>
