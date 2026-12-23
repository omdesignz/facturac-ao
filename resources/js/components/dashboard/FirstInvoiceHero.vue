<script setup lang="ts">
import AppButton from '@/components/AppButton.vue';
import { index as importIndex } from '@/routes/imports';
import { create as invoiceCreate } from '@/routes/invoices';

/**
 * What "Hoje" shows before the first document. A chart of nothing is a line and
 * five zeros, so the panel keeps its place and its ink but shows the sun still
 * coming up over the horizon the chart will later climb from.
 */
defineProps<{ canPrepare: boolean }>();
</script>

<template>
    <section
        aria-labelledby="first-title"
        class="dark hero-ink relative isolate flex min-h-[26rem] flex-col overflow-clip rounded-2xl p-5 text-[var(--ui-ink)] sm:min-h-[27rem] sm:p-8"
    >
        <h2
            id="first-title"
            class="max-w-[16ch] text-[clamp(1.75rem,5vw,2.75rem)] leading-[1.08] font-[650] tracking-[-0.035em] text-balance text-white"
        >
            {{
                canPrepare
                    ? 'A sua primeira factura começa aqui'
                    : 'Ainda não emitiu nenhum documento'
            }}
        </h2>
        <p
            class="mt-3 max-w-[42ch] text-sm/6 text-pretty text-[var(--ui-ink-2)]"
        >
            <template v-if="canPrepare"
                >Começa como rascunho. Confira os totais e só depois a
                emita.</template
            >
            A partir da primeira factura, este espaço mostra quanto a empresa
            facturou, dia a dia.
        </p>
        <div v-if="canPrepare" class="mt-6 flex flex-wrap gap-2">
            <AppButton variant="gold" :href="invoiceCreate.url()">
                Criar factura
            </AppButton>
            <AppButton variant="outline" :href="importIndex.url()">
                Importar clientes e artigos
            </AppButton>
        </div>

        <div class="first-dawn" aria-hidden="true"><span /></div>
    </section>
</template>
