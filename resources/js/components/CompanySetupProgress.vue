<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import StepLine from '@/components/StepLine.vue';
import type { Step } from '@/components/StepLine.vue';
import { onboarding } from '@/routes';
import { show as connectionShow } from '@/routes/agt/connection';
import { create as createInvoice } from '@/routes/invoices';
import { security } from '@/routes/settings';

export interface SetupProgress {
    ready_for_draft: boolean;
    environment: string;
    production_ready: boolean;
    next_step: string;
    items: { key: string; label: string; detail: string; done: boolean }[];
}

const props = defineProps<{
    progress: SetupProgress;
    onCompanyPage?: boolean;
    onConnectionPage?: boolean;
}>();
const steps = computed<Step[]>(() =>
    props.progress.items.map((item) => ({
        key: item.key,
        label: item.label,
        detail: item.detail,
        state: item.done
            ? 'complete'
            : item.key === props.progress.next_step
              ? 'current'
              : 'upcoming',
    })),
);
const nextItem = computed(() =>
    props.progress.items.find((item) => item.key === props.progress.next_step),
);
const nextLink = computed(() => {
    if (props.progress.next_step === 'permission') {
        return {
            href: '#setup-heading',
            label: 'Contacte o administrador da empresa',
        };
    }

    if (props.progress.ready_for_draft) {
        return {
            href: createInvoice.url(),
            label: 'Preparar primeira factura de teste',
        };
    }

    if (props.progress.next_step === 'company') {
        return {
            href: props.onCompanyPage ? '#company-profile' : onboarding.url(),
            label: 'Completar dados da empresa',
        };
    }

    if (props.progress.next_step === 'security') {
        return { href: security.url(), label: 'Proteger a minha conta' };
    }

    return {
        href: props.onConnectionPage
            ? `#${props.progress.next_step === 'association' ? 'taxpayer-association' : props.progress.next_step === 'verification' ? 'connection-check' : 'authorized-series'}`
            : `${connectionShow.url()}#${props.progress.next_step === 'association' ? 'taxpayer-association' : props.progress.next_step === 'verification' ? 'connection-check' : 'authorized-series'}`,
        label:
            props.progress.next_step === 'association'
                ? 'Preparar o meu acesso'
                : props.progress.next_step === 'verification'
                  ? 'Verificar o meu acesso'
                  : 'Preparar a série FT',
    };
});
</script>

<template>
    <section
        class="rounded-xl surface p-5 sm:p-6"
        aria-labelledby="setup-heading"
    >
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="eyebrow text-[var(--ui-ink-3)]">
                    Da empresa à primeira factura
                </p>
                <h2
                    id="setup-heading"
                    class="mt-1 text-lg font-semibold tracking-[-0.015em]"
                >
                    {{
                        progress.ready_for_draft
                            ? 'Pode preparar a sua factura de teste'
                            : 'Vamos preparar a sua empresa'
                    }}
                </h2>
                <p class="mt-2 max-w-2xl text-sm/6 text-[var(--ui-ink-2)]">
                    Ambiente de testes. Estes passos não activam a emissão em
                    produção. O software já está certificado pela AGT, não
                    precisa de o homologar.
                </p>
            </div>
            <span
                class="rounded-md bg-[var(--ui-gold-wash)] px-2 py-1 text-xs font-medium text-[var(--ui-gold-ink)]"
                >Produção por autorizar</span
            >
        </div>
        <StepLine
            class="mt-6"
            :steps="steps"
            label="Progresso de configuração"
        />
        <div
            class="mt-6 flex flex-wrap items-center gap-4 border-t border-[var(--ui-line)] pt-5"
        >
            <AppButton
                variant="gold"
                size="lg"
                external
                v-if="nextLink.href.startsWith('#')"
                :href="nextLink.href"
                >{{ nextLink.label }}</AppButton
            >
            <AppButton variant="gold" size="lg" v-else :href="nextLink.href">{{
                nextLink.label
            }}</AppButton>
            <p class="max-w-xl text-sm/6 text-[var(--ui-ink-3)]">
                {{
                    nextItem
                        ? `Próximo passo: ${nextItem.label.toLowerCase()}.`
                        : 'Comece pelo cliente e pelos artigos. Guardar um rascunho não emite a factura.'
                }}
            </p>
        </div>
    </section>
</template>
