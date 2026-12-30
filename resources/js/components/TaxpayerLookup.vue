<script setup lang="ts">
import { useHttp, usePage } from '@inertiajs/vue3';
import { BadgeCheck, CircleAlert, LoaderCircle } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { nif as lookup } from '@/routes/agt';

interface Taxpayer {
    name: string;
    active: boolean;
    regime: string | null;
}

const props = defineProps<{
    purpose: 'company' | 'customer';
    number: string;
    country?: string;
}>();
const name = defineModel<string>('name', { required: true });
const emit = defineEmits<{
    reset: [];
    matched: [regime: string | null];
}>();
const page = usePage();
const request = useHttp<Record<string, never>, { record: Taxpayer | null }>({});
const workspace = computed(() => page.props.currentWorkspace?.public_id);
const nif = computed(() => {
    if (props.country && props.country !== 'AO') {
        return '';
    }

    const value = props.number.trim().toUpperCase();

    return props.purpose === 'company' ? value.replace(/[.\s-]/g, '') : value;
});
const placeholder = computed(() =>
    ['999999999', '9999999999', '0000000000'].includes(nif.value),
);
const eligible = computed(
    () =>
        !!workspace.value &&
        !placeholder.value &&
        /^(?:[0-9]{10}|[0-9]{9}[A-Z]{2}[0-9]{3})$/.test(nif.value),
);
const record = ref<Taxpayer | null>(null);
const state = ref<'idle' | 'pending' | 'ready' | 'failed'>('idle');
const company = computed(() => props.purpose === 'company');
const incomplete = computed(() => company.value && !record.value?.regime);
let timer: ReturnType<typeof setTimeout>;
let sequence = 0;
let filled = '';

function cancel(): void {
    sequence++;
    clearTimeout(timer);
    request.cancel();
}

function applyName(): void {
    if (record.value) {
        filled = record.value.name;
        name.value = filled;
    }
}

async function check(): Promise<void> {
    if (!eligible.value) {
        return;
    }

    cancel();
    const current = sequence;
    const intent = {
        workspace: workspace.value,
        purpose: props.purpose,
        nif: nif.value,
    };
    state.value = 'pending';
    record.value = null;

    try {
        const response = await request
            .transform(() => intent)
            .submit(lookup(), {
                headers: { Accept: 'application/json' },
                onHttpException: () => false,
                onNetworkError: () => false,
            });

        if (
            sequence !== current ||
            intent.nif !== nif.value ||
            intent.workspace !== workspace.value
        ) {
            return;
        }

        if (!response?.record) {
            state.value = 'failed';

            return;
        }

        record.value = response.record;
        state.value = 'ready';

        if (!name.value.trim()) {
            applyName();
        }

        if (company.value) {
            emit('matched', record.value.active ? record.value.regime : null);
        }
    } catch {
        if (sequence === current) {
            state.value = 'failed';
        }
    }
}

watch([nif, workspace], () => {
    cancel();

    if (filled && name.value === filled) {
        name.value = '';
    }

    filled = '';
    record.value = null;
    state.value = 'idle';
    emit('reset');

    if (eligible.value) {
        state.value = 'pending';
        timer = setTimeout(check, 550);
    }
});
onBeforeUnmount(cancel);
</script>

<template>
    <div
        v-if="eligible || (company && placeholder)"
        aria-live="polite"
        class="text-sm/5"
    >
        <p
            v-if="company && placeholder"
            class="flex items-start gap-2 text-amber-800 dark:text-amber-300"
        >
            <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            Um número genérico não identifica a empresa. Use o NIF próprio ou o
            BI do titular.
        </p>
        <p
            v-else-if="state === 'pending'"
            class="flex items-center gap-2 text-zinc-600 dark:text-zinc-300"
        >
            <LoaderCircle aria-hidden="true" class="size-4 animate-spin" /> A
            consultar o NIF na AGT…
        </p>
        <div
            v-else-if="record"
            class="flex items-start gap-2 rounded-xl p-3"
            :class="
                !record.active || incomplete
                    ? 'bg-amber-50 text-amber-900 dark:bg-amber-400/10 dark:text-amber-200'
                    : 'bg-emerald-50 text-emerald-900 dark:bg-emerald-400/10 dark:text-emerald-200'
            "
        >
            <component
                :is="!record.active || incomplete ? CircleAlert : BadgeCheck"
                aria-hidden="true"
                class="mt-0.5 size-4 shrink-0"
            />
            <div class="min-w-0 space-y-1">
                <p class="font-medium break-words">AGT · {{ record.name }}</p>
                <p v-if="!record.active">
                    O NIF não consta como activo. Confira o cadastro no Portal
                    do Contribuinte antes de continuar.
                </p>
                <p v-else-if="incomplete">
                    A AGT não indicou um regime de IVA reconhecido. Consulte o
                    cadastro e seleccione o regime manualmente.
                </p>
                <p v-else>
                    {{
                        company
                            ? 'NIF activo. Confira o nome e confirme o regime de IVA abaixo.'
                            : 'NIF activo. Confira o nome antes de guardar.'
                    }}
                </p>
                <button
                    v-if="name !== record.name"
                    type="button"
                    class="font-semibold underline underline-offset-2"
                    @click="applyName"
                >
                    Usar o nome da AGT
                </button>
            </div>
        </div>
        <div v-else class="flex flex-wrap items-center gap-2">
            <p
                v-if="state === 'failed'"
                class="text-zinc-600 dark:text-zinc-300"
            >
                Não foi possível confirmar o NIF na AGT.
                <template v-if="company">
                    Confira o NIF ou BI e preencha o nome e o regime de IVA
                    conforme o cadastro fiscal. Pode guardar o perfil.
                    Voltaremos a consultar a AGT.
                </template>
                <template v-else
                    >Confira o número ou preencha os dados
                    manualmente.</template
                >
            </p>
            <button
                type="button"
                class="font-semibold text-brand-700 underline underline-offset-2 dark:text-brand-300"
                @click="check"
            >
                {{
                    state === 'failed'
                        ? 'Tentar novamente'
                        : 'Consultar NIF na AGT'
                }}
            </button>
        </div>
    </div>
</template>
