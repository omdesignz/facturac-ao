<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { ScrollText } from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import { accept } from '@/routes/legal/terms';

const page = usePage();

const visible = computed(() => page.props.legal.terms_reacceptance_required);
const accepting = ref(false);

/**
 * A notice rather than a blocking dialog: new terms are worth reading, but
 * locking someone out of invoices they are legally obliged to issue is a
 * disproportionate way to ask.
 */
function acceptTerms(): void {
    if (accepting.value) {
        return;
    }

    accepting.value = true;
    router
        .optimistic<{ legal: typeof page.props.legal }>((props) => ({
            legal: { ...props.legal, terms_reacceptance_required: false },
        }))
        .post(
            accept.url(),
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    accepting.value = false;
                },
            },
        );
}
</script>

<template>
    <!-- Always in the page, so the notice is announced when it appears. -->
    <div role="status" aria-live="polite" class="contents">
        <div
            v-if="visible"
            class="flex flex-wrap items-center gap-x-4 gap-y-3 border-b border-[var(--ui-line)] bg-[var(--ui-gold-wash)] px-4 py-2.5 sm:px-6"
        >
            <ScrollText
                class="size-4 shrink-0 text-[var(--ui-gold-ink)]"
                aria-hidden="true"
            />

            <p class="text-[0.8125rem]/5 text-[var(--ui-ink)]">
                Actualizámos os Termos e Condições.
                <Link
                    href="/termos"
                    class="font-semibold underline underline-offset-4"
                >
                    Leia a nova versão
                </Link>
            </p>

            <AppButton
                variant="ink"
                size="sm"
                :disabled="accepting"
                @click="acceptTerms"
                class="ms-auto"
            >
                Aceito
            </AppButton>
        </div>
    </div>
</template>
