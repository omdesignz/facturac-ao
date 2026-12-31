<script setup lang="ts">
import { ArrowRight, Check } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import SetupGuideLink from '@/components/dashboard/SetupGuideLink.vue';
import SecureDocumentIllustration from '@/components/SecureDocumentIllustration.vue';
import type { SeriesOffice } from '@/components/SeriesOfficeSelect.vue';
import type { KeyState } from '@/lib/taxpayer-key';
import { onboarding } from '@/routes';
import { show as connectionShow } from '@/routes/agt/connection';
import { show as taxpayerKeys } from '@/routes/agt/taxpayer-keys';
import { show as billing } from '@/routes/billing';
import { index as establishments } from '@/routes/establishments';
import { create as createInvoice } from '@/routes/invoices';
import { security } from '@/routes/settings';

export interface SetupProgress {
    ready_establishment?: string | null;
    ready_type?: string | null;
    production_ready: boolean;
    next_step: string;
    items: { key: string; label: string; done: boolean; detail?: string }[];
}

const props = defineProps<{
    progress: SetupProgress;
    taxpayerKeyState?: KeyState | null;
    onCompanyPage?: boolean;
    onDashboard?: boolean;
    guideUrl?: string | null;
    onConnectionPage?: boolean;
    requestedOffice?: string | null;
    office?: SeriesOffice;
}>();
const keysUrl = computed(() =>
    taxpayerKeys.url({
        query: { estabelecimento: props.requestedOffice ?? undefined },
    }),
);
const expanded = computed(
    () =>
        (props.onConnectionPage || props.onDashboard) &&
        !props.progress.production_ready,
);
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
            if (props.onDashboard) {
                return {
                    title: 'Prepare a empresa para facturar',
                    detail: 'Comece pelo NIF. Confira os dados que a AGT devolver e indique onde vai emitir as facturas.',
                    label: 'Empresa e estabelecimento',
                    href: profile,
                };
            }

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
                      href: keysUrl.value,
                  }
                : {
                      title: 'Verifique a chave do representante',
                      detail: 'Veja como obter a chave no Portal do Contribuinte. A chave privada fica consigo.',
                      label: 'Obter e verificar chave',
                      href: keysUrl.value,
                  };
        case 'series':
            if (props.taxpayerKeyState === 'connected') {
                if (props.office && !props.office.number) {
                    return {
                        title: 'Identifique a agência na AGT',
                        detail:
                            'Antes de pedir uma série para «' +
                            props.office.name +
                            '», guarde o número atribuído no Portal do Contribuinte. O código interno pode ser diferente.',
                        label: 'Completar estabelecimento',
                        href: establishments.url({
                            query: { editar: props.office.id },
                        }),
                    };
                }

                return {
                    title: props.office
                        ? 'Confirme a série · ' + props.office.name
                        : 'Confirme a série do ano actual',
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
                href: keysUrl.value,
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
                detail: 'A série e a emissão exigem a aprovação de um representante autorizado para o estabelecimento.',
            };
        case 'draft':
            if (props.progress.production_ready) {
                return {
                    title: props.office
                        ? 'Já pode facturar · ' + props.office.name
                        : 'A sua empresa está pronta para facturar',
                    detail: 'Pode preparar um rascunho. A emissão só acontece depois de rever e aprovar o documento.',
                    label:
                        props.progress.ready_type &&
                        props.progress.ready_type !== 'FT'
                            ? 'Preparar ' + props.progress.ready_type
                            : 'Preparar factura',
                    href: createInvoice.url({
                        query: {
                            type: props.progress.ready_type ?? 'FT',
                            estabelecimento:
                                props.progress.ready_establishment ?? undefined,
                        },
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
        :aria-labelledby="onDashboard ? 'setup-title' : 'setup-heading'"
        :class="[
            '@container/setup wrap-anywhere',
            expanded
                ? onConnectionPage
                    ? 'border-b border-[var(--ui-hairline)] pb-6 sm:pb-8'
                    : 'border-y border-[var(--ui-hairline)] py-6 sm:py-8'
                : 'overflow-hidden rounded-xl surface',
            expanded &&
                'grid items-stretch lg:grid-cols-[minmax(0,1.3fr)_minmax(19rem,1fr)]',
        ]"
    >
        <div
            :class="
                expanded
                    ? 'flex min-w-0 flex-col items-start justify-center gap-5 pb-6 lg:pe-12 lg:pb-0'
                    : 'flex flex-wrap items-center justify-between gap-5 p-5 sm:p-6'
            "
        >
            <SecureDocumentIllustration
                v-if="expanded"
                :verified="
                    progress.items.find((step) => step.key === 'key')?.done ??
                    false
                "
                :class="
                    onDashboard
                        ? 'w-24 sm:w-32 lg:w-36'
                        : 'hidden w-40 lg:block'
                "
            />
            <div class="max-w-[36rem] min-w-0">
                <p
                    class="mb-2 flex items-center gap-2.5 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
                >
                    <span class="flex gap-0.5" aria-hidden="true">
                        <span
                            v-for="step in progress.items"
                            :key="step.key"
                            :class="[
                                'h-1.5 w-3 rounded-sm',
                                step.done
                                    ? 'bg-[var(--ui-positive)]'
                                    : step.key === progress.next_step
                                      ? 'bg-accent-400'
                                      : 'bg-[var(--ui-line-strong)]',
                            ]"
                        />
                    </span>
                    <span role="status" aria-atomic="true"
                        >{{ completed }} de {{ progress.items.length }} etapas
                        concluídas</span
                    >
                </p>
                <h2
                    :id="onDashboard ? 'setup-title' : 'setup-heading'"
                    :class="[
                        'font-[640] tracking-[-0.032em] text-balance text-[var(--ui-ink)]',
                        expanded ? 'text-[1.375rem]/7 sm:text-2xl' : 'text-xl',
                    ]"
                >
                    {{ action.title }}
                </h2>
                <p class="mt-1.5 text-sm/6 text-[var(--ui-ink-2)]">
                    {{ action.detail }}
                </p>
            </div>
            <div
                v-if="action.href || guideUrl"
                class="flex flex-wrap items-center gap-2.5 max-sm:w-full"
            >
                <AppButton
                    v-if="action.href"
                    variant="gold"
                    :external="action.href.startsWith('#')"
                    :href="action.href"
                    class="setup-advance max-sm:w-full"
                >
                    {{ action.label }}
                    <ArrowRight class="size-4 shrink-0" aria-hidden="true" />
                </AppButton>
                <SetupGuideLink
                    v-if="guideUrl"
                    :href="guideUrl"
                    class="max-sm:w-full"
                />
            </div>
        </div>
        <ol
            aria-label="Progresso de configuração"
            :class="[
                'grid min-w-0 border-[var(--ui-line)]',
                expanded
                    ? 'gap-1 border-t pt-5 lg:border-s lg:border-t-0 lg:ps-6 lg:pt-0'
                    : 'gap-3 border-t p-5 sm:px-6 @min-[34rem]/setup:grid-cols-2 @min-[51rem]/setup:grid-cols-5',
            ]"
        >
            <li
                v-for="(item, index) in progress.items"
                :key="item.key"
                :aria-current="
                    item.key === progress.next_step ? 'step' : undefined
                "
                :class="[
                    'flex min-w-0 items-start gap-2.5 text-[0.8125rem]/5',
                    expanded && 'rounded-lg px-3 py-3',
                    expanded &&
                        item.key === progress.next_step &&
                        'bg-[var(--ui-head)]',
                ]"
            >
                <span
                    aria-hidden="true"
                    :class="[
                        'grid size-[1.375rem] shrink-0 place-items-center rounded-full text-xs font-semibold tabular-nums',
                        item.done
                            ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                            : item.key === progress.next_step
                              ? 'bg-[var(--ui-ink)] text-[var(--surface-page)]'
                              : 'bg-[var(--ui-wash)] text-[var(--ui-ink-3)] ring-1 ring-[var(--ui-line-strong)] ring-inset',
                    ]"
                >
                    <Transition name="step-check">
                        <Check
                            v-if="item.done"
                            class="size-3.5"
                            :stroke-width="2.75"
                        />
                    </Transition>
                    <template v-if="!item.done">{{ index + 1 }}</template>
                </span>
                <div>
                    <p
                        :class="
                            item.key === progress.next_step
                                ? 'font-semibold text-[var(--ui-ink)]'
                                : 'font-medium text-[var(--ui-ink-2)]'
                        "
                    >
                        {{ item.label }}
                        <span class="sr-only">{{
                            item.done ? 'Concluído' : 'Pendente'
                        }}</span>
                    </p>
                    <p
                        v-if="expanded && !item.done && item.detail"
                        class="mt-0.5 text-xs/5 text-[var(--ui-ink-2)]"
                    >
                        {{ item.detail }}
                    </p>
                </div>
            </li>
        </ol>
    </section>
</template>
<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .step-check-enter-active {
        transition:
            transform 245ms cubic-bezier(0.15, 0.83, 0.3, 1.35),
            opacity 135ms ease-out;
    }
    .step-check-enter-from {
        transform: scale(0.55) rotate(-12deg);
        opacity: 0;
    }
}
@media (hover: hover) and (prefers-reduced-motion: no-preference) {
    .setup-advance svg {
        transition: transform 155ms cubic-bezier(0.2, 0.8, 0.25, 1);
    }
    .setup-advance:hover svg {
        transform: translateX(2px);
    }
}
</style>
