<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    Building2,
    Check,
    CircleAlert,
    LoaderCircle,
    Mail,
    Store,
    UserPlus,
    UsersRound,
} from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EntityAvatar from '@/components/EntityAvatar.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction, createConfirmScope } from '@/lib/confirm';
import { plural } from '@/lib/plural';
import { announceSeries } from '@/lib/production-series';
import { index as establishments } from '@/routes/establishments';
import { update } from '@/routes/representatives';
import { cancel, invite, revoke } from '@/routes/team';

interface Person {
    id: string;
    name: string;
    email: string;
    role: string;
    eligible: boolean;
    is_me: boolean;
    removable: boolean;
}
interface Site {
    id: string;
    name: string;
    code: string;
    active: boolean;
    head: boolean;
    version: number;
    restricted: boolean;
    members: string[];
}
interface Invitation {
    id: string;
    email: string;
    expires: string;
}

const props = defineProps<{
    company: string;
    workspace: { id: string; name: string };
    sites: Site[];
    selectedSite: string | null;
    members: Person[];
    canInvite: boolean;
    invitations: Invitation[];
}>();
const active = computed(() =>
    props.members.filter((person) => person.eligible),
);
const locations = computed(() =>
    props.sites.map((site) => ({
        ...site,
        people: site.restricted
            ? active.value.filter((person) => site.members.includes(person.id))
            : active.value,
    })),
);
const editing = ref<Site | null>(null);
const inviting = ref(false);
const confirmation = createConfirmScope();
const selection = useForm({
    mode: 'company',
    members: [] as string[],
    version: 0,
});
const invitation = useForm({
    workspace: props.workspace.id,
    email: '',
    confirm_admin: false,
});
const removal = useForm<{ access?: string }>({});
const selected = computed(() =>
    active.value.filter((person) => selection.members.includes(person.id)),
);
const excludesMe = computed(
    () =>
        selection.mode === 'selected' &&
        !selected.value.some((person) => person.is_me),
);

function edit(site: Site): void {
    editing.value = site;
    selection.clearErrors();
    selection.defaults({
        version: site.version,
        mode: site.restricted ? 'selected' : 'company',
        members: active.value
            .filter((person) => site.members.includes(person.id))
            .map((person) => person.id),
    });
    selection.reset();
}

function setMode(mode: string): void {
    selection.mode = mode;
    selection.clearErrors('members');
}

async function save(): Promise<void> {
    const site = editing.value;

    if (!site || selection.processing) {
        return;
    }

    if (
        selection.mode === 'company' &&
        site.restricted &&
        !(await confirmation.confirmAction({
            title: 'Usar a equipa da empresa?',
            message:
                'Todos os proprietários e administradores elegíveis, incluindo os que entrarem no futuro, poderão aprovar operações em ' +
                site.name +
                '.',
            confirmLabel: 'Usar equipa da empresa',
        }))
    ) {
        return;
    }

    selection
        .transform((data) => ({
            ...data,
            members: data.mode === 'company' ? [] : data.members,
        }))
        .put(update.url(site.id), {
            preserveScroll: true,
            onSuccess: () => {
                editing.value = null;
                announceSeries(props.company);
            },
        });
}

async function dismiss(): Promise<void> {
    if (selection.processing || invitation.processing) {
        return;
    }

    if (
        (editing.value ? selection.isDirty : invitation.isDirty) &&
        !(await confirmation.confirmAction({
            title: 'Descartar alterações?',
            message: 'As alterações ainda não foram guardadas.',
            confirmLabel: 'Descartar',
            cancelLabel: 'Continuar a editar',
        }))
    ) {
        return;
    }

    editing.value = null;
    inviting.value = false;
}

function openInvite(): void {
    invitation.resetAndClearErrors();
    inviting.value = true;
}

function send(): void {
    invitation.post(invite.url(), {
        preserveScroll: true,
        onSuccess: () => {
            inviting.value = false;
            invitation.reset();
        },
    });
}

async function cancelInvite(row: Invitation): Promise<void> {
    if (
        await confirmAction({
            title: 'Cancelar convite?',
            message:
                'A ligação enviada para ' +
                row.email +
                ' deixará de funcionar.',
            confirmLabel: 'Cancelar convite',
            cancelLabel: 'Manter convite',
            tone: 'danger',
        })
    ) {
        removal.delete(cancel.url(row.id), { preserveScroll: true });
    }
}

async function remove(person: Person): Promise<void> {
    const empty = locations.value.filter(
        (site) =>
            site.restricted &&
            site.people.length === 1 &&
            site.people[0].id === person.id,
    );
    const warning = empty.length
        ? ' Sem outro representante, as aprovações ficam bloqueadas em ' +
          empty.map((site) => site.name).join(', ') +
          '.'
        : '';

    if (
        await confirmAction({
            title: 'Revogar acesso à empresa?',
            message:
                person.name +
                ' (' +
                person.email +
                ') perderá o acesso à empresa e aos estabelecimentos. As ligações a agentes e integrações sob a sua responsabilidade serão revogadas.' +
                warning,
            confirmLabel: 'Revogar acesso',
            tone: 'danger',
        })
    ) {
        removal.delete(revoke.url(person.id), {
            preserveScroll: true,
            onSuccess: () => announceSeries(props.company),
        });
    }
}

onMounted(() => {
    const site = props.sites.find((row) => row.id === props.selectedSite);

    if (site) {
        edit(site);
    }
});
</script>

<template>
    <AppLayout>
        <Head title="Representantes" />
        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div
                class="mx-auto max-w-[60rem] text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
            >
                <FlashBanner />
                <Link
                    :href="establishments.url()"
                    class="mb-5 inline-flex items-center gap-1.5 rounded font-medium text-[var(--ui-ink-3)] focus-ring hover:text-[var(--ui-ink)]"
                >
                    <ArrowLeft class="size-3.5" aria-hidden="true" />
                    Estabelecimentos
                </Link>
                <header
                    class="flex flex-wrap items-start justify-between gap-4"
                >
                    <div class="min-w-0 flex-1 basis-[22rem]">
                        <h1
                            class="text-[1.5rem]/8 font-[650] tracking-[-0.03em] text-[var(--ui-ink)]"
                        >
                            Representantes
                        </h1>
                        <p class="mt-1.5 max-w-[32rem] text-sm/5 text-pretty">
                            Escolha quem pode pedir séries à AGT e aprovar
                            documentos em cada estabelecimento.
                        </p>
                    </div>
                    <AppButton
                        v-if="canInvite"
                        variant="ink"
                        @click="openInvite"
                        ><UserPlus class="size-4" aria-hidden="true" />Convidar
                        administrador</AppButton
                    >
                </header>

                <section aria-labelledby="sites" class="mt-9">
                    <div class="mb-3 flex items-center justify-between gap-4">
                        <h2
                            id="sites"
                            class="text-[0.9375rem]/6 font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                        >
                            Estabelecimentos
                        </h2>
                        <span class="truncate text-[var(--ui-ink-3)]">{{
                            workspace.name
                        }}</span>
                    </div>
                    <ul
                        class="divide-y divide-[var(--ui-line)] rounded-xl border border-[var(--ui-line)]"
                    >
                        <li
                            v-for="site in locations"
                            :key="site.id"
                            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-3 px-4 py-4 sm:px-5 md:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)_auto]"
                        >
                            <div class="flex min-w-0 items-center gap-3">
                                <span
                                    class="grid size-9 shrink-0 place-items-center rounded-lg border border-[var(--ui-line)] bg-[var(--ui-wash)]"
                                >
                                    <component
                                        :is="site.head ? Building2 : Store"
                                        class="size-[1.125rem]"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div class="min-w-0">
                                    <h3
                                        class="text-sm/5 font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                    >
                                        {{ site.name }}
                                    </h3>
                                    <span class="text-[var(--ui-ink-3)]"
                                        >{{ site.code
                                        }}{{
                                            !site.active ? ' · Inactivo' : ''
                                        }}</span
                                    >
                                </div>
                            </div>
                            <div
                                class="flex min-w-0 items-center gap-2.5 max-md:col-span-2 max-md:row-start-2"
                            >
                                <template v-if="site.restricted">
                                    <div
                                        v-if="site.people.length"
                                        class="flex -space-x-1.5"
                                    >
                                        <EntityAvatar
                                            v-for="person in site.people.slice(
                                                0,
                                                3,
                                            )"
                                            :key="person.id"
                                            :name="person.name"
                                            size="sm"
                                            class="ring-2 ring-[var(--surface-raised)]"
                                        />
                                    </div>
                                    <p
                                        v-if="site.people.length"
                                        class="min-w-0"
                                    >
                                        <span
                                            class="block truncate font-medium text-[var(--ui-ink)]"
                                            >{{
                                                site.people.length <= 2
                                                    ? site.people
                                                          .map(
                                                              (person) =>
                                                                  person.name,
                                                          )
                                                          .join(', ')
                                                    : plural(
                                                          site.people.length,
                                                          'representante',
                                                          'representantes',
                                                      )
                                            }}</span
                                        >
                                        <span class="text-[var(--ui-ink-3)]"
                                            >Selecção individual</span
                                        >
                                    </p>
                                    <span
                                        v-else
                                        class="flex items-center gap-2 font-medium text-[var(--ui-warning)]"
                                        ><CircleAlert
                                            class="size-4 shrink-0"
                                            aria-hidden="true"
                                        />Sem representante disponível</span
                                    >
                                </template>
                                <template v-else
                                    ><UsersRound
                                        class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />Equipa da empresa</template
                                >
                            </div>
                            <AppButton
                                size="sm"
                                :aria-label="
                                    'Gerir representantes de ' + site.name
                                "
                                @click="edit(site)"
                                >Gerir</AppButton
                            >
                        </li>
                    </ul>
                    <p
                        class="mt-3 max-w-2xl text-pretty text-[var(--ui-ink-3)]"
                    >
                        Por defeito, podem aprovar todos os proprietários e
                        administradores com email confirmado e autenticação em
                        dois passos. A assinatura continua a exigir a chave
                        verificada da empresa. Esta escolha aplica-se a FT, FR,
                        TV, NC, ND, RG e GF. As guias de transporte mantêm as
                        permissões habituais.
                    </p>
                </section>

                <section class="mt-9" aria-labelledby="team">
                    <h2
                        id="team"
                        class="border-b border-[var(--ui-line)] pb-3 text-[0.9375rem]/6 font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                    >
                        Equipa da empresa
                    </h2>
                    <FormError :message="removal.errors.access" />
                    <ul class="divide-y divide-[var(--ui-line)]">
                        <li
                            v-for="person in members"
                            :key="person.id"
                            class="flex items-center gap-3 py-3.5"
                        >
                            <EntityAvatar :name="person.name" />
                            <div class="min-w-0 flex-1">
                                <p
                                    class="font-medium wrap-anywhere text-[var(--ui-ink)]"
                                >
                                    {{ person.name
                                    }}<span
                                        v-if="person.is_me"
                                        class="font-normal text-[var(--ui-ink-3)]"
                                    >
                                        · Eu</span
                                    >
                                </p>
                                <p class="wrap-anywhere text-[var(--ui-ink-3)]">
                                    {{ person.email }}
                                </p>
                                <span class="sm:hidden">{{ person.role }}</span>
                                <p
                                    v-if="!person.eligible"
                                    class="text-[var(--ui-warning)]"
                                >
                                    Falta confirmar o email ou activar a
                                    autenticação em dois passos.
                                </p>
                            </div>
                            <span class="hidden w-36 sm:block">{{
                                person.role
                            }}</span>
                            <div class="sm:w-32 sm:text-right">
                                <AppButton
                                    v-if="person.removable"
                                    size="xs"
                                    variant="quiet"
                                    class="hover:text-[var(--ui-critical)]"
                                    :disabled="removal.processing"
                                    :aria-label="
                                        'Revogar acesso de ' + person.name
                                    "
                                    @click="remove(person)"
                                    >Revogar acesso</AppButton
                                >
                            </div>
                        </li>
                        <li
                            v-for="row in invitations"
                            :key="row.id"
                            class="flex items-center gap-3 py-3.5"
                        >
                            <span
                                class="grid size-8 shrink-0 place-items-center rounded-full bg-[var(--ui-well)]"
                                ><Mail class="size-4" aria-hidden="true"
                            /></span>
                            <div class="min-w-0 flex-1">
                                <p
                                    class="font-medium wrap-anywhere text-[var(--ui-ink)]"
                                >
                                    {{ row.email }}
                                </p>
                                <p class="text-[var(--ui-ink-3)]">
                                    Convite válido até {{ row.expires }} ·
                                    Luanda
                                </p>
                            </div>
                            <div class="hidden w-36 sm:block">
                                <StatusBadge label="Pendente" tone="draft" />
                            </div>
                            <div class="sm:w-32 sm:text-right">
                                <AppButton
                                    variant="quiet"
                                    size="xs"
                                    :disabled="removal.processing"
                                    :aria-label="
                                        'Cancelar convite de ' + row.email
                                    "
                                    @click="cancelInvite(row)"
                                    >Cancelar convite</AppButton
                                >
                            </div>
                        </li>
                    </ul>
                    <p v-if="!canInvite" class="mt-3 text-[var(--ui-ink-3)]">
                        Apenas o proprietário pode convidar ou remover
                        administradores.
                    </p>
                </section>
            </div>
        </div>
        <RecordDialog
            :open="!!editing"
            :title="editing?.name ?? ''"
            eyebrow="Representantes"
            :confirmation="confirmation"
            @close="dismiss"
        >
            <form v-if="editing" class="space-y-5" @submit.prevent="save">
                <fieldset
                    class="grid min-w-0 grid-cols-2 gap-1 rounded-[10px] bg-[var(--ui-well)] p-1 dark:bg-black/25"
                    :disabled="selection.processing"
                >
                    <legend class="sr-only">Quem pode aprovar</legend>
                    <label
                        v-for="mode in [
                            { id: 'company', label: 'Equipa da empresa' },
                            { id: 'selected', label: 'Escolher pessoas' },
                        ]"
                        :key="mode.id"
                        class="relative flex min-h-10 cursor-pointer items-center justify-center gap-1.5 rounded-[7px] px-2 py-2 text-center text-[0.8125rem]/4 font-medium text-[var(--ui-ink-2)] transition-colors has-checked:bg-white has-checked:text-[var(--ui-ink)] has-checked:shadow-sm has-focus-visible:ring-2 has-focus-visible:ring-blue-500 dark:has-checked:bg-white/15"
                    >
                        <input
                            type="radio"
                            name="mode"
                            class="sr-only"
                            :value="mode.id"
                            :tabindex="selection.mode === mode.id ? 0 : -1"
                            :checked="selection.mode === mode.id"
                            @change="setMode(mode.id)"
                        />
                        <Check
                            v-if="selection.mode === mode.id"
                            class="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        {{ mode.label }}
                    </label>
                </fieldset>
                <p class="text-sm/5 text-pretty text-[var(--ui-ink-2)]">
                    {{
                        selection.mode === 'company'
                            ? 'Todos os proprietários e administradores elegíveis, actuais e futuros, poderão aprovar neste local.'
                            : 'Só as pessoas que escolher poderão pedir séries e aprovar documentos da AGT neste local.'
                    }}
                </p>
                <fieldset class="min-w-0">
                    <legend class="sr-only">Pessoas autorizadas</legend>
                    <ul
                        class="max-h-[min(35dvh,19rem)] divide-y divide-[var(--ui-line)] overflow-y-auto overscroll-contain"
                    >
                        <li v-for="person in members" :key="person.id">
                            <label
                                class="flex items-center gap-3 rounded-lg px-1 py-3 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-500 has-[:focus-visible]:ring-inset"
                                :class="
                                    selection.mode === 'selected' &&
                                    person.eligible &&
                                    'cursor-pointer hover:bg-[var(--ui-wash)]'
                                "
                            >
                                <EntityAvatar :name="person.name" />
                                <span class="min-w-0 flex-1 text-[0.8125rem]/5">
                                    <span
                                        class="block font-medium wrap-anywhere text-[var(--ui-ink)]"
                                        >{{ person.name
                                        }}{{
                                            person.is_me ? ' · Eu' : ''
                                        }}</span
                                    >
                                    <span
                                        class="block wrap-anywhere text-[var(--ui-ink-3)]"
                                        >{{ person.email }}</span
                                    >
                                </span>
                                <span
                                    v-if="!person.eligible"
                                    class="text-xs text-[var(--ui-warning)]"
                                    >Indisponível</span
                                >
                                <input
                                    v-else-if="selection.mode === 'selected'"
                                    v-model="selection.members"
                                    class="form-checkbox"
                                    type="checkbox"
                                    :value="person.id"
                                    :disabled="selection.processing"
                                />
                                <span
                                    v-else
                                    class="hidden text-[0.8125rem] text-[var(--ui-ink-3)] sm:block"
                                    >{{ person.role }}</span
                                >
                            </label>
                        </li>
                    </ul>
                </fieldset>
                <div aria-live="polite">
                    <p
                        v-if="selection.mode === 'selected' && !selected.length"
                        class="text-[0.8125rem]/5 text-[var(--ui-warning)]"
                    >
                        Escolha pelo menos um representante.
                    </p>
                    <p
                        v-else-if="excludesMe"
                        class="text-[0.8125rem]/5 text-[var(--ui-warning)]"
                    >
                        Sem o seu nome na lista, poderá gerir os representantes,
                        mas não poderá aprovar neste local.
                    </p>
                    <FormError :message="Object.values(selection.errors)[0]" />
                </div>
                <div
                    class="flex flex-wrap justify-end gap-2 border-t border-[var(--ui-line)] pt-4"
                >
                    <AppButton
                        variant="quiet"
                        :disabled="selection.processing"
                        @click="dismiss"
                        >Cancelar</AppButton
                    >
                    <AppButton
                        type="submit"
                        variant="ink"
                        :disabled="
                            !selection.isDirty ||
                            selection.processing ||
                            (selection.mode === 'selected' && !selected.length)
                        "
                    >
                        <LoaderCircle
                            v-if="selection.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        Guardar alterações
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
        <RecordDialog
            :open="inviting"
            title="Convidar administrador"
            :eyebrow="workspace.name"
            :confirmation="confirmation"
            @close="dismiss"
        >
            <form class="space-y-5" @submit.prevent="send">
                <FormField
                    for="team-email"
                    label="Email profissional"
                    :error="invitation.errors.email"
                    error-id="team-email-error"
                    #default="{ validation }"
                >
                    <input
                        id="team-email"
                        v-model="invitation.email"
                        v-bind="validation"
                        type="email"
                        placeholder="nome@empresa.ao"
                        autocomplete="off"
                        autocapitalize="none"
                        inputmode="email"
                        class="form-input"
                        required
                    />
                </FormField>
                <div>
                    <label
                        class="flex cursor-pointer items-start gap-3 text-sm/5 text-[var(--ui-ink)]"
                    >
                        <input
                            v-model="invitation.confirm_admin"
                            type="checkbox"
                            class="form-checkbox mt-0.5 shrink-0"
                            required
                        />
                        <span
                            >Confirmo que esta pessoa poderá gerir toda a
                            empresa, incluindo a assinatura, os dados fiscais e
                            a selecção de representantes de qualquer
                            estabelecimento.</span
                        >
                    </label>
                    <FormError
                        :message="
                            invitation.errors.confirm_admin ||
                            invitation.errors.workspace
                        "
                    />
                </div>
                <p
                    class="text-[0.8125rem]/5 text-pretty text-[var(--ui-ink-3)]"
                >
                    O convite expira em 72 horas. É preciso confirmar o email,
                    activar a autenticação em dois passos e aceitar o convite.
                    Ao aceitar, poderá aprovar nos locais que usam a equipa da
                    empresa. Os restantes mantêm a selecção actual.
                </p>
                <div
                    class="flex flex-wrap justify-end gap-2 border-t border-[var(--ui-line)] pt-4"
                >
                    <AppButton
                        variant="quiet"
                        :disabled="invitation.processing"
                        @click="dismiss"
                        >Cancelar</AppButton
                    >
                    <AppButton
                        type="submit"
                        variant="ink"
                        :disabled="
                            invitation.processing || !invitation.confirm_admin
                        "
                    >
                        Enviar convite
                        <LoaderCircle
                            v-if="invitation.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        /><ArrowRight
                            v-else
                            class="size-4"
                            aria-hidden="true"
                        />
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
