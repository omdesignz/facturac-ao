<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ListPlus, LoaderCircle, PackageOpen } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import type { DocumentRow } from '@/lib/agt-inbox';
import { confirmAction } from '@/lib/confirm';
import { purchaseReference } from '@/lib/purchases';
import { items, suggest } from '@/routes/supply';

const props = defineProps<{ company: string; row: DocumentRow }>();
const request = useHttp<Record<string, never>, { id: string }>({});
const error = ref('');
let active = true;
onBeforeUnmount(() => {
    active = false;
    request.cancel();
});
watch(
    () => [props.company, props.row],
    () => {
        error.value = '';
        request.cancel();
    },
);
async function save() {
    const { row, company } = props;
    const hint = row.itemSuggestions;

    if (!hint || row.expense?.state !== 'imported' || request.processing) {
        return;
    }

    const id = row.expense.id;
    const current = () =>
        active &&
        company === props.company &&
        row === props.row &&
        row.expense?.state === 'imported' &&
        row.expense.id === id &&
        row.itemSuggestions === hint;

    if (
        !(await confirmAction({
            title:
                hint.count === 1
                    ? 'Guardar 1 linha para rever?'
                    : 'Guardar ' + hint.count + ' linhas para rever?',
            message:
                'A Facturac guarda descrições, quantidades e valores na despesa ' +
                purchaseReference(row) +
                '. Pode depois associar os artigos. O stock não muda.',
            confirmLabel: 'Guardar e rever',
        })) ||
        !current() ||
        request.processing
    ) {
        return;
    }

    error.value = '';

    try {
        const result = await request
            .transform(() => ({ company, token: hint.token, confirmed: true }))
            .submit(suggest(id), {
                onError: (errors) => {
                    error.value = String(
                        errors.items ?? 'Volte a consultar o documento.',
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

        if (result?.id !== id) {
            throw new Error();
        }

        if (current()) {
            router.visit(items.url(id));
        }
    } catch {
        if (current() && !error.value) {
            error.value =
                'Não foi possível guardar. Reveja os artigos da despesa antes de repetir.';
        }
    } finally {
        request.response = null;
        request.transform(() => ({}));
    }
}
</script>
<template>
    <div
        v-if="row.expense?.state === 'imported'"
        class="flex min-w-0 flex-wrap items-center gap-2"
    >
        <AppButton
            v-if="row.itemSuggestions && !row.expense.linesSaved"
            size="sm"
            :disabled="request.processing"
            @click="save"
        >
            <LoaderCircle
                v-if="request.processing"
                class="size-4 motion-safe:animate-spin"
                aria-hidden="true"
            />
            <ListPlus v-else class="size-4" aria-hidden="true" />
            Guardar linhas para rever
        </AppButton>
        <AppButton v-else size="sm" :href="items.url(row.expense.id)">
            <PackageOpen class="size-4" aria-hidden="true" />{{
                row.expense.linesSaved ? 'Rever artigos' : 'Artigos da despesa'
            }}
        </AppButton>
        <p
            v-if="error"
            role="alert"
            class="basis-full text-[0.8125rem] text-[var(--ui-warning)]"
        >
            {{ error }}
        </p>
    </div>
</template>
