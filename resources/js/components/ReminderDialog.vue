<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    ChevronDown,
    LoaderCircle,
    Mail,
    MessageCircle,
    RefreshCw,
    Send,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FilterTabs from '@/components/FilterTabs.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import { createConfirmScope } from '@/lib/confirm';
import { displayMoney } from '@/lib/purchases';
import {
    canGoByWhatsApp,
    fetchReminderDraft,
    isSendable,
    whatsAppUrl,
} from '@/lib/reminder-draft';
import type { ReminderDraft } from '@/lib/reminder-draft';
import {
    show as showReminder,
    store as storeReminder,
    whatsapp as recordWhatsAppReminder,
} from '@/routes/debts/reminder';

const props = defineProps<{
    open: boolean;
    customer: { public_id: string; name: string } | null;
}>();

const emit = defineEmits<{ close: [] }>();
const confirmation = createConfirmScope();
const draft = ref<ReminderDraft | null>(null);
const loading = ref(false);
const failed = ref(false);
const retry = ref(0);
const expanded = ref(false);
const channel = ref<'email' | 'whatsapp'>('email');
const channels = [
    { value: 'email' as const, label: 'Email' },
    { value: 'whatsapp' as const, label: 'WhatsApp' },
];
const form = useForm({ subject: '', body: '' });
const whatsAppForm = useForm({ client_key: '' });
const asksWhetherSent = ref(false);
const question = ref<HTMLElement | null>(null);
const busy = computed(() => form.processing || whatsAppForm.processing);
const hasEmail = computed(() => isSendable(draft.value));
const hasPhone = computed(
    () => canGoByWhatsApp(draft.value) && Boolean(whatsAppForm.client_key),
);
const validBody = computed(
    () => form.body.trim().length >= 20 && form.body.length <= 4000,
);
const canSend = computed(
    () =>
        props.open && !busy.value && !asksWhetherSent.value && validBody.value,
);
const whatsAppLink = computed(() =>
    draft.value &&
    channel.value === 'whatsapp' &&
    hasPhone.value &&
    canSend.value
        ? whatsAppUrl(draft.value, form.body)
        : null,
);
const lastSent = computed(() =>
    draft.value?.last_sent_at
        ? new Intl.DateTimeFormat('pt-AO', {
              dateStyle: 'medium',
              timeZone: 'Africa/Luanda',
          }).format(new Date(draft.value.last_sent_at))
        : null,
);

/** Closing or switching customers invalidates even a response already being parsed. */
async function load(publicId: string, signal: AbortSignal): Promise<void> {
    loading.value = true;
    failed.value = false;
    expanded.value = false;
    draft.value = null;
    form.resetAndClearErrors();
    whatsAppForm.resetAndClearErrors();
    asksWhetherSent.value = false;

    try {
        const prepared = await fetchReminderDraft(
            showReminder.url(publicId),
            signal,
        );

        if (
            signal.aborted ||
            publicId !== props.customer?.public_id ||
            !props.open
        ) {
            return;
        }

        form.subject = prepared.subject;
        form.body = prepared.body;
        whatsAppForm.client_key = prepared.client_key;
        channel.value = isSendable(prepared) ? 'email' : 'whatsapp';
        draft.value = prepared;
    } catch {
        if (!signal.aborted) {
            failed.value = true;
        }
    } finally {
        if (!signal.aborted) {
            loading.value = false;
        }
    }
}

watch(
    [() => props.open, () => props.customer?.public_id, retry],
    ([open, publicId], _previous, onCleanup) => {
        if (open && publicId) {
            const controller = new AbortController();
            onCleanup(() => controller.abort());
            void load(publicId, controller.signal);
        }
    },
    { immediate: true },
);

async function close(): Promise<void> {
    if (busy.value || confirmation.pending.value) {
        return;
    }

    if (
        draft.value &&
        (form.subject !== draft.value.subject ||
            form.body !== draft.value.body) &&
        !(await confirmation.confirmAction({
            title: 'Descartar as alterações?',
            message: 'Ao fechar, perderá as alterações que fez ao lembrete.',
            confirmLabel: 'Descartar',
            cancelLabel: 'Continuar a editar',
            tone: 'danger',
        }))
    ) {
        return;
    }

    emit('close');
}

/** Opening a chat alone is never evidence that a reminder was sent. */
async function askWhetherSent(): Promise<void> {
    asksWhetherSent.value = true;
    await nextTick();
    question.value?.focus();
}

function recordWhatsApp(): void {
    if (
        !props.customer ||
        !props.open ||
        busy.value ||
        !hasPhone.value ||
        !asksWhetherSent.value
    ) {
        return;
    }

    whatsAppForm.post(recordWhatsAppReminder.url(props.customer.public_id), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}

function send(): void {
    if (
        !props.customer ||
        !canSend.value ||
        channel.value !== 'email' ||
        !hasEmail.value ||
        !form.subject.trim()
    ) {
        return;
    }

    form.post(storeReminder.url(props.customer.public_id), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <RecordDialog
        eyebrow="Lembrete de pagamento"
        :open="open"
        :title="customer?.name ?? 'Lembrete'"
        :confirmation="confirmation"
        @close="close"
    >
        <div
            v-if="loading"
            class="space-y-4 py-1 motion-safe:animate-pulse"
            role="status"
            aria-label="A preparar o lembrete"
        >
            <div class="h-16 rounded-xl bg-[var(--ui-wash)]" />
            <div class="h-4 w-2/3 rounded bg-[var(--ui-wash)]" />
            <div class="h-40 rounded-xl bg-[var(--ui-wash)]" />
        </div>

        <div
            v-else-if="failed"
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <p class="text-sm/6 text-[var(--ui-critical)]" role="alert">
                Não foi possível preparar o lembrete.
            </p>
            <AppButton @click="retry++"
                ><RefreshCw class="size-4" aria-hidden="true" />Tentar de
                novo</AppButton
            >
        </div>

        <div v-else-if="draft" class="space-y-5">
            <p
                v-if="draft.documents.length === 0"
                class="rounded-xl bg-[var(--ui-positive-wash)] p-4 text-sm/6 text-[var(--ui-positive)]"
                role="status"
            >
                Este cliente já não tem valores em atraso.
            </p>
            <p
                v-else-if="!hasPhone && !hasEmail"
                class="rounded-xl bg-[var(--ui-wash)] p-4 text-sm/6 text-[var(--ui-ink-2)]"
                role="alert"
            >
                Adicione um email ou um telemóvel à ficha do cliente para poder
                enviar o lembrete.
            </p>
            <template v-else>
                <div class="rounded-xl bg-[var(--ui-head)]">
                    <button
                        type="button"
                        class="flex w-full items-center gap-3 rounded-xl px-4 py-3 text-left focus-ring"
                        aria-controls="reminder-documents"
                        :aria-expanded="expanded"
                        @click="expanded = !expanded"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="block text-xs/5 text-[var(--ui-ink-2)]"
                                >{{ draft.documents.length }}
                                {{
                                    draft.documents.length === 1
                                        ? 'documento em atraso'
                                        : 'documentos em atraso'
                                }}</span
                            >
                            <span
                                class="block text-lg/6 font-semibold tracking-[-0.025em] [overflow-wrap:anywhere] tabular-nums"
                                >{{
                                    displayMoney(
                                        draft.total_minor,
                                        draft.currency_code,
                                    )
                                }}</span
                            >
                        </span>
                        <span
                            class="text-xs font-medium text-[var(--ui-ink-2)] max-sm:sr-only"
                            >{{ expanded ? 'Ocultar' : 'Ver documentos' }}</span
                        >
                        <ChevronDown
                            class="size-4 shrink-0 text-[var(--ui-ink-2)] motion-safe:transition-transform"
                            :class="expanded && 'rotate-180'"
                            aria-hidden="true"
                        />
                    </button>
                    <ul
                        v-show="expanded"
                        id="reminder-documents"
                        class="px-4 pb-1"
                    >
                        <li
                            v-for="document in draft.documents"
                            :key="document.document_no"
                            class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 border-t border-[var(--ui-hairline)] py-2.5 text-[0.8125rem] tabular-nums"
                        >
                            <div class="min-w-0">
                                <p class="font-medium [overflow-wrap:anywhere]">
                                    {{ document.document_no }}
                                </p>
                                <p
                                    class="mt-0.5 text-xs text-[var(--ui-ink-2)]"
                                >
                                    Venceu a
                                    {{
                                        document.due_date
                                            .split('-')
                                            .reverse()
                                            .join('/')
                                    }}
                                </p>
                            </div>
                            <span class="font-semibold">{{
                                displayMoney(
                                    document.outstanding_minor,
                                    draft.currency_code,
                                )
                            }}</span>
                        </li>
                    </ul>
                </div>
                <p v-if="lastSent" class="text-xs/5 text-[var(--ui-ink-2)]">
                    Último lembrete a {{ lastSent }}.
                </p>
                <div
                    v-if="asksWhetherSent"
                    role="group"
                    aria-labelledby="reminder-whatsapp-question"
                >
                    <p
                        ref="question"
                        id="reminder-whatsapp-question"
                        tabindex="-1"
                        class="font-semibold outline-none"
                    >
                        Enviou a mensagem no WhatsApp?
                    </p>
                    <p class="mt-1 text-sm/6 text-[var(--ui-ink-2)]">
                        Só registamos o envio depois da sua confirmação.
                    </p>
                    <p
                        v-if="whatsAppForm.errors.client_key"
                        class="mt-2 text-sm/6 text-[var(--ui-critical)]"
                        role="alert"
                    >
                        {{ whatsAppForm.errors.client_key }}
                    </p>
                    <div class="record-actions mt-5">
                        <AppButton
                            :disabled="busy"
                            @click="asksWhetherSent = false"
                            >Não enviei</AppButton
                        >
                        <AppButton
                            variant="ink"
                            :disabled="busy"
                            @click="recordWhatsApp"
                        >
                            <LoaderCircle
                                v-if="busy"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />Sim, enviei
                        </AppButton>
                    </div>
                </div>
                <div v-else class="space-y-4">
                    <FilterTabs
                        v-if="hasEmail && hasPhone"
                        v-model="channel"
                        class="border-b border-[var(--ui-hairline)]"
                        label="Canal do lembrete"
                        :options="channels"
                    />
                    <p
                        class="flex min-w-0 items-center gap-2 text-sm text-[var(--ui-ink-2)]"
                    >
                        <Mail
                            v-if="channel === 'email'"
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <MessageCircle
                            v-else
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        Para
                        <span
                            class="font-medium [overflow-wrap:anywhere] text-[var(--ui-ink)]"
                            >{{
                                channel === 'email'
                                    ? draft.to
                                    : '+' + draft.whatsapp_to
                            }}</span
                        >
                    </p>
                    <FormField
                        v-if="channel === 'email'"
                        for="reminder-subject"
                        label="Assunto"
                        :error="form.errors.subject"
                        error-id="reminder-subject-error"
                    >
                        <input
                            id="reminder-subject"
                            v-model="form.subject"
                            type="text"
                            maxlength="150"
                            class="form-input"
                            :disabled="busy"
                            :aria-invalid="
                                form.errors.subject ? 'true' : undefined
                            "
                            :aria-describedby="
                                form.errors.subject
                                    ? 'reminder-subject-error'
                                    : undefined
                            "
                        />
                    </FormField>
                    <FormField
                        for="reminder-body"
                        label="Mensagem"
                        :error="form.errors.body"
                        error-id="reminder-body-error"
                    >
                        <textarea
                            id="reminder-body"
                            v-model="form.body"
                            rows="8"
                            maxlength="4000"
                            class="form-input min-h-32 resize-y scroll-mb-28 leading-6 max-sm:max-h-[22dvh]"
                            :disabled="busy"
                            :aria-invalid="
                                form.errors.body ? 'true' : undefined
                            "
                            :aria-describedby="
                                form.errors.body
                                    ? 'reminder-body-error'
                                    : 'reminder-length'
                            "
                        />
                    </FormField>
                    <p
                        id="reminder-length"
                        class="flex items-start justify-between gap-3 text-xs/5 text-[var(--ui-ink-2)] tabular-nums"
                    >
                        <span
                            v-if="!validBody"
                            class="text-[var(--ui-critical)]"
                            >Use entre 20 e 4 000 caracteres.</span
                        >
                        <span
                            v-else-if="
                                channel === 'email' && !form.subject.trim()
                            "
                            class="text-[var(--ui-critical)]"
                            >Indique o assunto do email.</span
                        >
                        <span v-else>{{
                            channel === 'email'
                                ? 'Reveja o email antes de enviar.'
                                : 'Confirme o envio no WhatsApp.'
                        }}</span>
                        <span class="shrink-0"
                            >{{ form.body.length }} / 4 000</span
                        >
                    </p>
                    <div class="record-actions">
                        <AppButton :disabled="busy" @click="close"
                            >Cancelar</AppButton
                        >
                        <AppButton
                            v-if="channel === 'email'"
                            variant="ink"
                            :disabled="!canSend || !form.subject.trim()"
                            @click="send"
                        >
                            <LoaderCircle
                                v-if="busy"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />
                            <Send
                                v-else
                                class="size-4 max-[400px]:hidden"
                                aria-hidden="true"
                            />Enviar por email
                        </AppButton>
                        <AppButton
                            v-else-if="whatsAppLink"
                            variant="ink"
                            :href="whatsAppLink"
                            external
                            target="_blank"
                            rel="noopener noreferrer"
                            @click="askWhetherSent"
                        >
                            Abrir WhatsApp<ArrowUpRight
                                class="size-4 max-[400px]:hidden"
                                aria-hidden="true"
                            />
                        </AppButton>
                        <AppButton v-else variant="ink" disabled
                            >Abrir WhatsApp</AppButton
                        >
                    </div>
                </div>
            </template>
        </div>
    </RecordDialog>
</template>
