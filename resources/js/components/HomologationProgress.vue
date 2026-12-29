<script setup lang="ts">
import { Check, CircleDashed } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import { onboarding } from '@/routes';
import { create as createInvoice } from '@/routes/invoices';
import { security } from '@/routes/settings';
import { show as connectionShow } from '@/routes/support/agt';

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
        return { href: security.url(), label: 'Activar dois factores' };
    }

    return {
        href: props.onConnectionPage
            ? `#${props.progress.next_step === 'association' ? 'taxpayer-association' : props.progress.next_step === 'verification' ? 'connection-check' : 'authorized-series'}`
            : `${connectionShow.url()}#${props.progress.next_step === 'association' ? 'taxpayer-association' : props.progress.next_step === 'verification' ? 'connection-check' : 'authorized-series'}`,
        label:
            props.progress.next_step === 'association'
                ? 'Rever acesso'
                : props.progress.next_step === 'verification'
                  ? 'Consultar requisitos'
                  : 'Preparar a série FT',
    };
});
</script>

<template>
    <section
        class="rounded-xl surface p-5 max-xl:p-4"
        aria-labelledby="setup-heading"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="setup-heading" class="text-[0.9375rem] font-semibold">
                Ambiente de testes
            </h2>
            <span
                class="rounded-md bg-[var(--ui-gold-wash)] px-2 py-1 text-[0.71875rem] font-semibold text-[var(--ui-gold-ink)]"
                >Homologação</span
            >
        </div>
        <ol
            class="my-4 max-xl:my-2 max-xl:[&_li]:pb-0 max-xl:[&_li]:before:hidden"
            aria-label="Progresso de configuração"
        >
            <li
                v-for="item in progress.items"
                :key="item.key"
                :class="{ 'max-xl:hidden': item.key !== progress.next_step }"
                :aria-current="
                    item.key === progress.next_step ? 'step' : undefined
                "
                class="relative flex items-start gap-3 pb-3.5 text-[0.84375rem] leading-5 before:absolute before:start-[0.588rem] before:top-5 before:bottom-0 before:w-px before:bg-[var(--ui-line)] last:pb-0 last:before:hidden"
            >
                <span
                    class="grid size-5 shrink-0 place-items-center rounded-full"
                    :class="
                        item.done
                            ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                            : item.key === progress.next_step
                              ? 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]'
                              : 'text-[var(--ui-ink-3)]'
                    "
                >
                    <Check
                        v-if="item.done"
                        class="size-3.5"
                        aria-hidden="true"
                    />
                    <span
                        v-else-if="item.key === progress.next_step"
                        aria-hidden="true"
                        class="size-2 rounded-full bg-accent-500"
                    ></span>
                    <CircleDashed v-else class="size-4" aria-hidden="true" />
                </span>
                <div>
                    <p
                        :class="
                            item.key === progress.next_step
                                ? 'font-semibold'
                                : 'font-medium text-[var(--ui-ink-2)]'
                        "
                    >
                        {{ item.label
                        }}<span class="sr-only">{{
                            item.done ? ', concluído' : ', por concluir'
                        }}</span>
                    </p>
                    <p
                        v-if="item.key === progress.next_step"
                        class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                    >
                        {{ item.detail }}
                    </p>
                </div>
            </li>
        </ol>
        <AppButton
            v-if="nextLink.href.startsWith('#')"
            external
            :href="nextLink.href"
            class="w-full max-xl:mt-1"
            >{{ nextLink.label }}</AppButton
        >
        <AppButton v-else :href="nextLink.href" class="w-full max-xl:mt-1">{{
            nextLink.label
        }}</AppButton>
        <p class="mt-3 text-xs/5 text-[var(--ui-ink-3)]">
            <template v-if="progress.ready_for_draft"
                >Use apenas uma série de homologação. Guardar um rascunho não
                emite a factura.</template
            >
            <template v-else
                >Estes passos não activam a emissão em produção.</template
            >
        </p>
    </section>
</template>
