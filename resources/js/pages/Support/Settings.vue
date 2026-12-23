<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle, SlidersHorizontal } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import FormField from '@/components/FormField.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { update } from '@/routes/support/settings';

interface SettingField {
    key: string;
    label: string;
    help: string;
    multiline: boolean;
}

const props = defineProps<{
    settings: Record<string, string>;
    fields: SettingField[];
}>();

const form = useForm<Record<string, string>>({ ...props.settings });

function submit(): void {
    form.put(update.url(), { preserveScroll: true });
}
</script>

<template>
    <AppLayout>
        <Head title="Definições da plataforma" />

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="max-w-3xl space-y-6">
                <header>
                    <p class="sr-only">Interno</p>
                    <h1
                        class="text-[1.375rem] leading-[1.2] font-[650] tracking-[-0.025em] text-balance text-[var(--ui-ink)]"
                    >
                        Definições da plataforma
                    </h1>
                    <p
                        class="mt-1.5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        O que os clientes vêem na página de Ajuda e nos
                        documentos legais. Muda aqui, sem nova versão da
                        aplicação.
                    </p>
                </header>

                <form
                    class="overflow-hidden rounded-2xl surface"
                    @submit.prevent="submit"
                >
                    <div
                        class="flex items-center gap-3 border-b border-[var(--ui-line)] p-5"
                    >
                        <span
                            class="grid size-10 place-items-center rounded-xl bg-[var(--ui-well)] text-[var(--ui-ink-2)]"
                        >
                            <SlidersHorizontal
                                class="size-5"
                                aria-hidden="true"
                            />
                        </span>
                        <div>
                            <h2
                                class="text-sm font-semibold text-[var(--ui-ink)]"
                            >
                                Contactos e identidade
                            </h2>
                            <p class="text-sm text-[var(--ui-ink-3)]">
                                Deixar um campo em branco repõe o valor por
                                omissão.
                            </p>
                        </div>
                    </div>

                    <div class="space-y-5 p-5">
                        <FormField
                            v-for="field in fields"
                            :key="field.key"
                            :for="`setting-${field.key}`"
                            :label="field.label"
                            :error="form.errors[field.key]"
                        >
                            <textarea
                                v-if="field.multiline"
                                :id="`setting-${field.key}`"
                                v-model="form[field.key]"
                                rows="2"
                                class="w-full rounded-xl border-0 bg-[var(--surface-raised)] px-3 py-2.5 text-sm text-[var(--ui-ink)] ring-1 ring-[var(--ui-line)] focus-ring ring-inset"
                            />
                            <input
                                v-else
                                :id="`setting-${field.key}`"
                                v-model="form[field.key]"
                                type="text"
                                class="mt-2 w-full rounded-xl border-0 bg-[var(--surface-raised)] px-3 py-2.5 text-sm text-[var(--ui-ink)] ring-1 ring-[var(--ui-line)] focus-ring ring-inset"
                            />

                            <p class="mt-1.5 text-xs text-[var(--ui-ink-3)]">
                                {{ field.help }}
                            </p></FormField
                        >
                    </div>

                    <div
                        class="flex justify-end border-t border-[var(--ui-line)] p-5"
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
            </div>
        </div>
    </AppLayout>
</template>
