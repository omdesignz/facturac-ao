<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { CreditCard, LoaderCircle, SlidersHorizontal } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import PublicFooterEditor from '@/components/PublicFooterEditor.vue';
import type { FooterConfiguration } from '@/components/PublicFooterEditor.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { update } from '@/routes/support/settings';
import { edit as wiPaySettings } from '@/routes/support/wipay';

interface SettingField {
    key: string;
    label: string;
    help: string;
    multiline: boolean;
}

const props = defineProps<{
    settings: Record<string, string>;
    fields: SettingField[];
    footer: FooterConfiguration;
    networkBases: Record<string, string>;
    paymentLimit: number;
    paymentCatalogue: FooterConfiguration['payments'];
}>();

const page = usePage();
const form = useForm<Record<string, string>>({ ...props.settings });

function submit(): void {
    form.put(update.url(), { preserveScroll: true });
}
</script>

<template>
    <AppLayout>
        <Head title="Definições da plataforma" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Plataforma"
                    title="Definições da plataforma"
                    description="Gira os contactos, as redes sociais e os meios de pagamento da página inicial."
                >
                    <template
                        v-if="page.props.auth.user?.can_manage_wipay"
                        #actions
                    >
                        <AppButton :href="wiPaySettings.url()">
                            <CreditCard class="size-4" aria-hidden="true" />
                            Pagamentos WiPay
                        </AppButton>
                    </template>
                </PageHeader>
                <form
                    class="max-w-5xl overflow-hidden rounded-2xl surface"
                    @submit.prevent="submit"
                >
                    <div
                        class="flex items-center gap-3 border-b border-zinc-100 p-5 dark:border-white/10"
                    >
                        <span
                            class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]"
                        >
                            <SlidersHorizontal
                                class="size-5"
                                aria-hidden="true"
                            />
                        </span>
                        <div>
                            <h2
                                class="text-sm font-semibold text-zinc-950 dark:text-white"
                            >
                                Contactos e identidade
                            </h2>
                            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                                Dados de apoio e informações dos documentos
                                legais.
                            </p>
                        </div>
                    </div>

                    <div
                        class="grid min-w-0 items-start gap-5 p-5 md:grid-cols-2"
                    >
                        <FormField
                            v-for="field in fields"
                            :key="field.key"
                            :class="[
                                'min-w-0',
                                field.multiline && 'md:col-span-2',
                            ]"
                            :for="`setting-${field.key}`"
                            :label="field.label"
                            :error="form.errors[field.key]"
                        >
                            <textarea
                                v-if="field.multiline"
                                :id="`setting-${field.key}`"
                                v-model="form[field.key]"
                                rows="2"
                                class="block form-input"
                                :aria-invalid="!!form.errors[field.key]"
                                :aria-describedby="'help-' + field.key"
                            />
                            <input
                                v-else
                                :id="`setting-${field.key}`"
                                v-model="form[field.key]"
                                type="text"
                                class="block form-input"
                                :aria-invalid="!!form.errors[field.key]"
                                :aria-describedby="'help-' + field.key"
                            />

                            <p
                                :id="'help-' + field.key"
                                class="mt-2 text-xs/5 text-[var(--ui-ink-3)]"
                            >
                                {{ field.help }}
                            </p></FormField
                        >
                    </div>

                    <div
                        class="flex justify-end border-t border-zinc-100 p-5 dark:border-white/10"
                    >
                        <AppButton
                            variant="ink"
                            type="submit"
                            :disabled="form.processing"
                        >
                            <LoaderCircle
                                v-if="form.processing"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />
                            Guardar definições
                        </AppButton>
                    </div>
                </form>
                <PublicFooterEditor
                    :key="footer.revision"
                    :footer="footer"
                    :network-bases="networkBases"
                    :payment-limit="paymentLimit"
                    :payment-catalogue="paymentCatalogue"
                    :whatsapp="settings.support_whatsapp"
                />
            </div>
        </div>
    </AppLayout>
</template>
