<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { Bookmark, BookmarkCheck, LoaderCircle } from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import type { HistoryState } from '@/lib/agt-inbox';
import { store } from '@/routes/agt/history';

const props = defineProps<{ company: string; history: HistoryState }>();
const emit = defineEmits<{ saved: [state: HistoryState] }>();
const request = useHttp<Record<string, never>, HistoryState>({});
const error = ref('');
onBeforeUnmount(() => request.cancel());
async function save() {
    const token = props.history.token;

    if (!token || request.processing) {
        return;
    }

    error.value = '';

    try {
        const result = await request
            .transform(() => ({
                company: props.company,
                token,
                confirmed: true,
            }))
            .submit(store(), {
                onError: (errors) => {
                    error.value = String(
                        errors.token ?? 'Volte a consultar o documento.',
                    );
                },
                onHttpException: ({ status }) => {
                    error.value =
                        status === 429
                            ? 'Aguarde um minuto antes de voltar a guardar.'
                            : 'Confirme o acesso à empresa.';

                    return false;
                },
            });

        if (!result?.revision || token !== props.history.token) {
            throw new Error();
        }

        emit('saved', { ...result, changes: [] });
    } catch {
        if (!error.value) {
            error.value =
                'Não foi possível guardar. Consulte o histórico antes de repetir.';
        }
    } finally {
        request.response = null;
        request.transform(() => ({}));
    }
}
</script>
<template>
    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
        <AppButton
            v-if="history.token"
            size="sm"
            :disabled="request.processing"
            @click="save"
        >
            <LoaderCircle
                v-if="request.processing"
                class="size-4 motion-safe:animate-spin"
                aria-hidden="true"
            />
            <Bookmark v-else class="size-4" aria-hidden="true" />
            {{
                history.revision
                    ? 'Guardar nova versão'
                    : 'Guardar no histórico'
            }}
        </AppButton>
        <span
            v-else-if="history.revision"
            role="status"
            class="inline-flex items-center gap-1.5 text-[0.8125rem] text-[var(--ui-ink-2)]"
        >
            <BookmarkCheck class="size-4 shrink-0" aria-hidden="true" />
            {{
                history.changes.length
                    ? 'Versão anterior no histórico'
                    : 'No histórico'
            }}
            · {{ history.checked }}
        </span>
        <p
            v-if="error"
            role="alert"
            class="basis-full text-[0.8125rem] text-[var(--ui-warning)]"
        >
            {{ error }}
        </p>
    </div>
</template>
