<script setup lang="ts">
import { Check } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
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
                    produção. A homologação do software é responsabilidade do
                    produtor Facturac.
                </p>
            </div>
            <span
                class="rounded-md bg-[var(--ui-gold-wash)] px-2 py-1 text-xs font-medium text-[var(--ui-gold-ink)]"
                >Produção por autorizar</span
            >
        </div>
        <!-- The gold dot is where you are: it moves along the line as steps close. -->
        <ol
            class="mt-6 grid gap-y-0 xl:grid-cols-5"
            aria-label="Progresso de configuração"
        >
            <li
                v-for="(item, index) in progress.items"
                :key="item.key"
                :aria-current="
                    item.key === progress.next_step ? 'step' : undefined
                "
                class="relative flex gap-3 pb-5 last:pb-0 xl:block xl:pe-6 xl:pb-0"
            >
                <span
                    v-if="index < progress.items.length - 1"
                    class="absolute start-[0.6875rem] top-6 bottom-0 w-px xl:start-6 xl:end-0 xl:top-[0.6875rem] xl:bottom-auto xl:h-px xl:w-auto"
                    :class="
                        item.done
                            ? 'bg-[var(--ui-ink)]'
                            : 'bg-[var(--ui-line-strong)]'
                    "
                    aria-hidden="true"
                />
                <span
                    class="relative grid size-6 shrink-0 place-items-center rounded-full"
                    :class="
                        item.done
                            ? 'bg-[var(--ui-ink)] text-[var(--surface-raised)]'
                            : item.key === progress.next_step
                              ? 'bg-[#161616] dark:ring-1 dark:ring-white/15'
                              : 'bg-[var(--surface-raised)] shadow-[inset_0_0_0_1.5px_var(--ui-line-strong)]'
                    "
                    aria-hidden="true"
                >
                    <Check
                        v-if="item.done"
                        class="size-3.5"
                        :stroke-width="2.6"
                    />
                    <span
                        v-else-if="item.key === progress.next_step"
                        class="size-2 rounded-full bg-accent-400"
                    />
                </span>
                <div class="xl:mt-3">
                    <p
                        class="text-[0.8125rem] font-semibold"
                        :class="
                            item.done || item.key === progress.next_step
                                ? 'text-[var(--ui-ink)]'
                                : 'text-[var(--ui-ink-2)]'
                        "
                    >
                        {{ item.label
                        }}<span class="sr-only">{{
                            item.done ? ': concluído' : ': por concluir'
                        }}</span>
                    </p>
                    <p class="mt-1 text-xs/5 text-[var(--ui-ink-3)]">
                        {{ item.detail }}
                    </p>
                </div>
            </li>
        </ol>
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
