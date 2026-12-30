<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import AccountSettingsNav from '@/components/AccountSettingsNav.vue';
import AppButton from '@/components/AppButton.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { agentDate } from '@/lib/agents';
import { confirmAction } from '@/lib/confirm';
import { displayMoney } from '@/lib/purchases';
import { index } from '@/routes/agents';
import { decide } from '@/routes/agents/tasks';

interface QuotePreview {
    customer_name: string;
    customer_tax_identification_number: string | null;
    currency_code: string;
    days: number;
    lines: {
        description: string;
        quantity: string;
        unit_of_measure: string;
        tax_percentage: string;
        discount_percentage: string;
        gross_minor: number;
    }[];
    net_total_minor: number;
    tax_total_minor: number;
    gross_total_minor: number;
}

interface CustomerPreview {
    name: string;
    tax_identification_number: string;
    country_code: string;
}

const props = defineProps<{
    task: {
        id: string;
        application: string;
        expires: string;
    } & (
        | { ability: 'prepare_customer'; review: CustomerPreview }
        | { ability: 'prepare_quote'; review: QuotePreview }
    );
}>();
const page = usePage();
const companyName = computed(
    () =>
        page.props.currentWorkspace?.legal_entity?.legal_name ??
        page.props.currentWorkspace?.name,
);
const quote = computed(() =>
    props.task.ability === 'prepare_quote' ? props.task.review : null,
);
const action = computed(() =>
    quote.value ? 'Guardar rascunho' : 'Criar cliente',
);
const form = useForm({ decision: '', confirmed: false });

async function answer(approve: boolean): Promise<void> {
    if (form.processing) {
        return;
    }

    const accepted = await confirmAction({
        title: approve ? action.value + '?' : 'Recusar a proposta?',
        message: approve
            ? quote.value
                ? 'O orçamento fica em rascunho, sem envio ao cliente.'
                : 'A ficha ficará activa na lista de clientes, sem envio automático de documentos.'
            : 'A proposta será eliminada. Para corrigir os dados, peça uma nova proposta ao agente.',
        confirmLabel: approve ? action.value : 'Recusar proposta',
        tone: approve ? 'neutral' : 'danger',
    });

    if (accepted) {
        form.decision = approve ? 'approve' : 'reject';
        form.confirmed = true;
        form.post(decide.url(props.task.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AppLayout>
        <Head title="Rever proposta" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <AccountSettingsNav />
                <div
                    class="max-w-2xl space-y-6 text-[0.84375rem]/5 text-[var(--ui-ink-2)]"
                >
                    <Link
                        :href="index.url()"
                        class="inline-flex items-center gap-1.5 rounded text-[0.8125rem] font-medium focus-ring hover:text-[var(--ui-ink)]"
                        ><ArrowLeft
                            class="size-3.5"
                            aria-hidden="true"
                        />Agentes de IA</Link
                    >
                    <header>
                        <p
                            class="text-[0.8125rem] wrap-anywhere text-[var(--ui-ink-3)]"
                        >
                            {{ companyName }} · {{ task.application }}
                        </p>
                        <h1
                            class="mt-1 text-[1.375rem]/7 font-[650] tracking-[-0.025em] text-[var(--ui-ink)]"
                        >
                            {{
                                quote ? 'Rever orçamento' : 'Rever novo cliente'
                            }}
                        </h1>
                        <p class="mt-1.5 text-pretty">
                            Proposta válida até
                            {{ agentDate(task.expires) }} (Luanda). Confira os
                            dados antes de guardar.
                        </p>
                    </header>

                    <section
                        v-if="quote"
                        aria-label="Orçamento proposto"
                        class="rounded-xl border border-[var(--ui-line)] px-4 sm:px-5"
                    >
                        <div class="py-4">
                            <h2
                                class="text-base font-semibold wrap-anywhere text-[var(--ui-ink)]"
                            >
                                {{ quote.customer_name }}
                            </h2>
                            <p
                                v-if="quote.customer_tax_identification_number"
                                class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                NIF
                                {{ quote.customer_tax_identification_number }}
                            </p>
                            <p class="mt-2">
                                Validade de {{ quote.days }}
                                {{ quote.days === 1 ? 'dia' : 'dias' }} a partir
                                de hoje
                            </p>
                        </div>
                        <ol
                            class="divide-y divide-[var(--ui-line)] border-y border-[var(--ui-line)]"
                        >
                            <li
                                v-for="(line, i) of quote.lines"
                                :key="i"
                                class="flex flex-wrap justify-between gap-x-4 gap-y-1 py-3.5"
                            >
                                <div class="min-w-0">
                                    <h3
                                        class="font-medium wrap-anywhere text-[var(--ui-ink)]"
                                    >
                                        {{ line.description }}
                                    </h3>
                                    <p
                                        class="mt-0.5 text-[0.8125rem] text-[var(--ui-ink-3)] tabular-nums"
                                    >
                                        {{ line.quantity.replace('.', ',') }}
                                        {{ line.unit_of_measure }} · IVA
                                        {{
                                            line.tax_percentage.replace(
                                                '.',
                                                ',',
                                            )
                                        }}%<template
                                            v-if="
                                                Number(
                                                    line.discount_percentage,
                                                ) > 0
                                            "
                                        >
                                            · Desconto
                                            {{
                                                line.discount_percentage.replace(
                                                    '.',
                                                    ',',
                                                )
                                            }}%</template
                                        >
                                    </p>
                                </div>
                                <span
                                    class="font-medium text-[var(--ui-ink)] tabular-nums"
                                    >{{
                                        displayMoney(
                                            line.gross_minor,
                                            quote.currency_code,
                                        )
                                    }}</span
                                >
                            </li>
                        </ol>
                        <dl
                            class="ml-auto max-w-xs space-y-2 py-4 tabular-nums"
                        >
                            <div class="flex flex-wrap justify-between gap-2">
                                <dt>Subtotal</dt>
                                <dd>
                                    {{
                                        displayMoney(
                                            quote.net_total_minor,
                                            quote.currency_code,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div class="flex flex-wrap justify-between gap-2">
                                <dt>IVA</dt>
                                <dd>
                                    {{
                                        displayMoney(
                                            quote.tax_total_minor,
                                            quote.currency_code,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div
                                class="flex flex-wrap justify-between gap-2 border-t border-[var(--ui-line)] pt-3 text-base font-semibold text-[var(--ui-ink)]"
                            >
                                <dt>Total</dt>
                                <dd>
                                    {{
                                        displayMoney(
                                            quote.gross_total_minor,
                                            quote.currency_code,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>
                    </section>
                    <dl
                        v-else-if="task.ability === 'prepare_customer'"
                        class="divide-y divide-[var(--ui-line)] rounded-xl border border-[var(--ui-line)] px-4 sm:px-5"
                    >
                        <div class="grid gap-1 py-4 sm:grid-cols-[9rem_1fr]">
                            <dt>Nome fiscal</dt>
                            <dd
                                class="font-medium wrap-anywhere text-[var(--ui-ink)]"
                            >
                                {{ task.review.name }}
                            </dd>
                        </div>
                        <div class="grid gap-1 py-4 sm:grid-cols-[9rem_1fr]">
                            <dt>NIF</dt>
                            <dd
                                class="font-medium text-[var(--ui-ink)] tabular-nums"
                            >
                                {{ task.review.tax_identification_number }}
                            </dd>
                        </div>
                        <div class="grid gap-1 py-4 sm:grid-cols-[9rem_1fr]">
                            <dt>País</dt>
                            <dd class="font-medium text-[var(--ui-ink)]">
                                {{
                                    task.review.country_code === 'AO'
                                        ? 'Angola'
                                        : task.review.country_code
                                }}
                            </dd>
                        </div>
                    </dl>
                    <p class="text-[0.8125rem] text-pretty">
                        {{
                            quote
                                ? 'Apenas será guardado um rascunho. Não será enviado ao cliente nem comunicado à AGT.'
                                : 'O cliente ficará activo, com o envio automático de documentos desligado.'
                        }}
                    </p>
                    <p
                        v-if="form.hasErrors"
                        role="alert"
                        class="text-[var(--ui-critical)]"
                    >
                        {{ Object.values(form.errors)[0] }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <AppButton
                            :disabled="form.processing"
                            @click="answer(false)"
                            >Recusar</AppButton
                        >
                        <AppButton
                            :disabled="form.processing"
                            variant="ink"
                            @click="answer(true)"
                            >{{ action }}</AppButton
                        >
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
