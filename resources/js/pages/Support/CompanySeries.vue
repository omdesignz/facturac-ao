<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, FileStack, Link2, ShieldCheck } from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { index, repairSeries } from '@/routes/support/companies';

const states = {
    linked: {
        label: 'Associada',
        tone: 'success',
        detail: 'O pedido e a série identificam o mesmo estabelecimento.',
    },
    repairable: {
        label: 'Associação em falta',
        tone: 'warning',
        detail: 'O pedido e a autorização confirmam o estabelecimento original.',
    },
    blocked: {
        label: 'Requer análise',
        tone: 'danger',
        detail: 'Os dados não permitem confirmar uma única associação. Confira o pedido original com o representante da empresa.',
    },
    no_request: {
        label: 'Sem pedido local',
        tone: 'neutral',
        detail: 'A série já tem estabelecimento. Não existe um pedido local correspondente para associar.',
    },
} as const;

interface Series {
    id: string;
    code: string;
    type: string;
    year: number;
    establishment: string;
    site: string;
    office: string | null;
    state: keyof typeof states;
    revision: string | null;
}
const props = defineProps<{
    company: { workspace: string; id: string; name: string };
    rows: Series[];
    pending: number;
    unmatched: number;
}>();
const busy = ref<string | null>(null);
const error = ref('');

async function repair(row: Series) {
    if (busy.value || !row.revision || row.state !== 'repairable') {
        return;
    }

    if (
        !(await confirmAction({
            title: 'Repor a associação original?',
            message:
                'Associar o pedido da série ' +
                row.code +
                ' de ' +
                props.company.name +
                ' a ' +
                row.site +
                ' (' +
                row.office +
                ')? Esta acção fica registada. Os documentos e a numeração mantêm-se.',
            confirmLabel: 'Repor associação',
            tone: 'neutral',
        }))
    ) {
        return;
    }

    busy.value = row.id;
    error.value = '';
    router.patch(
        repairSeries.url([props.company.workspace, props.company.id, row.id]),
        {
            establishment: row.establishment,
            revision: row.revision,
        },
        {
            preserveScroll: true,
            onError: (errors) => {
                error.value =
                    errors.series ??
                    'Actualize a página e confira a associação.';
            },
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}
</script>

<template>
    <AppLayout>
        <Head title="Associações de séries" />
        <div class="px-4 pt-6 pb-10 sm:px-6 lg:px-8 lg:pt-7">
            <div class="page-shell space-y-5">
                <Link
                    :href="index.url()"
                    class="inline-flex items-center gap-1.5 rounded text-sm text-[var(--ui-ink-2)] hover:underline"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" /> Empresas
                    registadas
                </Link>
                <PageHeader
                    eyebrow="Séries de produção"
                    :title="company.name"
                    description="Confira o estabelecimento de cada série com os dados guardados no Facturac."
                />
                <FlashBanner />
                <p
                    v-if="error"
                    role="alert"
                    class="text-sm text-[var(--ui-critical)]"
                >
                    {{ error }}
                </p>
                <div
                    v-if="pending || unmatched"
                    class="space-y-1 border-l-2 border-amber-500 pl-4 text-sm text-[var(--ui-ink-2)]"
                    role="status"
                >
                    <p v-if="pending">
                        Pedidos sem activação concluída · {{ pending }}.
                        Confirme o estado com o representante antes de repetir
                        qualquer pedido.
                    </p>
                    <p v-if="unmatched">
                        Pedidos sem correspondência segura · {{ unmatched }}.
                        Peça ao representante que confira a autorização no
                        Portal do Contribuinte.
                    </p>
                </div>
                <ul
                    v-if="rows.length"
                    class="divide-y divide-[var(--ui-line)] border-y border-[var(--ui-line)]"
                    aria-label="Séries"
                >
                    <li
                        v-for="row in rows"
                        :key="row.id"
                        class="grid items-center gap-3 py-5 md:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)_auto] md:gap-6"
                    >
                        <div class="min-w-0 wrap-anywhere">
                            <p
                                class="text-xs text-[var(--ui-ink-3)] tabular-nums"
                            >
                                {{ row.type }} · {{ row.year }}
                            </p>
                            <h2 class="mt-1 font-semibold text-[var(--ui-ink)]">
                                {{ row.code }}
                            </h2>
                            <p class="mt-1 text-sm text-[var(--ui-ink-2)]">
                                {{ row.site
                                }}<span v-if="row.office">
                                    · {{ row.office }}</span
                                >
                            </p>
                        </div>
                        <div>
                            <StatusBadge
                                :label="states[row.state].label"
                                :tone="states[row.state].tone"
                            />
                            <p
                                class="mt-1 max-w-prose text-sm leading-5 text-[var(--ui-ink-2)]"
                            >
                                {{ states[row.state].detail }}
                            </p>
                        </div>
                        <AppButton
                            v-if="row.state === 'repairable' && row.revision"
                            variant="ink"
                            class="justify-self-start"
                            :disabled="busy !== null"
                            @click="repair(row)"
                        >
                            <Link2 class="size-4" aria-hidden="true" />{{
                                busy === row.id
                                    ? 'A repor…'
                                    : 'Repor associação'
                            }}
                        </AppButton>
                    </li>
                </ul>
                <EmptyState
                    v-else
                    :icon="FileStack"
                    title="Sem séries de produção"
                    description="As séries activadas pela empresa aparecem aqui."
                />
                <p
                    class="flex max-w-prose gap-2 text-sm leading-5 text-[var(--ui-ink-3)]"
                >
                    <ShieldCheck
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    Só é possível repor a ligação ao estabelecimento original. A
                    operação fica na auditoria e mantém a autorização, os
                    documentos e o próximo número.
                </p>
            </div>
        </div>
    </AppLayout>
</template>
