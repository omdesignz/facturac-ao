<script setup lang="ts">
import { Check, CircleDashed } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import type { KeyState } from '@/lib/taxpayer-key';
import { onboarding } from '@/routes';
import { show as connectionShow } from '@/routes/agt/connection';
import { show as taxpayerKeys } from '@/routes/agt/taxpayer-keys';
import { show as billing } from '@/routes/billing';
import { create as createInvoice } from '@/routes/invoices';
import { security } from '@/routes/settings';

export interface SetupProgress {
    ready_type?: string | null;
    production_ready: boolean;
    next_step: string;
    items: { key: string; label: string; done: boolean }[];
}

const props = defineProps<{
    progress: SetupProgress;
    taxpayerKeyState?: KeyState | null;
    onCompanyPage?: boolean;
    onConnectionPage?: boolean;
}>();
const completed = computed(
    () => props.progress.items.filter((item) => item.done).length,
);
const action = computed(() => {
    const profile = props.onCompanyPage
        ? '#company-profile'
        : onboarding.url() + '#company-profile';

    switch (props.progress.next_step) {
        case 'company':
        case 'office':
            return {
                title: 'Confirme os dados da empresa',
                detail: 'Indique o NIF, a actividade e a morada da sede.',
                label: 'Completar dados da empresa',
                href: profile,
            };
        case 'security':
            return {
                title: 'Proteja a sua conta',
                detail: 'Active a autenticação em dois passos para poder aprovar pedidos e facturas.',
                label: 'Activar dois factores',
                href: security.url(),
            };
        case 'key':
            return props.taxpayerKeyState === 'proved'
                ? {
                      title: 'Confirme a chave com a AGT',
                      detail: 'A chave já foi verificada neste dispositivo. Falta confirmar o NIF com a AGT.',
                      label: 'Verificar com a AGT',
                      href: taxpayerKeys.url(),
                  }
                : {
                      title: 'Verifique a chave do representante',
                      detail: 'Veja como obter a chave no Portal do Contribuinte. A chave privada fica consigo.',
                      label: 'Obter e verificar chave',
                      href: taxpayerKeys.url(),
                  };
        case 'series':
            if (props.taxpayerKeyState === 'connected') {
                return {
                    title: 'Confirme a série do ano actual',
                    detail: 'Para emitir agora, precisa de uma série do tipo pretendido, válida para este ano e com números disponíveis.',
                    label: props.onConnectionPage
                        ? 'Ver séries'
                        : 'Ver séries e assinatura',
                    href: props.onConnectionPage
                        ? '#authorized-series'
                        : connectionShow.url(),
                };
            }

            return {
                title: 'Peça a sua série de facturas',
                detail: 'Escolha o ano e aprove o pedido. O pedido de série não emite facturas.',
                label: 'Escolher ano da série',
                href: taxpayerKeys.url(),
            };
        case 'billing':
            return {
                title: 'Active um plano com facturação',
                detail: 'Escolha um plano ou use um código de dias grátis para continuar.',
                label: 'Ver planos e códigos',
                href: billing.url(),
            };
        case 'permission':
            return {
                title: 'Aprovação do representante',
                detail: 'O proprietário ou administrador da empresa pode gerir a ligação e aprovar a emissão.',
            };
        case 'draft':
            if (props.progress.production_ready) {
                return {
                    title: 'A sua empresa está pronta para facturar',
                    detail: 'Pode preparar um rascunho. A emissão só acontece depois de rever e aprovar o documento.',
                    label:
                        props.progress.ready_type &&
                        props.progress.ready_type !== 'FT'
                            ? 'Preparar ' + props.progress.ready_type
                            : 'Preparar factura',
                    href: createInvoice.url({
                        query: { type: props.progress.ready_type ?? 'FT' },
                    }),
                };
            }
    }

    return {
        title: 'Emissão temporariamente indisponível',
        detail: 'A ligação de produção não está disponível. Volte a consultar esta página mais tarde.',
    };
});
</script>

<template>
    <section
        aria-labelledby="setup-heading"
        class="rounded-2xl surface p-5 sm:p-7"
    >
        <div class="flex flex-wrap items-center justify-between gap-5">
            <div class="max-w-2xl">
                <p class="eyebrow text-zinc-500 dark:text-zinc-400">
                    {{ completed }} de {{ progress.items.length }} etapas
                    concluídas
                </p>
                <h2 id="setup-heading" class="mt-2 text-xl font-semibold">
                    {{ action.title }}
                </h2>
                <p class="mt-1 text-sm/6 text-zinc-600 dark:text-zinc-400">
                    {{ action.detail }}
                </p>
            </div>
            <AppButton
                v-if="action.href"
                variant="gold"
                :external="action.href.startsWith('#')"
                :href="action.href"
                >{{ action.label }}</AppButton
            >
        </div>
        <ol
            class="mt-5 grid gap-3 border-t border-[var(--ui-line)] pt-5 sm:grid-cols-2 xl:grid-cols-5"
            aria-label="Progresso de configuração"
        >
            <li
                v-for="item in progress.items"
                :key="item.key"
                :aria-current="
                    item.key === progress.next_step ? 'step' : undefined
                "
                class="flex items-start gap-2 text-sm font-medium"
            >
                <component
                    :is="item.done ? Check : CircleDashed"
                    class="size-5 shrink-0"
                    :class="
                        item.done
                            ? 'text-emerald-600 dark:text-emerald-400'
                            : 'text-zinc-400'
                    "
                    aria-hidden="true"
                />
                {{ item.label
                }}<span class="sr-only">{{
                    item.done ? 'Concluído' : 'Pendente'
                }}</span>
            </li>
        </ol>
    </section>
</template>
