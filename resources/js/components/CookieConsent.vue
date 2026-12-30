<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Cookie } from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import { store as storeConsent } from '@/routes/cookie-consent';

defineProps<{ inline?: boolean; sticky?: boolean }>();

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
        leave-active-class="motion-safe:transition-opacity motion-safe:duration-150"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div
            v-if="visible"
            role="region"
            aria-label="Consentimento de cookies"
            :class="
                inline
                    ? 'consent-bar'
                    : [
                          sticky ? 'sticky' : 'fixed',
                          'pointer-events-none inset-x-0 bottom-0 z-[45] p-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:p-6',
                      ]
            "
        >
            <div
                class="consent-panel p-3.5"
                :class="{
                    'consent-float pointer-events-auto overflow-y-auto':
                        !inline,
                }"
            >
                <div class="consent-copy">
                    <Cookie
                        class="size-[1.125rem] shrink-0 max-sm:hidden"
                        aria-hidden="true"
                    />
                    <p>
                        Usamos cookies essenciais para manter a sua sessão. Os
                        restantes só com a sua autorização. Não usamos cookies
                        de publicidade.
                        <Link
                            href="/cookies"
                            class="rounded-sm whitespace-nowrap underline underline-offset-2 focus-ring"
                            >Ler a política</Link
                        >
                    </p>
                </div>
                <div v-if="showChoices" class="consent-choices">
                    <label
                        class="flex items-start gap-3 rounded-lg bg-[var(--ui-wash)] p-3"
                    >
                        <input
                            type="checkbox"
                            checked
                            disabled
                            class="form-checkbox mt-0.5"
                        />
                        <span class="text-sm">
                            <span
                                class="font-medium text-zinc-950 dark:text-white"
                                >Essenciais</span
                            >
                            <span class="block text-[var(--ui-ink-2)]"
                                >Sessão e segurança. Sempre activos.</span
                            >
                        </span>
                    </label>

                    <label
                        class="flex items-start gap-3 rounded-lg bg-[var(--ui-wash)] p-3"
                    >
                        <input
                            v-model="preferences"
                            type="checkbox"
                            class="form-checkbox mt-0.5"
                        />
                        <span class="text-sm">
                            <span
                                class="font-medium text-zinc-950 dark:text-white"
                                >Preferências</span
                            >
                            <span class="block text-[var(--ui-ink-2)]"
                                >Tema e barra lateral como os deixou.</span
                            >
                        </span>
                    </label>

                    <label
                        class="flex items-start gap-3 rounded-lg bg-[var(--ui-wash)] p-3"
                    >
                        <input
                            v-model="analytics"
                            type="checkbox"
                            class="form-checkbox mt-0.5"
                        />
                        <span class="text-sm">
                            <span
                                class="font-medium text-zinc-950 dark:text-white"
                                >Análise de utilização</span
                            >
                            <span class="block text-[var(--ui-ink-2)]"
                                >Ajuda-nos a perceber o que melhorar.</span
                            >
                        </span>
                    </label>
                </div>
                <div
                    class="consent-actions flex flex-wrap gap-2 max-sm:[&>*]:flex-1"
                >
                    <AppButton
                        variant="outline"
                        :disabled="saving"
                        @click="rejectAll"
                        >Apenas essenciais</AppButton
                    >
                    <AppButton
                        variant="outline"
                        :disabled="saving"
                        @click="acceptAll"
                        >Aceitar todos</AppButton
                    >
                    <AppButton
                        v-if="!showChoices"
                        variant="quiet"
                        :disabled="saving"
                        @click="showChoices = true"
                        >Escolher</AppButton
                    >
                    <AppButton
                        v-else
                        variant="ink"
                        :disabled="saving"
                        @click="saveSelection"
                        >Guardar escolha</AppButton
                    >
                </div>
            </div>
        </div>
    </Transition>
</template>
<style scoped>
.consent-bar {
    border-block-start: 1px solid var(--ui-line);
    background-color: var(--surface-side);
    color: var(--ui-ink);
}
.consent-panel {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem 1.5rem;
    margin-inline: auto;
    max-inline-size: 80rem;
    font-size: 0.8125rem;
    line-height: 1.55;
}
.consent-bar .consent-panel {
    padding: 1rem clamp(1.25rem, 5vw, 4rem)
        max(1rem, env(safe-area-inset-bottom));
}
.consent-float {
    max-inline-size: 45rem;
    max-block-size: calc(100dvh - 2rem - env(safe-area-inset-bottom));
    overscroll-behavior: contain;
    background-color: var(--surface-raised);
    border-radius: 0.875rem;
    box-shadow: var(
        --ui-floating-shadow,
        0 0 0 1px var(--ui-line-strong),
        0 8px 32px rgb(23 34 56/0.12)
    );
}
.consent-copy {
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
    flex: 1 1 26rem;
    color: var(--ui-ink-2);
}
.consent-choices {
    display: grid;
    gap: 0.5rem;
    flex-basis: 100%;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
}
.consent-actions {
    align-items: center;
}
.consent-actions :deep(button) {
    min-block-size: 2.5rem;
    height: auto;
    padding: 0.5rem 0.75rem;
    white-space: normal;
    line-height: 1.35;
    font-size: 0.8125rem;
}
@media (min-width: 40rem) {
    .consent-float {
        padding: 1.25rem;
    }
}
@media (max-width: 39.999rem) {
    .consent-actions {
        inline-size: 100%;
    }
    .consent-actions :deep(button) {
        min-block-size: 2.75rem;
        padding-inline: 0.375rem;
    }
    .consent-actions :deep(button:last-child) {
        flex-basis: 100%;
    }
}
@media (max-height: 30rem) {
    .sticky .consent-float {
        max-block-size: 50dvh;
    }
}
@media (max-height: 30rem) and (min-width: 32rem) and (max-width: 39.999rem) {
    .sticky .consent-actions :deep(button:last-child) {
        flex-basis: 0%;
    }
}
</style>
