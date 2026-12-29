<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Clock3, TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import { plural } from '@/lib/plural';
import { show as billing } from '@/routes/billing';

const page = usePage();
const access = computed(() => page.props.subscriptionAccess);
const usage = computed(() => access.value?.document_usage);
const showUsage = computed(
    () =>
        page.component !== 'Dashboard' &&
        page.component !== 'Billing/Show' &&
        usage.value?.limit != null &&
        (usage.value.near_limit ||
            usage.value.remaining === 0 ||
            page.component === 'Invoices/Create'),
);
const feature = computed(() => {
    const modules: Record<string, string> = {
        'Stock/Index': 'inventory',
        'Recurring/Index': 'recurring',
        'Analytics/Export': 'reports',
        'TransportDocuments/Index': 'transport',
        'TransportDocuments/Form': 'transport',
        'Pos/Registers/Index': 'pos',
        'Pos/Sessions/Show': 'pos',
    };

    return modules[page.component];
});
const locked = computed(
    () => !!feature.value && access.value?.features[feature.value] === false,
);
const canBuy = computed(
    () =>
        !locked.value &&
        usage.value?.remaining === 0 &&
        usage.value.packs_available &&
        access.value?.features.invoicing &&
        ['owner', 'administrator'].includes(
            page.props.currentWorkspace?.role ?? '',
        ),
);
const visible = computed(
    () =>
        access.value &&
        (access.value.status !== 'active' || locked.value || showUsage.value),
);
function formatDate(value: string | null): string {
    return value
        ? new Intl.DateTimeFormat('pt-AO', {
              dateStyle: 'medium',
              timeZone: 'Africa/Luanda',
          }).format(new Date(value))
        : '';
}
</script>

<template>
    <aside
        v-if="visible"
        aria-label="Acesso da assinatura"
        class="flex flex-wrap items-center gap-2.5 border-b border-[var(--ui-line)] bg-[var(--ui-head)] px-4 py-2 text-[0.8125rem]/5 text-[var(--ui-ink-2)] sm:px-6 lg:px-8"
    >
        <Clock3
            v-if="access?.status === 'trial'"
            class="size-4 shrink-0 text-[var(--ui-gold-ink)]"
            aria-hidden="true"
        />
        <TriangleAlert
            v-else-if="showUsage && usage?.near_limit && !locked"
            class="size-4 shrink-0 text-[var(--ui-gold-ink)]"
            aria-hidden="true"
        />
        <span
            v-else
            class="size-2 shrink-0 rounded-full bg-accent-400"
            aria-hidden="true"
        />
        <p v-if="access?.status === 'trial'" class="min-w-0 flex-1">
            Experiência gratuita<span v-if="access.trial_ends_at">
                até
                <strong
                    class="font-semibold whitespace-nowrap text-[var(--ui-ink)]"
                    >{{ formatDate(access.trial_ends_at) }}</strong
                ></span
            >.
        </p>
        <p v-else-if="locked" class="min-w-0 flex-1">
            O plano {{ access?.plan_name ?? 'actual' }} não inclui novas
            operações neste módulo. Os registos existentes continuam
            disponíveis.
        </p>
        <p v-else-if="showUsage && usage" role="status" class="min-w-0 flex-1">
            <template v-if="usage.remaining === 0">
                Atingiu o limite mensal de emissão em produção. Pode guardar
                rascunhos. A empresa pode
                <template v-if="usage.packs_available"
                    >comprar documentos extra ou</template
                >
                voltar a emitir em {{ formatDate(usage.resets_at) }}.
            </template>
            <template v-else-if="usage.near_limit && usage.remaining !== null">
                <strong>Perto do limite mensal.</strong>
                {{ usage.remaining === 1 ? 'Resta' : 'Restam' }}
                {{
                    plural(
                        usage.remaining,
                        'documento fiscal',
                        'documentos fiscais',
                    )
                }}
                para emitir em produção até {{ formatDate(usage.resets_at) }}.
            </template>
            <template v-else>
                Este mês, a empresa emitiu
                <strong class="numeric"
                    >{{ usage.used.toLocaleString('pt-AO') }} de
                    {{ usage.limit?.toLocaleString('pt-AO') }}</strong
                >
                {{
                    usage.limit === 1
                        ? 'documento fiscal'
                        : 'documentos fiscais'
                }}
                em produção.
            </template>
        </p>
        <p v-else class="min-w-0 flex-1">
            Assinatura sem período activo. Consulte os documentos e exporte o
            SAF-T. Escolha um plano para retomar a emissão e as funcionalidades
            pagas.
        </p>
        <AppButton
            :variant="access?.status === 'trial' ? 'outline' : 'ink'"
            size="sm"
            :href="canBuy ? billing.url() + '#documentos-extra' : billing.url()"
            >{{ canBuy ? 'Comprar documentos' : 'Ver planos' }}</AppButton
        >
    </aside>
</template>
