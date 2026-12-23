<script setup lang="ts">
import { Disclosure, DisclosureButton, DisclosurePanel } from '@headlessui/vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    BookOpen,
    ArrowRight,
    ChevronDown,
    LoaderCircle,
    Mail,
    MessageCircle,
    Phone,
} from '@lucide/vue';
import { computed } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { store as storeComplaint } from '@/routes/help/complaints';
import { index as userGuideIndex } from '@/routes/help/guide';
import type { SelectOption } from '@/types/select';

interface OwnComplaint {
    reference: string;
    subject: string;
    category_label: string;
    status: string;
    status_label: string;
    resolution: string | null;
    created_at: string | null;
    response_due_at: string;
    resolved_at: string | null;
    overdue: boolean;
}

const props = defineProps<{
    channels: {
        support_email: string;
        support_phone: string;
        support_whatsapp: string;
        support_hours: string;
        complaints_email: string;
        response_days: number;
        privacy_email: string;
    };
    consumerAuthority: { name: string; url: string; phone: string };
    categories: { value: string; label: string }[];
    contact: { name: string; email: string };
    complaints: OwnComplaint[];
    topics: { question: string; answer: string }[];
}>();

const form = useForm({
    category: 'invoicing',
    subject: '',
    body: '',
    contact_name: props.contact.name,
    contact_email: props.contact.email,
    contact_phone: '',
});

const categoryOptions = computed<SelectOption[]>(() =>
    props.categories.map((category) => ({
        value: category.value,
        label: category.label,
    })),
);

function submit(): void {
    form.post(storeComplaint.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('subject', 'body');
            form.clearErrors();
        },
    });
}

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { dateStyle: 'medium' });

function formatDate(value: string | null): string {
    return value ? dateFormatter.format(new Date(value)) : '—';
}

const statusTone: Record<string, 'success' | 'warning' | 'neutral' | 'danger'> =
    {
        open: 'warning',
        in_progress: 'warning',
        resolved: 'success',
        rejected: 'neutral',
    };

const whatsappHref = computed(
    () => `https://wa.me/${props.channels.support_whatsapp.replace(/\D/g, '')}`,
);
</script>

<template>
    <AppLayout>
        <Head title="Ajuda e reclamações" />

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Estamos cá"
                    title="Ajuda e reclamações"
                    :description="`Fale connosco pelo canal que lhe der mais jeito. Se algo correu mal, registe uma reclamação e respondemos em ${channels.response_days} dias úteis.`"
                />

                <div
                    class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_20rem]"
                >
                    <!-- Ways to reach someone come first on a phone and sit
                         alongside the questions on a wide screen. -->
                    <aside
                        class="grid gap-5 md:max-xl:grid-cols-2 xl:col-start-2 xl:row-start-1"
                        aria-label="Contactos e guia"
                    >
                        <Link
                            :href="userGuideIndex.url()"
                            class="group flex flex-col rounded-xl bg-[#141414] p-5 text-white focus-ring"
                        >
                            <span
                                class="grid size-9 place-items-center rounded-lg bg-white/10 text-accent-400"
                                ><BookOpen
                                    class="size-[1.125rem]"
                                    aria-hidden="true"
                            /></span>
                            <h2 class="mt-4 text-base font-semibold">
                                Aprenda a usar o facturac
                            </h2>
                            <p class="mt-1 text-[0.8125rem]/5 text-white/70">
                                Capítulos curtos para cada tarefa, com listas de
                                conferência e um PDF para imprimir.
                            </p>
                            <span
                                class="mt-4 inline-flex items-center gap-1.5 text-[0.8125rem] font-semibold"
                                >Abrir o guia
                                <ArrowRight
                                    class="size-3.5 transition-transform duration-150 ease-out group-hover:translate-x-0.5"
                                    aria-hidden="true"
                            /></span>
                        </Link>

                        <section class="overflow-hidden rounded-xl surface">
                            <header class="px-5 pt-4 pb-1">
                                <h2
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    Fale connosco
                                </h2>
                                <p
                                    class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    {{ channels.support_hours }}
                                </p>
                            </header>
                            <ul class="pb-2">
                                <li>
                                    <a
                                        :href="`mailto:${channels.support_email}`"
                                        class="group flex items-center gap-3 px-5 py-3 focus-ring transition-colors hover:bg-[var(--ui-head)]"
                                    >
                                        <Mail
                                            class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <span class="min-w-0"
                                            ><span
                                                class="block text-xs text-[var(--ui-ink-3)]"
                                                >Email</span
                                            ><span
                                                class="block text-sm font-medium break-words text-[var(--ui-ink)]"
                                                >{{
                                                    channels.support_email
                                                }}</span
                                            ></span
                                        >
                                    </a>
                                </li>
                                <li>
                                    <a
                                        :href="`tel:${channels.support_phone.replace(/\s/g, '')}`"
                                        class="group flex items-center gap-3 px-5 py-3 focus-ring transition-colors hover:bg-[var(--ui-head)]"
                                    >
                                        <Phone
                                            class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <span class="min-w-0"
                                            ><span
                                                class="block text-xs text-[var(--ui-ink-3)]"
                                                >Telefone</span
                                            ><span
                                                class="block text-sm font-medium break-words text-[var(--ui-ink)]"
                                                >{{
                                                    channels.support_phone
                                                }}</span
                                            ></span
                                        >
                                    </a>
                                </li>
                                <li>
                                    <a
                                        :href="whatsappHref"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="group flex items-center gap-3 px-5 py-3 focus-ring transition-colors hover:bg-[var(--ui-head)]"
                                    >
                                        <MessageCircle
                                            class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                        />
                                        <span class="min-w-0"
                                            ><span
                                                class="block text-xs text-[var(--ui-ink-3)]"
                                                >WhatsApp</span
                                            ><span
                                                class="block text-sm font-medium break-words text-[var(--ui-ink)]"
                                                >{{
                                                    channels.support_whatsapp
                                                }}</span
                                            ></span
                                        >
                                    </a>
                                </li>
                            </ul>
                        </section>
                    </aside>

                    <div
                        class="min-w-0 space-y-5 xl:col-start-1 xl:row-start-1"
                    >
                        <section
                            v-if="complaints.length > 0"
                            class="overflow-hidden rounded-xl surface"
                        >
                            <header
                                class="border-b border-[var(--ui-line)] px-5 py-4"
                            >
                                <h2
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    As suas reclamações
                                </h2>
                            </header>

                            <ul class="divide-y divide-[var(--ui-line)]">
                                <li
                                    v-for="complaint in complaints"
                                    :key="complaint.reference"
                                    class="p-5"
                                >
                                    <div
                                        class="flex flex-wrap items-center gap-3"
                                    >
                                        <span
                                            class="numeric text-sm font-semibold text-[var(--ui-ink)]"
                                        >
                                            {{ complaint.reference }}
                                        </span>
                                        <StatusBadge
                                            quiet
                                            :tone="statusTone[complaint.status]"
                                            :label="complaint.status_label"
                                        />
                                        <span
                                            v-if="complaint.overdue"
                                            class="rounded-lg bg-[var(--ui-critical-wash)] px-2 py-1 text-xs font-medium text-[var(--ui-critical)]"
                                        >
                                            Fora do prazo
                                        </span>
                                        <span
                                            class="ms-auto text-xs text-[var(--ui-ink-3)]"
                                        >
                                            {{
                                                formatDate(complaint.created_at)
                                            }}
                                        </span>
                                    </div>

                                    <p
                                        class="mt-2 text-sm font-medium text-[var(--ui-ink)]"
                                    >
                                        {{ complaint.subject }}
                                    </p>
                                    <p class="text-sm text-[var(--ui-ink-3)]">
                                        {{ complaint.category_label }} ·
                                        resposta até
                                        {{
                                            formatDate(
                                                complaint.response_due_at,
                                            )
                                        }}
                                    </p>

                                    <p
                                        v-if="complaint.resolution"
                                        class="mt-3 rounded-lg bg-[var(--ui-well)] p-3 text-sm/6 text-[var(--ui-ink-2)]"
                                    >
                                        {{ complaint.resolution }}
                                    </p>
                                </li>
                            </ul>
                        </section>

                        <section class="overflow-hidden rounded-xl surface">
                            <header
                                class="border-b border-[var(--ui-line)] px-5 py-4"
                            >
                                <h2
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    Perguntas frequentes
                                </h2>
                            </header>

                            <div class="divide-y divide-[var(--ui-line)]">
                                <Disclosure
                                    v-for="topic in topics"
                                    :key="topic.question"
                                    v-slot="{ open }"
                                >
                                    <DisclosureButton
                                        class="flex w-full items-center justify-between gap-4 px-5 py-3.5 text-start focus-ring transition-colors hover:bg-[var(--ui-head)]"
                                    >
                                        <span
                                            class="text-sm font-medium text-[var(--ui-ink)]"
                                        >
                                            {{ topic.question }}
                                        </span>
                                        <ChevronDown
                                            :class="[
                                                open ? 'rotate-180' : '',
                                                'size-4 shrink-0 text-[var(--ui-ink-3)] transition-transform',
                                            ]"
                                            aria-hidden="true"
                                        />
                                    </DisclosureButton>
                                    <DisclosurePanel
                                        class="max-w-[42rem] px-5 pb-5 text-sm/6 text-[var(--ui-ink-2)]"
                                    >
                                        {{ topic.answer }}
                                    </DisclosurePanel>
                                </Disclosure>
                            </div>
                        </section>

                        <section class="overflow-hidden rounded-xl surface">
                            <header
                                class="border-b border-[var(--ui-line)] px-5 py-4"
                            >
                                <h2
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    Registar uma reclamação
                                </h2>
                                <p
                                    class="mt-0.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    Fica registada no nosso livro de
                                    reclamações, com referência própria.
                                    Respondemos em
                                    {{ channels.response_days }} dias úteis.
                                </p>
                            </header>

                            <form
                                class="space-y-5 p-5"
                                @submit.prevent="submit"
                            >
                                <div class="grid gap-5 sm:grid-cols-2">
                                    <FormField
                                        class="sm:col-span-2"
                                        label="Assunto da reclamação"
                                        :error="form.errors.category"
                                        ><div>
                                            <SelectInput
                                                v-model="form.category"
                                                :options="categoryOptions"
                                            /></div
                                    ></FormField>

                                    <FormField
                                        class="sm:col-span-2"
                                        for="complaint-subject"
                                        label="Resumo"
                                        :error="form.errors.subject"
                                        ><input
                                            id="complaint-subject"
                                            v-model="form.subject"
                                            type="text"
                                            maxlength="150"
                                            placeholder="Ex.: a factura FT 2026/14 não foi comunicada"
                                            class="form-input"
                                    /></FormField>

                                    <FormField
                                        class="sm:col-span-2"
                                        for="complaint-body"
                                        label="O que aconteceu"
                                        :error="form.errors.body"
                                    >
                                        <textarea
                                            id="complaint-body"
                                            v-model="form.body"
                                            rows="5"
                                            maxlength="4000"
                                            placeholder="Descreva o que correu mal, quando, e o que já tentou."
                                            class="form-input [--form-rows:5]"
                                        />
                                    </FormField>

                                    <FormField
                                        for="complaint-name"
                                        label="O seu nome"
                                        :error="form.errors.contact_name"
                                        ><input
                                            id="complaint-name"
                                            v-model="form.contact_name"
                                            type="text"
                                            class="form-input"
                                    /></FormField>

                                    <FormField
                                        for="complaint-email"
                                        label="Email para resposta"
                                        :error="form.errors.contact_email"
                                        ><input
                                            id="complaint-email"
                                            v-model="form.contact_email"
                                            type="email"
                                            class="form-input"
                                    /></FormField>

                                    <FormField
                                        for="complaint-phone"
                                        label="Telefone"
                                        optional
                                        :error="form.errors.contact_phone"
                                        ><input
                                            id="complaint-phone"
                                            v-model="form.contact_phone"
                                            type="tel"
                                            class="form-input"
                                    /></FormField>
                                </div>

                                <div class="flex justify-end">
                                    <AppButton
                                        variant="gold"
                                        type="submit"
                                        :disabled="form.processing"
                                    >
                                        <LoaderCircle
                                            v-if="form.processing"
                                            class="size-4 animate-spin"
                                            aria-hidden="true"
                                        />
                                        Registar reclamação
                                    </AppButton>
                                </div>
                            </form>
                        </section>

                        <p
                            class="max-w-3xl px-1 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Se a nossa resposta não o satisfizer, pode recorrer
                            ao
                            {{ consumerAuthority.name.replace(' — ', ', ') }},
                            em
                            <a
                                :href="consumerAuthority.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-medium text-[var(--ui-ink-2)] underline decoration-[var(--ui-line-strong)] underline-offset-4 hover:text-[var(--ui-ink)]"
                                >{{
                                    consumerAuthority.url.replace(
                                        /^https?:\/\/(www\.)?/,
                                        '',
                                    )
                                }}</a
                            >
                            ou pelo {{ consumerAuthority.phone }}. Para questões
                            sobre dados pessoais, escreva para
                            <a
                                :href="`mailto:${channels.privacy_email}`"
                                class="font-medium text-[var(--ui-ink-2)] underline decoration-[var(--ui-line-strong)] underline-offset-4 hover:text-[var(--ui-ink)]"
                                >{{ channels.privacy_email }}</a
                            >
                            ou leia a
                            <Link
                                href="/privacidade"
                                class="font-medium text-[var(--ui-ink-2)] underline decoration-[var(--ui-line-strong)] underline-offset-4 hover:text-[var(--ui-ink)]"
                                >Política de Privacidade</Link
                            >.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
