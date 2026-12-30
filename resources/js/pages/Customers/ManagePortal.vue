<script setup lang="ts">
import { Head, Link, router, useForm, useHttp } from '@inertiajs/vue3';
import {
    MessagesSquare,
    ArrowDownToLine,
    ArrowLeft,
    Check,
    CircleCheck,
    Copy,
    FileText,
    KeyRound,
    MessageSquare,
    Share2,
    ShieldCheck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import RegisterFooter from '@/components/RegisterFooter.vue';
import SelectInput from '@/components/SelectInput.vue';
import TitleBar from '@/components/TitleBar.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { index as accessPage } from '@/routes/customer-portal';
import { index as clients, show as client } from '@/routes/customers';
import {
    download,
    index,
    issue,
    revoke,
    review,
    show,
} from '@/routes/portal-management';
import type { Register } from '@/types/register';
interface Submission {
    id: string;
    client: string;
    name: string;
    title: string;
    type: string;
    reference: string;
    target: string;
    message: string | null;
    attachment: string | null;
    date: string;
    reviewed: string | null;
}
interface Keys {
    id: string;
    token: string;
    code: string;
    expires: string;
}
const props = defineProps<{
    company: string;
    companyName: string;
    canManage: boolean;
    enabled: boolean;
    hasBank: boolean;
    customer: null | { id: string; name: string; nif: string; active: boolean };
    grant: null | {
        id: string;
        expires: string;
        opened: string | null;
        allowQuotes: boolean;
        showBank: boolean;
        valid: boolean;
    };
    submissions: Register<Submission>;
    pending: number;
    all: boolean;
}>();
const generating = useHttp<Record<string, never>, Keys>({});
const action = useForm({ company: props.company, confirmed: true });
const days = ref(7);
const durations = [
    { value: 1, label: '24 horas' },
    { value: 7, label: '7 dias' },
    { value: 30, label: '30 dias' },
];
const replies = ref(false);
const bank = ref(false);
const open = ref(false);
const error = ref('');
const copied = ref('');
const sharing = ref(false);
const secret = ref<Keys | null>(null);
const address = computed(() =>
    secret.value
        ? new URL(accessPage.url(), window.location.origin).href +
          '#' +
          secret.value.token
        : '',
);
function begin() {
    days.value = 7;
    replies.value = false;
    bank.value = false;
    secret.value = null;
    error.value = '';
    copied.value = '';
    open.value = true;
}
function close() {
    if (generating.processing) {
        return;
    }

    const refresh = !!secret.value;
    secret.value = null;
    open.value = false;

    if (refresh) {
        router.reload({ only: ['grant'] });
    }
}
function clear() {
    secret.value = null;
    open.value = false;
    generating.cancel();
}
onMounted(() => {
    sharing.value = typeof navigator.share === 'function';
    window.addEventListener('pagehide', clear);
});
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', clear);
    clear();
});
async function create() {
    if (
        !props.customer ||
        generating.processing ||
        secret.value ||
        !props.canManage
    ) {
        return;
    }

    error.value = '';

    try {
        const result = await generating
            .transform(() => ({
                company: props.company,
                days: days.value,
                replace: props.grant?.id ?? null,
                show_bank: bank.value,
                allow_quotes: replies.value,
                confirmed: true,
            }))
            .submit(issue(props.customer.id), {
                onError: (errors) => {
                    error.value = String(Object.values(errors)[0]);
                },
                onHttpException: ({ status }) => {
                    error.value =
                        status === 429
                            ? 'Aguarde antes de criar outro acesso.'
                            : 'Confirme as permissões e actualize a página.';

                    return false;
                },
            });

        if (!result?.token || !result.code) {
            throw new Error();
        }

        secret.value = result;
    } catch {
        if (!error.value) {
            error.value =
                'Não conseguimos confirmar o acesso. Actualize a página antes de tentar novamente.';
        }
    } finally {
        generating.response = null;
        generating.transform(() => ({}));
    }
}
async function clipboard(kind: 'code' | 'link') {
    error.value = '';

    try {
        if (!secret.value) {
            return;
        }

        await navigator.clipboard.writeText(
            kind === 'code' ? secret.value.code : address.value,
        );
        copied.value = kind;
    } catch {
        error.value = 'Seleccione o texto e copie-o manualmente.';
    }
}
async function shareLink() {
    error.value = '';

    if (!secret.value || !navigator.share) {
        return;
    }

    try {
        await navigator.share({
            title: 'Portal do Cliente',
            text:
                props.companyName +
                ' · Consulte os seus documentos. O código de acesso segue por outro meio.',
            url: address.value,
        });
    } catch (e) {
        if (!(e instanceof DOMException && e.name === 'AbortError')) {
            error.value = 'Copie o link para o partilhar em privado.';
        }
    }
}
async function withdraw() {
    if (
        !props.customer ||
        !props.grant ||
        action.processing ||
        !(await confirmAction({
            title: 'Revogar o acesso?',
            message:
                'O link e as sessões de ' +
                props.customer.name +
                ' deixam de funcionar. Os pedidos já recebidos ficam disponíveis.',
            confirmLabel: 'Revogar acesso',
            tone: 'danger',
        }))
    ) {
        return;
    }

    action.submit(revoke([props.customer.id, props.grant.id]), {
        preserveScroll: true,
    });
}
async function mark(entry: Submission) {
    if (
        entry.reviewed ||
        action.processing ||
        !(await confirmAction({
            title: 'Marcar como conferido?',
            message:
                entry.reference +
                ' · O pedido passa ao histórico. Os saldos e documentos não serão alterados.',
            confirmLabel: 'Marcar como conferido',
        }))
    ) {
        return;
    }

    action.submit(review(entry.id), { preserveScroll: true });
}
const filterUrl = (all: boolean) =>
    props.customer
        ? show.url(props.customer.id, { query: { all: all ? 1 : 0 } })
        : index.url({ query: { all: all ? 1 : 0 } });
</script>
<template>
    <AppLayout>
        <Head title="Portal do Cliente" />
        <div class="page-shell pb-16">
            <TitleBar section="Clientes" title="Portal do Cliente">
                <template #actions>
                    <AppButton
                        :href="
                            customer ? client.url(customer.id) : clients.url()
                        "
                        ><ArrowLeft class="size-4" aria-hidden="true" />{{
                            customer ? 'Ficha do cliente' : 'Clientes'
                        }}</AppButton
                    >
                    <AppButton v-if="customer" :href="index.url()"
                        >Todos os pedidos</AppButton
                    >
                </template>
            </TitleBar>
            <div class="space-y-7 px-4 sm:px-6 lg:px-8">
                <section
                    v-if="customer"
                    class="space-y-5 border-b border-[var(--ui-line)] pb-6"
                    aria-label="Acesso"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-4"
                    >
                        <div
                            class="flex min-w-0 flex-1 basis-60 items-center gap-3"
                        >
                            <EntityAvatar size="lg" :name="customer.name" />
                            <div class="min-w-0 wrap-anywhere">
                                <h2
                                    class="text-lg font-semibold tracking-tight"
                                >
                                    {{ customer.name }}
                                </h2>
                                <p
                                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    NIF {{ customer.nif }}
                                </p>
                            </div>
                        </div>
                        <div v-if="canManage" class="flex flex-wrap gap-2">
                            <AppButton
                                v-if="grant"
                                :disabled="action.processing"
                                @click="withdraw"
                                >Revogar acesso</AppButton
                            >
                            <AppButton
                                v-if="
                                    customer.active && customer.nif && enabled
                                "
                                variant="ink"
                                :disabled="action.processing"
                                @click="begin"
                                ><KeyRound
                                    class="size-4"
                                    aria-hidden="true"
                                />{{
                                    grant ? 'Substituir acesso' : 'Criar acesso'
                                }}</AppButton
                            >
                        </div>
                    </div>
                    <div
                        v-if="grant"
                        class="grid gap-4 rounded-xl border border-[var(--ui-line)] p-4 text-sm sm:grid-cols-3 sm:p-5"
                    >
                        <div>
                            <p
                                class="mb-1.5 flex items-center gap-1.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                <ShieldCheck
                                    class="size-4"
                                    aria-hidden="true"
                                />{{
                                    grant.valid
                                        ? 'Acesso válido até'
                                        : 'Acesso indisponível'
                                }}
                            </p>
                            <p class="font-medium">
                                {{
                                    grant.valid
                                        ? grant.expires
                                        : 'Crie um novo acesso.'
                                }}
                            </p>
                        </div>
                        <div>
                            <p
                                class="mb-1.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                Última entrada
                            </p>
                            <p class="font-medium">
                                {{ grant.opened ?? 'Ainda não entrou' }}
                            </p>
                        </div>
                        <div>
                            <p
                                class="mb-1.5 text-[0.8125rem] text-[var(--ui-ink-3)]"
                            >
                                Permissões adicionais
                            </p>
                            <p class="font-medium">
                                {{
                                    [
                                        grant.showBank ? 'Dados bancários' : '',
                                        grant.allowQuotes
                                            ? 'Resposta a orçamentos'
                                            : '',
                                    ]
                                        .filter(Boolean)
                                        .join(' · ') || 'Nenhuma'
                                }}
                            </p>
                        </div>
                    </div>
                    <p
                        v-else
                        class="max-w-2xl text-sm/6 text-[var(--ui-ink-3)]"
                    >
                        <template
                            v-if="!enabled || !customer.active || !customer.nif"
                            >Confirme o perfil da empresa e os dados de um
                            cliente activo para disponibilizar o
                            portal.</template
                        >
                        <template v-else
                            >Sem acesso activo. Um administrador pode dar a este
                            cliente um link privado para consultar documentos,
                            enviar comprovativos e pedir correcções.</template
                        >
                    </p>
                </section>
                <div v-else class="max-w-2xl text-sm/6 text-[var(--ui-ink-3)]">
                    Consulte as respostas e comprovativos de todos os clientes.
                    Para partilhar ou revogar um acesso, abra a ficha do cliente
                    e escolha «Portal do Cliente».
                </div>
                <section aria-label="Respostas dos clientes">
                    <div
                        class="flex flex-wrap items-center justify-between gap-4 border-b border-[var(--ui-line)] pb-4"
                    >
                        <h2 class="text-base font-semibold">
                            Pedidos e respostas
                        </h2>
                        <div
                            class="flex items-center rounded-lg bg-[var(--ui-wash)] p-1 text-[0.8125rem]"
                        >
                            <Link
                                v-for="tab in [false, true]"
                                :key="String(tab)"
                                :href="filterUrl(tab)"
                                :aria-current="all === tab ? 'page' : undefined"
                                class="rounded-md px-3 py-1.5 font-medium focus-ring"
                                :class="
                                    all === tab
                                        ? 'bg-[var(--surface-raised)] shadow-sm'
                                        : 'text-[var(--ui-ink-3)]'
                                "
                                >{{
                                    tab
                                        ? 'Histórico'
                                        : 'Por conferir · ' + pending
                                }}</Link
                            >
                        </div>
                    </div>
                    <p
                        v-if="Object.values(action.errors)[0]"
                        role="alert"
                        class="py-2 text-sm text-red-700"
                    >
                        {{ Object.values(action.errors)[0] }}
                    </p>
                    <article
                        v-for="entry in submissions.data"
                        :key="entry.id"
                        class="flex flex-wrap items-start justify-between gap-4 border-b border-[var(--ui-line)] py-5"
                    >
                        <div class="flex min-w-0 flex-1 basis-64 gap-3">
                            <component
                                :is="
                                    entry.attachment ? FileText : MessageSquare
                                "
                                class="mt-0.5 size-[1.125rem] shrink-0 text-[var(--ui-ink-3)]"
                                aria-hidden="true"
                            />
                            <div
                                class="min-w-0 space-y-1.5 text-sm wrap-anywhere"
                            >
                                <h3 class="font-[550]">
                                    {{ entry.title }} · {{ entry.reference }}
                                </h3>
                                <p
                                    class="text-[0.8125rem] text-[var(--ui-ink-3)]"
                                >
                                    <Link
                                        v-if="!customer"
                                        class="font-medium underline-offset-2 hover:underline"
                                        :href="show.url(entry.client)"
                                        >{{ entry.name }} · </Link
                                    >{{ entry.date }}
                                </p>
                                <p
                                    v-if="entry.message"
                                    class="max-w-2xl leading-6 whitespace-pre-line"
                                >
                                    {{ entry.message }}
                                </p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <AppButton
                                v-if="entry.attachment"
                                external
                                :href="download.url(entry.id)"
                                size="sm"
                                ><ArrowDownToLine
                                    class="size-4"
                                    aria-hidden="true"
                                />Comprovativo
                                {{ entry.attachment.toUpperCase() }}</AppButton
                            >
                            <AppButton
                                v-if="!entry.reviewed"
                                size="sm"
                                :disabled="action.processing"
                                @click="mark(entry)"
                                ><Check
                                    class="size-4"
                                    aria-hidden="true"
                                />Conferir</AppButton
                            >
                            <span
                                v-else
                                class="flex items-center gap-1.5 text-xs text-[var(--ui-ink-3)]"
                                ><CircleCheck
                                    class="size-4 text-emerald-600"
                                    aria-hidden="true"
                                />Conferido em {{ entry.reviewed }}</span
                            >
                        </div>
                    </article>
                    <RegisterFooter :page="submissions" />
                    <EmptyState
                        v-if="!submissions.data.length"
                        :icon="MessagesSquare"
                        :title="
                            all
                                ? 'Ainda não há respostas.'
                                : 'Não há pedidos por conferir.'
                        "
                    />
                    <p
                        class="mt-5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    >
                        Confirme os comprovativos no banco antes de emitir
                        recibos. Conferir um pedido não altera saldos nem
                        documentos fiscais.
                    </p>
                </section>
            </div>
            <RecordDialog
                :open="open"
                :title="
                    secret
                        ? 'Partilhar acesso'
                        : grant
                          ? 'Substituir acesso'
                          : 'Criar acesso'
                "
                :eyebrow="customer?.name"
                :description="
                    secret
                        ? 'O link e o código só aparecem agora. Envie-os por canais diferentes.'
                        : 'O cliente pode consultar documentos de produção, recibos, extractos e orçamentos enviados, juntar comprovativos e pedir correcções. Os PDF já emitidos mantêm os dados bancários que neles constam.'
                "
                @close="close"
            >
                <form v-if="!secret" class="space-y-5" @submit.prevent="create">
                    <FormField label="Validade" for="duration"
                        ><SelectInput
                            id="duration"
                            v-model="days"
                            :options="durations"
                            :disabled="generating.processing"
                    /></FormField>
                    <ToggleSwitch
                        v-model="replies"
                        :disabled="generating.processing"
                        ><template #label
                            >Permitir respostas a orçamentos</template
                        ><template #description
                            >O cliente poderá aceitar ou recusar propostas
                            válidas.</template
                        ></ToggleSwitch
                    >
                    <ToggleSwitch
                        v-if="hasBank"
                        v-model="bank"
                        :disabled="generating.processing"
                        ><template #label
                            >Mostrar os dados bancários actuais no
                            portal</template
                        ><template #description
                            >Apresenta a conta e o IBAN para
                            transferência.</template
                        ></ToggleSwitch
                    >
                    <p class="text-[0.8125rem]/5 text-[var(--ui-ink-3)]">
                        {{
                            grant
                                ? 'O acesso anterior será revogado imediatamente. '
                                : ''
                        }}Apenas quem tiver o link e o código poderá entrar.
                        Nenhum convite é enviado automaticamente.
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <AppButton
                            variant="quiet"
                            :disabled="generating.processing"
                            @click="close"
                            >Cancelar</AppButton
                        ><AppButton
                            type="submit"
                            variant="ink"
                            :disabled="generating.processing"
                            >{{
                                generating.processing
                                    ? 'A criar…'
                                    : 'Confirmar e criar acesso'
                            }}</AppButton
                        >
                    </div>
                </form>
                <div v-else class="space-y-5">
                    <section class="space-y-2">
                        <h3 class="text-sm font-semibold">
                            1. Envie o link privado
                        </h3>
                        <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Copie para um email ou para uma conversa privada no
                            WhatsApp.
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <AppButton @click="clipboard('link')"
                                ><Copy class="size-4" />{{
                                    copied === 'link'
                                        ? 'Link copiado'
                                        : 'Copiar link'
                                }}</AppButton
                            >
                            <AppButton v-if="sharing" @click="shareLink"
                                ><Share2 class="size-4" />Partilhar
                                link</AppButton
                            >
                        </div>
                        <p
                            v-if="error"
                            class="rounded-lg bg-[var(--ui-wash)] p-3 text-xs wrap-anywhere select-all"
                        >
                            {{ address }}
                        </p>
                    </section>
                    <section
                        class="space-y-2 border-y border-[var(--ui-line)] py-5"
                    >
                        <h3 class="text-sm font-semibold">
                            2. Comunique o código em separado
                        </h3>
                        <div class="flex flex-wrap items-center gap-4">
                            <strong
                                class="text-2xl font-semibold tracking-[.18em] tabular-nums select-all"
                                >{{ secret.code }}</strong
                            >
                            <AppButton size="sm" @click="clipboard('code')"
                                ><Copy class="size-3.5" />{{
                                    copied === 'code'
                                        ? 'Código copiado'
                                        : 'Copiar código'
                                }}</AppButton
                            >
                        </div>
                        <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Válido até {{ secret.expires }} em Luanda.
                        </p>
                    </section>
                    <div class="flex justify-end">
                        <AppButton variant="ink" @click="close"
                            >Concluir</AppButton
                        >
                    </div>
                </div>
                <p
                    v-if="error"
                    class="mt-3 text-sm text-red-700 dark:text-red-300"
                    role="alert"
                >
                    {{ error }}
                </p>
            </RecordDialog>
        </div>
    </AppLayout>
</template>
