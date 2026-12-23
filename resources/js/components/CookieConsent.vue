<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Cookie } from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import { store as storeConsent } from '@/routes/cookie-consent';

const page = usePage();

const visible = computed(() => page.props.legal.cookie_consent_required);

const showChoices = ref(false);
const preferences = ref(true);
const analytics = ref(false);
const saving = ref(false);

function save(allowPreferences: boolean, allowAnalytics: boolean): void {
    if (saving.value) {
        return;
    }

    saving.value = true;
    router.post(
        storeConsent.url(),
        { preferences: allowPreferences, analytics: allowAnalytics },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                saving.value = false;
            },
        },
    );
}

/**
 * Refusing is one click, the same as accepting. Burying it behind a settings
 * panel while "accept all" sits in the open is not a real choice.
 */
function rejectAll(): void {
    save(false, false);
}

function acceptAll(): void {
    save(true, true);
}

function saveSelection(): void {
    save(preferences.value, analytics.value);
}
</script>

<template>
    <Transition
        leave-active-class="transition ease-out duration-150"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div
            v-if="visible"
            class="fixed inset-x-0 bottom-0 z-[70] p-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:p-6 sm:pb-[max(1.5rem,env(safe-area-inset-bottom))]"
            role="region"
            aria-label="Consentimento de cookies"
        >
            <div
                class="mx-auto max-h-[calc(100dvh-1rem-max(1rem,env(safe-area-inset-bottom)))] max-w-3xl overflow-y-auto overscroll-contain rounded-2xl bg-[var(--surface-raised)] p-3.5 shadow-2xl ring-1 ring-[var(--ui-line)] sm:max-h-[calc(100dvh-1.5rem-max(1.5rem,env(safe-area-inset-bottom)))] sm:p-5"
            >
                <div class="flex items-start gap-3">
                    <span
                        class="grid size-9 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700 max-sm:hidden dark:bg-accent-400/10 dark:text-accent-300"
                    >
                        <Cookie class="size-5" aria-hidden="true" />
                    </span>

                    <div class="min-w-0 flex-1">
                        <p
                            class="text-sm font-semibold text-[var(--ui-ink)] max-sm:hidden"
                        >
                            Cookies
                        </p>
                        <p
                            class="text-[0.8125rem]/5 text-[var(--ui-ink-2)] sm:mt-1 sm:text-sm/6"
                        >
                            Usamos cookies essenciais para manter a sua sessão
                            iniciada. Os restantes só com a sua autorização, e
                            nenhum é de publicidade.
                            <Link
                                href="/cookies"
                                class="font-medium text-brand-700 underline underline-offset-4 dark:text-accent-300"
                            >
                                Ler a política
                            </Link>
                        </p>

                        <div v-if="showChoices" class="mt-4 space-y-3">
                            <label
                                class="flex items-start gap-3 rounded-xl bg-[var(--ui-head)] p-3"
                            >
                                <input
                                    type="checkbox"
                                    checked
                                    disabled
                                    class="form-checkbox mt-0.5"
                                />
                                <span class="text-sm">
                                    <span
                                        class="font-medium text-[var(--ui-ink)]"
                                        >Essenciais</span
                                    >
                                    <span class="block text-[var(--ui-ink-3)]"
                                        >Sessão e segurança. Sempre
                                        activos.</span
                                    >
                                </span>
                            </label>

                            <label
                                class="flex items-start gap-3 rounded-xl bg-[var(--ui-head)] p-3"
                            >
                                <input
                                    v-model="preferences"
                                    type="checkbox"
                                    class="form-checkbox mt-0.5"
                                />
                                <span class="text-sm">
                                    <span
                                        class="font-medium text-[var(--ui-ink)]"
                                        >Preferências</span
                                    >
                                    <span class="block text-[var(--ui-ink-3)]"
                                        >Tema e barra lateral como os
                                        deixou.</span
                                    >
                                </span>
                            </label>

                            <label
                                class="flex items-start gap-3 rounded-xl bg-[var(--ui-head)] p-3"
                            >
                                <input
                                    v-model="analytics"
                                    type="checkbox"
                                    class="form-checkbox mt-0.5"
                                />
                                <span class="text-sm">
                                    <span
                                        class="font-medium text-[var(--ui-ink)]"
                                        >Análise de utilização</span
                                    >
                                    <span class="block text-[var(--ui-ink-3)]"
                                        >Ajuda-nos a perceber o que
                                        melhorar.</span
                                    >
                                </span>
                            </label>
                        </div>

                        <div
                            class="mt-3 flex flex-wrap gap-2 sm:mt-4 max-sm:[&>*]:flex-1"
                        >
                            <AppButton
                                variant="ink"
                                :disabled="saving"
                                @click="acceptAll"
                            >
                                Aceitar todos
                            </AppButton>
                            <AppButton
                                variant="outline"
                                :disabled="saving"
                                @click="rejectAll"
                            >
                                Apenas essenciais
                            </AppButton>
                            <button
                                v-if="!showChoices"
                                type="button"
                                class="tap-target rounded-xl px-4 py-2 text-sm font-medium text-[var(--ui-ink-2)] focus-ring transition hover:text-[var(--ui-ink)]"
                                @click="showChoices = true"
                            >
                                Escolher
                            </button>
                            <button
                                v-else
                                type="button"
                                :disabled="saving"
                                class="tap-target rounded-xl px-4 py-2 text-sm font-medium text-[var(--ui-ink-2)] focus-ring transition hover:text-[var(--ui-ink)] disabled:opacity-60"
                                @click="saveSelection"
                            >
                                Guardar escolha
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Transition>
</template>
