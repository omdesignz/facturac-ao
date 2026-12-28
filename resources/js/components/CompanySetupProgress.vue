<script setup lang="ts">
import { Check, CircleDashed, KeyRound } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import type { KeyState } from '@/lib/taxpayer-key';
import { onboarding } from '@/routes';
import { show as connectionShow } from '@/routes/agt/connection';
import { show as taxpayerKeys } from '@/routes/agt/taxpayer-keys';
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
    taxpayerKeyState?: KeyState | null;
    onCompanyPage?: boolean;
    onConnectionPage?: boolean;
}>();
const protectedAccount = computed(() =>
    props.progress.items.some((item) => item.key === 'security' && item.done),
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
        class="rounded-2xl surface p-5 sm:p-7"
        aria-label="Configuração da empresa"
    >
        <div
            v-if="
                taxpayerKeyState &&
                !(onConnectionPage && taxpayerKeyState === 'connected')
            "
            class="flex flex-wrap items-center justify-between gap-4"
        >
            <div class="max-w-xl min-w-0">
                <p class="eyebrow text-zinc-500 dark:text-zinc-400">
                    Facturação electrónica · Produção
                </p>
                <h2 class="mt-2 flex items-center gap-2 text-lg font-semibold">
                    <KeyRound class="size-5 shrink-0" aria-hidden="true" />
                    {{
                        !protectedAccount
                            ? 'Proteja a sua conta'
                            : taxpayerKeyState === 'connected'
                              ? 'Série FT configurada'
                              : taxpayerKeyState === 'confirmed'
                                ? 'Peça a sua série de facturas'
                                : 'Ligue a empresa à AGT'
                    }}
                </h2>
                <p class="mt-1 text-sm/6 text-zinc-600 dark:text-zinc-400">
                    <template v-if="!protectedAccount"
                        >Active a autenticação de dois factores. Depois, volte
                        aqui para confirmar a chave do representante.</template
                    >
                    <template v-else-if="taxpayerKeyState === 'connected'"
                        >Veja o ano autorizado e teste a assinatura sem emitir
                        uma factura. Cada emissão requer a sua
                        aprovação.</template
                    >
                    <template v-else-if="taxpayerKeyState === 'confirmed'"
                        >A AGT confirmou a chave. Escolha o ano e aprove o
                        pedido de série para esta empresa.</template
                    >
                    <template v-else-if="taxpayerKeyState === 'proved'"
                        >A assinatura foi verificada no dispositivo. Confirme
                        agora o NIF com a AGT.</template
                    >
                    <template v-else
                        >Siga os passos para obter a chave no Portal do
                        Contribuinte. Cole-a uma vez para verificar o NIF e
                        preparar o pedido de série. A chave privada fica
                        consigo.</template
                    >
                </p>
            </div>
            <AppButton
                v-if="!protectedAccount"
                variant="gold"
                :href="security.url()"
                >Activar dois factores</AppButton
            >
            <AppButton
                v-else-if="taxpayerKeyState === 'connected'"
                variant="gold"
                :href="connectionShow.url()"
                >Ver série e simular</AppButton
            >
            <AppButton v-else variant="gold" :href="taxpayerKeys.url()">{{
                taxpayerKeyState === 'confirmed'
                    ? 'Escolher ano da série'
                    : taxpayerKeyState === 'new'
                      ? 'Obter e verificar chave'
                      : 'Verificar com a AGT'
            }}</AppButton>
        </div>
        <details
            :open="!taxpayerKeyState"
            :class="
                taxpayerKeyState &&
                !(onConnectionPage && taxpayerKeyState === 'connected')
                    ? 'mt-5 border-t border-[var(--ui-line)] pt-4'
                    : ''
            "
        >
            <summary
                class="mb-4 cursor-pointer rounded text-sm font-medium focus-ring"
            >
                Configurar o ambiente de testes (opcional)
            </summary>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="eyebrow text-zinc-500 dark:text-zinc-400">
                        Ambiente de testes
                    </p>
                    <h2 id="setup-heading" class="mt-1 text-xl font-semibold">
                        {{
                            progress.ready_for_draft
                                ? 'Pode preparar a sua factura de teste'
                                : 'Prepare uma factura de teste'
                        }}
                    </h2>
                    <p
                        class="mt-2 max-w-2xl text-sm/6 text-zinc-600 dark:text-zinc-400"
                    >
                        Ambiente de testes. Estes passos não activam a emissão
                        em produção. A homologação do software é
                        responsabilidade do produtor Facturac.
                    </p>
                </div>
                <span
                    class="rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800 dark:bg-amber-400/10 dark:text-amber-300"
                    >{{
                        taxpayerKeyState
                            ? 'Homologação'
                            : 'Produção por autorizar'
                    }}</span
                >
            </div>
            <ol
                class="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5"
                aria-label="Progresso de configuração"
            >
                <li
                    v-for="item in progress.items"
                    :key="item.key"
                    :aria-current="
                        item.key === progress.next_step ? 'step' : undefined
                    "
                    class="flex gap-3"
                >
                    <component
                        :is="item.done ? Check : CircleDashed"
                        class="mt-0.5 size-5 shrink-0"
                        :class="
                            item.done ? 'text-emerald-600' : 'text-zinc-400'
                        "
                        aria-hidden="true"
                    />
                    <div>
                        <p class="text-sm font-semibold">
                            {{ item.label
                            }}<span class="sr-only">{{
                                item.done ? ': concluído' : ': por concluir'
                            }}</span>
                        </p>
                        <p
                            class="mt-1 text-xs/5 text-zinc-500 dark:text-zinc-400"
                        >
                            {{ item.detail }}
                        </p>
                    </div>
                </li>
            </ol>
            <div
                class="mt-6 flex flex-wrap items-center gap-4 border-t border-zinc-100 pt-5 dark:border-white/10"
            >
                <AppButton
                    variant="gold"
                    size="lg"
                    external
                    v-if="nextLink.href.startsWith('#')"
                    :href="nextLink.href"
                    >{{ nextLink.label }}</AppButton
                >
                <AppButton
                    variant="gold"
                    size="lg"
                    v-else
                    :href="nextLink.href"
                    >{{ nextLink.label }}</AppButton
                >
                <p class="max-w-xl text-sm/6 text-zinc-500 dark:text-zinc-400">
                    {{
                        nextItem
                            ? `Próximo passo: ${nextItem.label.toLowerCase()}.`
                            : 'Comece pelo cliente e pelos artigos. Guardar um rascunho não emite a factura.'
                    }}
                </p>
            </div>
        </details>
    </section>
</template>
