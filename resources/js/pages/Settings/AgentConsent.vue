<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowRight, ShieldCheck } from '@lucide/vue';
import { computed, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import SelectInput from '@/components/SelectInput.vue';
import type { AgentCompany, AgentPermission } from '@/lib/agents';
import { decide, index } from '@/routes/agents';

const props = defineProps<{
    company: AgentCompany | null;
    application: string;
    destination: string;
    challenge: string;
    recognised: boolean;
    options: AgentPermission[];
}>();
const groups = [
    {
        mode: 'read',
        title: 'Consultar',
        description: 'O agente poderá ler estes dados nas suas conversas.',
    },
    {
        mode: 'review',
        title: 'Preparar para revisão',
        description:
            'A proposta fica à sua espera na Facturac durante 24 horas.',
    },
    {
        mode: 'draft',
        title: 'Guardar directamente',
        description:
            'Autorize apenas se quiser dispensar a revisão de cada rascunho.',
    },
];
const sections = computed(() =>
    groups
        .map((group) => ({
            ...group,
            items: props.options.filter((item) => item.mode === group.mode),
        }))
        .filter((group) => group.items.length),
);
const duration = [7, 30, 90].map((days) => ({
    value: days,
    label: days + ' dias',
}));
const form = useForm({
    decision: 'deny',
    challenge: props.challenge,
    days: 30,
    abilities: [] as string[],
    allow_drafts: false,
    trust_callback: false,
});

const destinationLabel = computed(() =>
    props.recognised ? new URL(props.destination).origin : props.destination,
);
const canConnect = computed(
    () => props.company !== null && props.options.length > 0,
);
const needsDraftApproval = computed(() =>
    form.abilities.includes('create_quote_draft'),
);
const needsQuoteAccess = computed(
    () =>
        (needsDraftApproval.value ||
            form.abilities.includes('prepare_quote')) &&
        !['find_customers', 'find_catalogue_items'].every((name) =>
            form.abilities.includes(name),
        ),
);
const ready = computed(
    () =>
        canConnect.value &&
        form.abilities.length > 0 &&
        !needsQuoteAccess.value &&
        (!needsDraftApproval.value || form.allow_drafts) &&
        (props.recognised || form.trust_callback),
);
watch(needsDraftApproval, () => {
    form.allow_drafts = false;
});

function addQuoteAccess(): void {
    form.abilities = [
        ...new Set([
            ...form.abilities,
            'find_customers',
            'find_catalogue_items',
        ]),
    ];
}

function submit(decision: 'allow' | 'deny'): void {
    if (form.processing || (decision === 'allow' && !ready.value)) {
        return;
    }

    form.decision = decision;
    form.post(decide.url(), { preserveScroll: true });
}
</script>

<template>
    <main
        class="min-h-dvh bg-[var(--surface-page)] px-4 py-6 text-[0.84375rem]/5 text-[var(--ui-ink-2)] sm:px-7 sm:py-10"
    >
        <Head title="Autorizar ligação" />
        <div class="mx-auto max-w-[58rem]">
            <BrandWordmark class="w-32" />
            <header class="mt-8 border-b border-[var(--ui-line)] pb-5">
                <h1
                    class="text-[1.5rem]/8 font-[650] tracking-[-0.03em] wrap-anywhere text-[var(--ui-ink)] sm:text-[1.75rem]"
                >
                    Ligar {{ application }} à Facturac
                </h1>
                <p v-if="company" class="mt-2 wrap-anywhere">
                    <strong class="font-medium text-[var(--ui-ink)]">{{
                        company.name
                    }}</strong>
                    · NIF {{ company.nif }}
                </p>
                <p v-if="canConnect" class="mt-1 text-pretty">
                    Seleccione o acesso que pretende dar a esta aplicação. Pode
                    revogá-lo a qualquer momento em Agentes de IA.
                </p>
            </header>

            <form
                class="grid min-w-0 items-start gap-6 pt-6 md:grid-cols-[minmax(0,1fr)_18rem] md:gap-9 lg:gap-14"
                @submit.prevent
            >
                <div v-if="canConnect" class="space-y-7">
                    <fieldset
                        v-for="group in sections"
                        :key="group.mode"
                        :disabled="form.processing"
                        class="min-w-0"
                    >
                        <legend
                            class="text-base font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                        >
                            {{ group.title }}
                        </legend>
                        <p
                            class="mt-0.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                        >
                            {{ group.description }}
                        </p>
                        <div
                            class="mt-3 divide-y divide-[var(--ui-line)] overflow-hidden rounded-xl border border-[var(--ui-line)]"
                        >
                            <label
                                v-for="item in group.items"
                                :key="item.value"
                                class="flex cursor-pointer items-start gap-3 px-3.5 py-3 hover:bg-[var(--ui-wash)] has-checked:bg-blue-50/60 sm:px-4 dark:has-checked:bg-blue-500/10"
                            >
                                <input
                                    v-model="form.abilities"
                                    class="form-checkbox mt-0.5 shrink-0 checked:border-blue-600! checked:bg-blue-600! dark:checked:border-blue-500! dark:checked:bg-blue-500!"
                                    type="checkbox"
                                    :value="item.value"
                                />
                                <span>
                                    <span
                                        class="block font-medium text-[var(--ui-ink)]"
                                        >{{ item.label }}</span
                                    >
                                    <span
                                        class="mt-0.5 block text-[0.8125rem] text-pretty text-[var(--ui-ink-3)]"
                                        >{{ item.detail }}</span
                                    >
                                </span>
                            </label>
                        </div>
                    </fieldset>
                </div>
                <p
                    v-else
                    class="rounded-xl bg-[var(--ui-wash)] p-4"
                    role="status"
                >
                    Esta empresa ainda não pode ligar um agente. Confirme a
                    configuração da empresa e se o plano inclui integrações.
                </p>
                <aside
                    class="min-w-0 rounded-xl border border-[var(--ui-line)] bg-[var(--surface-raised)] p-4 sm:p-5 md:sticky md:top-5"
                >
                    <h2
                        class="flex items-center gap-2 text-sm font-semibold text-[var(--ui-ink)]"
                    >
                        <ShieldCheck class="size-4" aria-hidden="true" />Resumo
                        da ligação
                    </h2>
                    <div class="mt-4">
                        <p class="text-xs font-medium text-[var(--ui-ink-3)]">
                            Destino após a autorização
                        </p>
                        <bdi
                            dir="ltr"
                            class="mt-1 block font-mono text-xs/5 wrap-anywhere text-[var(--ui-ink)]"
                            >{{ destinationLabel }}</bdi
                        >
                    </div>
                    <template v-if="canConnect">
                        <div
                            class="mt-4 flex flex-wrap items-center justify-between gap-2"
                        >
                            <label
                                for="agent-expiry"
                                class="font-medium text-[var(--ui-ink)]"
                                >Validade</label
                            >
                            <SelectInput
                                id="agent-expiry"
                                v-model="form.days"
                                :disabled="form.processing"
                                :options="duration"
                                class="w-28"
                            />
                        </div>
                        <p
                            class="mt-3 text-[0.8125rem] font-medium"
                            aria-live="polite"
                        >
                            {{
                                form.abilities.length === 0
                                    ? 'Nenhuma permissão seleccionada'
                                    : form.abilities.length === 1
                                      ? '1 permissão seleccionada'
                                      : form.abilities.length +
                                        ' permissões seleccionadas'
                            }}
                        </p>
                        <p
                            class="mt-2 text-xs/5 text-pretty text-[var(--ui-ink-3)]"
                        >
                            O agente recebe os dados que autorizar segundo as
                            condições do respectivo serviço. Não pode emitir
                            documentos, decidir na AGT, pagar, movimentar stock
                            ou convidar pessoas.
                        </p>
                        <div
                            v-if="needsQuoteAccess"
                            class="mt-3 rounded-lg bg-[var(--ui-wash)] p-3 text-[0.8125rem]"
                            role="status"
                        >
                            <p>
                                Para preparar orçamentos é necessário consultar
                                os clientes e o catálogo.
                            </p>
                            <button
                                type="button"
                                class="mt-2 rounded text-left font-semibold text-blue-700 focus-ring hover:underline dark:text-blue-400"
                                :disabled="form.processing"
                                @click="addQuoteAccess"
                            >
                                Incluir Clientes e Catálogo
                            </button>
                        </div>
                        <label
                            v-if="needsDraftApproval"
                            class="mt-4 flex cursor-pointer items-start gap-2.5 text-[0.8125rem] font-medium text-[var(--ui-ink)]"
                        >
                            <input
                                v-model="form.allow_drafts"
                                :disabled="form.processing"
                                type="checkbox"
                                class="form-checkbox mt-0.5 shrink-0 checked:border-blue-600! checked:bg-blue-600!"
                            />
                            Autorizo a criação de rascunhos de orçamento sem
                            revisão prévia.
                        </label>
                        <label
                            v-if="!recognised"
                            class="mt-4 flex cursor-pointer items-start gap-2.5 text-[0.8125rem] font-medium text-[var(--ui-ink)]"
                        >
                            <input
                                v-model="form.trust_callback"
                                :disabled="form.processing"
                                type="checkbox"
                                class="form-checkbox mt-0.5 shrink-0 checked:border-blue-600! checked:bg-blue-600!"
                            />
                            Reconheço e confio no destino acima. A Facturac não
                            verificou esta aplicação.
                        </label>
                    </template>
                    <p
                        v-if="form.hasErrors"
                        role="alert"
                        class="mt-3 text-[var(--ui-critical)]"
                    >
                        {{ Object.values(form.errors)[0] }}
                    </p>
                    <div
                        class="mt-5 space-y-2 border-t border-[var(--ui-line)] pt-4"
                    >
                        <AppButton
                            v-if="canConnect"
                            variant="ink"
                            class="w-full"
                            :disabled="!ready || form.processing"
                            @click="submit('allow')"
                            >Autorizar ligação
                            <ArrowRight class="size-4" aria-hidden="true"
                        /></AppButton>
                        <AppButton
                            variant="outline"
                            class="w-full"
                            :disabled="form.processing"
                            @click="submit('deny')"
                            >Recusar</AppButton
                        >
                        <a
                            v-if="!recognised || !canConnect"
                            :href="index.url()"
                            class="block rounded py-1 text-center text-xs focus-ring hover:underline"
                            >Ficar na Facturac</a
                        >
                    </div>
                </aside>
            </form>
        </div>
    </main>
</template>
