<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { Search, Check, ChevronRight, Plus } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import SearchField from '@/components/SearchField.vue';
import type { ItemOption } from '@/lib/supply';
import { options } from '@/routes/supply';

const props = defineProps<{
    company: string;
    choices: ItemOption[];
    supply?: string;
    disabled?: boolean;
}>();
const selected = defineModel<ItemOption | null>({ required: true });
defineEmits<{ create: [] }>();
const search = ref('');
const choices = ref(props.choices);
const loading = ref(false);
const error = ref('');
const request = useHttp<
    Record<string, never>,
    { company: string; options: ItemOption[] }
>({});
let sequence = 0;
let timer: ReturnType<typeof setTimeout>;
function cancel() {
    sequence++;
    clearTimeout(timer);
    request.cancel();
}
function update() {
    cancel();
    error.value = '';
    const current = sequence;
    const term = search.value.trim().slice(0, 90);

    if (!term) {
        choices.value = props.choices;
        loading.value = false;

        return;
    }

    loading.value = true;
    timer = setTimeout(async () => {
        try {
            const response = await request.submit(
                options({
                    query: {
                        company: props.company,
                        search: term,
                        supply: props.supply,
                    },
                }),
                { onHttpException: () => false },
            );

            if (current !== sequence) {
                return;
            }

            if (
                response?.company !== props.company ||
                !Array.isArray(response.options)
            ) {
                throw new Error();
            }

            choices.value = response.options;
        } catch {
            if (current === sequence) {
                error.value = 'Não foi possível procurar. Tente novamente.';
            }
        } finally {
            if (current === sequence) {
                loading.value = false;
            }

            request.response = null;
        }
    }, 260);
}
watch(search, update);
watch([() => props.company, () => props.supply, () => props.choices], () => {
    selected.value = null;
    search.value = '';
    update();
});
onBeforeUnmount(cancel);
</script>
<template>
    <div>
        <div
            v-if="selected"
            class="flex items-center gap-3 rounded-lg border border-[var(--ui-hairline)] px-3 py-2"
        >
            <Check
                class="size-4 shrink-0 text-[var(--ui-positive)]"
                aria-hidden="true"
            />
            <div class="min-w-0 flex-1 text-sm">
                <p class="font-medium wrap-anywhere">{{ selected.name }}</p>
                <p class="mt-0.5 text-xs wrap-anywhere text-[var(--ui-ink-3)]">
                    {{ selected.code || 'Só nas compras' }} ·
                    {{ selected.unit }}
                </p>
            </div>
            <AppButton
                size="sm"
                variant="quiet"
                :disabled="disabled"
                @click="selected = null"
                >Mudar</AppButton
            >
        </div>
        <template v-else>
            <SearchField
                v-model="search"
                :disabled="disabled"
                class="md:w-full!"
                label="Procurar artigo ou serviço"
                placeholder="Nome ou código do artigo"
            />
            <div
                aria-live="polite"
                :aria-busy="loading"
                class="mt-2 max-h-52 overflow-y-auto overscroll-contain rounded-lg border border-[var(--ui-hairline)] text-sm"
            >
                <p
                    v-if="loading"
                    role="status"
                    class="p-3 text-[var(--ui-ink-2)]"
                >
                    A procurar…
                </p>
                <p
                    v-else-if="error"
                    role="alert"
                    class="p-3 text-[var(--ui-critical)]"
                >
                    {{ error }}
                </p>
                <EmptyState
                    v-else-if="!choices.length"
                    :icon="Search"
                    size="inline"
                    :title="
                        supply
                            ? 'Não há artigos livres do mesmo tipo e unidade.'
                            : 'Nenhum artigo encontrado.'
                    "
                />
                <div v-else class="divide-y divide-[var(--ui-hairline)]">
                    <button
                        v-for="choice in choices"
                        :key="choice.id"
                        type="button"
                        class="flex w-full items-center gap-3 px-3 py-2.5 text-left hover:bg-[var(--ui-wash)] focus-visible:bg-[var(--ui-wash)] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent-500"
                        :disabled="disabled"
                        @click="selected = choice"
                    >
                        <span class="min-w-0 flex-1 wrap-anywhere">
                            <span class="block font-medium">{{
                                choice.name
                            }}</span>
                            <span
                                class="mt-0.5 block text-xs text-[var(--ui-ink-3)]"
                                >{{
                                    choice.target === 'supply'
                                        ? 'Compras'
                                        : 'Catálogo'
                                }}{{ choice.code ? ' · ' + choice.code : '' }} ·
                                {{
                                    choice.type === 'product'
                                        ? 'Produto'
                                        : 'Serviço'
                                }}</span
                            >
                        </span>
                        <span class="text-xs text-[var(--ui-ink-2)]">{{
                            choice.unit
                        }}</span>
                        <ChevronRight
                            class="size-3.5 shrink-0 text-[var(--ui-ink-3)]"
                            aria-hidden="true"
                        />
                    </button>
                </div>
            </div>
            <AppButton
                v-if="!supply"
                class="mt-2"
                size="sm"
                :disabled="disabled"
                @click="$emit('create')"
                ><Plus class="size-4" aria-hidden="true" />Criar só para
                compras</AppButton
            >
        </template>
    </div>
</template>
