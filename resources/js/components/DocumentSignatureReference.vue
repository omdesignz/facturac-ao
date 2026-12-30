<script setup lang="ts">
defineProps<{
    reference: string;
    digest: string;
}>();
</script>

<template>
    <dl class="my-3 min-w-0 text-[11px]/4">
        <dt>Assinatura electrónica · Referência Facturac</dt>
        <dd class="font-semibold tracking-wide text-zinc-900 select-all">
            {{ reference }}
        </dd>
        <dt class="mt-1.5">SHA-256 do documento</dt>
        <dd
            class="font-mono text-[10px]/4 text-balance break-all text-zinc-800 select-all"
        >
            {{ digest }}
        </dd>
    </dl>
</template>
