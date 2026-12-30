<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    CreditCard,
    Globe,
    Plus,
    LoaderCircle,
    AtSign,
    ChevronDown,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FileInput from '@/components/FileInput.vue';
import FooterChannels from '@/components/FooterChannels.vue';
import FooterItemActions from '@/components/FooterItemActions.vue';
import FormField from '@/components/FormField.vue';
import PaymentMark from '@/components/PaymentMark.vue';
import SelectInput from '@/components/SelectInput.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { footer as saveFooter, preview } from '@/routes/support/settings';

type Profile = { network: string; handle: string; visible: boolean };
type Payment = {
    name: string;
    description: string;
    visible: boolean;
    image: string | null;
};
export type FooterConfiguration = {
    revision: string;
    show_whatsapp: boolean;
    networks: Profile[];
    payments: Payment[];
};
type EditablePayment = Payment & {
    key: number;
    url: string;
    upload: File | null;
    error: string;
    editing: boolean;
};

const props = defineProps<{
    footer: FooterConfiguration;
    whatsapp: string;
    networkBases: Record<string, string>;
    paymentLimit: number;
    paymentCatalogue: Payment[];
}>();

let sequence = 0;
const form = useForm({ configuration: '', images: {} as Record<string, File> });
const errors = computed<Record<string, string>>(() => form.errors);
const showWhatsapp = ref(props.footer.show_whatsapp);
const profiles = ref(
    props.footer.networks.map((profile) => ({ ...profile, key: ++sequence })),
);
const payments = ref<EditablePayment[]>(props.footer.payments.map(editPayment));
const removedMethods = computed(() =>
    props.paymentCatalogue.filter(
        (option) =>
            !payments.value.some(
                (item) =>
                    item.image === option.image ||
                    item.name.toLowerCase() === option.name.toLowerCase(),
            ),
    ),
);
const networks = Object.keys(props.networkBases);
const options = computed(() =>
    networks.map((value) => ({ value, label: value })),
);
const available = computed(() =>
    networks.find(
        (network) => !profiles.value.some((item) => item.network === network),
    ),
);
const publishedProfiles = computed(() =>
    profiles.value
        .filter(
            (profile) =>
                profile.visible &&
                /^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,79}$/.test(profile.handle),
        )
        .map((profile) => ({
            name: profile.network,
            url: props.networkBases[profile.network] + profile.handle,
        })),
);
const publishedPayments = computed(() =>
    payments.value.filter(
        (payment) => payment.visible && payment.url && !payment.error,
    ),
);
const configuration = computed(() => ({
    revision: props.footer.revision,
    show_whatsapp: showWhatsapp.value,
    networks: profiles.value.map(({ network, handle, visible }) => ({
        network,
        handle,
        visible,
    })),
    payments: payments.value.map(({ name, description, visible, image }) => ({
        name,
        description,
        visible,
        image,
    })),
}));
const original = JSON.stringify(configuration.value);
const changed = computed(
    () =>
        JSON.stringify(configuration.value) !== original ||
        payments.value.some((item) => item.upload),
);
const announcement = ref('');

function paymentUrl(image: string | null) {
    if (!image) {
        return '';
    }

    return props.paymentCatalogue.some((item) => item.image === image)
        ? '/brand/payments/' + image
        : preview.url(image);
}
function editPayment(payment: Payment): EditablePayment {
    return {
        ...payment,
        key: ++sequence,
        url: paymentUrl(payment.image),
        upload: null,
        error: '',
        editing: !payment.image,
    };
}
function editMethod(item: EditablePayment) {
    item.editing = !item.editing;

    if (item.editing) {
        focusNewField('payment-', item.key);
    }
}
function restoreMethod(item: Payment) {
    if (payments.value.length >= props.paymentLimit) {
        return;
    }

    payments.value.push(editPayment(item));
    announcement.value = item.name + ' adicionado.';
    form.clearErrors();
}
function focusNewField(prefix: string, key: number) {
    nextTick(() => document.getElementById(prefix + key)?.focus());
}
function addProfile() {
    if (!available.value) {
        return;
    }

    const key = ++sequence;
    profiles.value.push({
        network: available.value,
        handle: '',
        visible: true,
        key,
    });
    focusNewField('profile-', key);
}
function profileHandle(profile: Profile) {
    const value = profile.handle.trim();
    const prefix = props.networkBases[profile.network];
    const short = prefix.replace('www.', '');
    const host = [prefix, short].find((base) => value.startsWith(base));
    profile.handle = host
        ? value.slice(host.length).split(/[/?#]/)[0]
        : value.replace(/^@/, '');
}
function addPayment() {
    if (payments.value.length >= props.paymentLimit) {
        return;
    }

    const entry = editPayment({
        name: '',
        description: '',
        image: null,
        visible: true,
    });
    payments.value.push(entry);
    focusNewField('payment-', entry.key);
}
function move<T>(rows: T[], index: number, direction: number) {
    const target = index + direction;

    if (target < 0 || target >= rows.length) {
        return;
    }

    rows.splice(target, 0, ...rows.splice(index, 1));
    announcement.value = 'Posição ' + (target + 1) + ' de ' + rows.length + '.';
    form.clearErrors();
}
function release(item: EditablePayment) {
    if (item.url.startsWith('blob:')) {
        URL.revokeObjectURL(item.url);
    }
}
function selectImage(item: EditablePayment, event: Event) {
    const file = (event.target as HTMLInputElement).files?.[0];
    release(item);
    item.upload = null;
    item.url = paymentUrl(item.image);
    item.error = '';

    if (!file) {
        return;
    }

    if (
        file.size > 1024 * 1024 ||
        !['image/png', 'image/jpeg', 'image/webp'].includes(file.type)
    ) {
        item.error = 'Escolha uma imagem PNG, JPG ou WebP até 1 MB.';

        return;
    }

    item.upload = file;
    item.url = URL.createObjectURL(file);
}
function removePayment(index: number) {
    release(payments.value[index]);
    payments.value.splice(index, 1);
    form.clearErrors();
}
function reset() {
    payments.value.forEach(release);
    payments.value = props.footer.payments.map(editPayment);
    profiles.value = props.footer.networks.map((profile) => ({
        ...profile,
        key: ++sequence,
    }));
    showWhatsapp.value = props.footer.show_whatsapp;
    form.clearErrors();
    announcement.value = 'Alterações descartadas.';
}
function submit() {
    if (
        form.processing ||
        !changed.value ||
        payments.value.some((item) => item.error)
    ) {
        return;
    }

    const images: Record<string, File> = {};
    payments.value.forEach(({ upload }, index) => {
        if (upload) {
            images[index] = upload;
        }
    });
    form.transform(() => ({
        configuration: JSON.stringify(configuration.value),
        images,
    })).post(saveFooter.url(), {
        preserveScroll: true,
        onError: (issues) => {
            for (const path of Object.keys(issues)) {
                const match = path.match(/^payments\.(\d+)\./);

                if (match && payments.value[Number(match[1])]) {
                    payments.value[Number(match[1])].editing = true;
                }
            }
        },
    });
}
onBeforeUnmount(() => payments.value.forEach(release));
</script>
<template>
    <form
        id="rodape"
        class="max-w-5xl rounded-2xl surface text-sm text-[var(--ui-ink)]"
        @submit.prevent="submit"
    >
        <header class="flex items-start gap-3 p-5">
            <span
                class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]"
                ><Globe class="size-5" aria-hidden="true"
            /></span>
            <div>
                <h2 class="font-semibold">Rodapé da página inicial</h2>
                <p class="mt-1 text-[var(--ui-ink-3)]">
                    As alterações só ficam públicas quando guardar o rodapé.
                </p>
            </div>
        </header>
        <fieldset
            :disabled="form.processing"
            class="min-w-0 divide-y divide-[var(--ui-hairline)] border-y border-[var(--ui-hairline)]"
        >
            <div class="p-5">
                <ToggleSwitch v-model="showWhatsapp">
                    <template #label>Mostrar WhatsApp</template>
                    <template #description
                        >{{ whatsapp }} · Edite o número nos contactos
                        acima.</template
                    >
                </ToggleSwitch>
            </div>
            <section class="space-y-4 p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-medium">Redes sociais</h3>
                    <AppButton
                        size="sm"
                        :disabled="!available"
                        @click="addProfile"
                        ><Plus class="size-4" aria-hidden="true" /> Adicionar
                        rede</AppButton
                    >
                </div>
                <EmptyState
                    v-if="!profiles.length"
                    size="inline"
                    :icon="AtSign"
                    title="Ainda não há perfis públicos."
                />
                <TransitionGroup name="channel">
                    <div
                        v-for="(profile, i) in profiles"
                        :key="profile.key"
                        class="grid min-w-0 gap-3 border-t border-[var(--ui-hairline)] pt-4 sm:grid-cols-[minmax(9rem,1fr)_2fr] lg:grid-cols-[1fr_2fr_13rem]"
                    >
                        <FormField
                            label="Rede"
                            :for="'network-' + profile.key"
                            :error="errors['networks.' + i + '.network']"
                        >
                            <SelectInput
                                :id="'network-' + profile.key"
                                v-model="profile.network"
                                :options="
                                    options.map((option) => ({
                                        ...option,
                                        disabled: profiles.some(
                                            (row) =>
                                                row !== profile &&
                                                row.network === option.value,
                                        ),
                                    }))
                                "
                            />
                        </FormField>
                        <FormField
                            label="Perfil"
                            :for="'profile-' + profile.key"
                            :error="errors['networks.' + i + '.handle']"
                            class="min-w-0"
                        >
                            <input
                                :id="'profile-' + profile.key"
                                v-model="profile.handle"
                                placeholder="Nome de utilizador"
                                class="form-input"
                                required
                                maxlength="160"
                                autocapitalize="off"
                                spellcheck="false"
                                @change="profileHandle(profile)"
                            />
                            <p
                                class="mt-1.5 text-xs wrap-anywhere text-[var(--ui-ink-3)]"
                            >
                                {{ networkBases[profile.network]
                                }}{{ profile.handle }}
                            </p>
                        </FormField>
                        <FooterItemActions
                            v-model="profile.visible"
                            :index="i"
                            :count="profiles.length"
                            :name="profile.network"
                            class="sm:col-span-2 lg:col-span-1 lg:self-start lg:pt-7"
                            @move="move(profiles, i, $event)"
                            @remove="
                                profiles.splice(i, 1);
                                form.clearErrors();
                            "
                        />
                    </div>
                </TransitionGroup>
            </section>
            <section class="space-y-4 p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-medium">Meios de pagamento</h3>
                    <AppButton
                        size="sm"
                        :disabled="payments.length >= paymentLimit"
                        @click="addPayment"
                        ><Plus class="size-4" aria-hidden="true" /> Adicionar
                        meio</AppButton
                    >
                </div>
                <p class="text-[var(--ui-ink-3)]">
                    Os meios visíveis aparecem também no Estúdio de partilha. A
                    lista não altera as opções de pagamento na WiPay.
                </p>
                <div
                    v-if="removedMethods.length"
                    class="flex flex-wrap items-center gap-2"
                >
                    <span class="text-xs text-[var(--ui-ink-3)]"
                        >Repor da WiPay Angola</span
                    >
                    <AppButton
                        v-for="method in removedMethods"
                        :key="method.name"
                        size="xs"
                        :disabled="payments.length >= paymentLimit"
                        @click="restoreMethod(method)"
                    >
                        <Plus class="size-3.5" aria-hidden="true" />
                        {{ method.name }}
                    </AppButton>
                </div>
                <EmptyState
                    v-if="!payments.length"
                    size="inline"
                    :icon="CreditCard"
                    title="Ainda não há meios de pagamento no rodapé."
                />
                <TransitionGroup name="channel">
                    <div
                        v-for="(item, i) in payments"
                        :key="item.key"
                        class="min-w-0 border-t border-[var(--ui-hairline)] pt-4"
                    >
                        <div
                            class="grid items-center gap-2 md:grid-cols-[1fr_13rem] md:gap-6"
                        >
                            <button
                                type="button"
                                class="flex min-w-0 items-center gap-3 rounded-lg text-left focus-ring"
                                :aria-label="
                                    'Editar ' +
                                    (item.name || 'meio de pagamento')
                                "
                                :aria-controls="'details-' + item.key"
                                :aria-expanded="item.editing"
                                @click="editMethod(item)"
                            >
                                <span
                                    class="grid h-11 w-20 shrink-0 place-items-center"
                                    @error.capture="
                                        item.error =
                                            'Não foi possível ler a imagem. Escolha outro ficheiro.';
                                        item.editing = true;
                                    "
                                >
                                    <PaymentMark
                                        v-if="item.url"
                                        :url="item.url"
                                        :name="item.name"
                                        class="w-full"
                                    />
                                    <CreditCard
                                        v-else
                                        class="size-5 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                </span>
                                <span class="min-w-0 grow wrap-anywhere">
                                    <span class="block font-medium">{{
                                        item.name || 'Novo meio de pagamento'
                                    }}</span>
                                    <span
                                        class="block text-xs/5 text-[var(--ui-ink-3)]"
                                        >{{ item.description }}</span
                                    >
                                </span>
                                <ChevronDown
                                    :class="{ 'rotate-180': item.editing }"
                                    class="size-4 shrink-0 text-[var(--ui-ink-3)] motion-safe:transition-transform"
                                    aria-hidden="true"
                                />
                            </button>
                            <FooterItemActions
                                v-model="item.visible"
                                :index="i"
                                :count="payments.length"
                                :name="item.name || 'meio de pagamento'"
                                @move="move(payments, i, $event)"
                                @remove="removePayment(i)"
                            />
                        </div>
                        <div
                            v-show="item.editing"
                            :id="'details-' + item.key"
                            class="mt-4 grid min-w-0 gap-4 sm:grid-cols-[1fr_2fr]"
                        >
                            <FormField
                                label="Nome"
                                :for="'payment-' + item.key"
                                :error="errors['payments.' + i + '.name']"
                                class="min-w-0"
                            >
                                <input
                                    :id="'payment-' + item.key"
                                    v-model.trim="item.name"
                                    class="form-input"
                                    :required="item.editing"
                                    maxlength="48"
                                />
                            </FormField>
                            <FormField
                                label="Descrição"
                                :for="'description-' + item.key"
                                :error="
                                    errors['payments.' + i + '.description']
                                "
                                class="min-w-0"
                            >
                                <input
                                    :id="'description-' + item.key"
                                    v-model.trim="item.description"
                                    class="form-input"
                                    :required="item.editing"
                                    maxlength="128"
                                />
                            </FormField>
                            <div
                                class="flex flex-wrap items-center gap-4 sm:col-span-2"
                            >
                                <div class="min-w-0 flex-1 basis-52">
                                    <FileInput
                                        :key="item.key"
                                        :aria-label="
                                            'Imagem de ' +
                                            (item.name || 'pagamento')
                                        "
                                        :label="
                                            item.url
                                                ? 'Substituir imagem'
                                                : 'Escolher imagem'
                                        "
                                        :empty-label="
                                            item.url
                                                ? ''
                                                : 'PNG, JPG ou WebP até 1 MB'
                                        "
                                        accept="image/png,image/jpeg,image/webp"
                                        :disabled="form.processing"
                                        @change="selectImage(item, $event)"
                                    />
                                    <p
                                        v-if="
                                            errors[
                                                'payments.' + i + '.upload'
                                            ] ||
                                            errors['payments.' + i + '.image']
                                        "
                                        role="alert"
                                        class="mt-2 text-sm text-rose-700 dark:text-rose-300"
                                    >
                                        {{
                                            errors[
                                                'payments.' + i + '.upload'
                                            ] ||
                                            errors['payments.' + i + '.image']
                                        }}
                                    </p>
                                </div>
                            </div>
                        </div>
                        <p
                            v-if="item.error"
                            role="alert"
                            class="mt-2 text-sm text-rose-700 dark:text-rose-300"
                        >
                            {{ item.error }}
                        </p>
                    </div>
                </TransitionGroup>
            </section>
            <section
                v-if="publishedProfiles.length || publishedPayments.length"
                class="p-5"
            >
                <h3 class="mb-4 font-medium">
                    Pré-visualização das redes e dos pagamentos
                </h3>
                <FooterChannels
                    :networks="publishedProfiles"
                    :payments="publishedPayments"
                />
            </section>
        </fieldset>
        <p
            v-if="form.hasErrors"
            role="alert"
            class="px-5 pt-4 text-rose-700 dark:text-rose-300"
        >
            {{ errors.revision || Object.values(errors)[0] }}
        </p>
        <p class="sr-only" aria-live="polite">{{ announcement }}</p>
        <div class="flex flex-wrap justify-end gap-2 p-5">
            <AppButton
                v-if="changed || payments.some((item) => item.error)"
                variant="quiet"
                :disabled="form.processing"
                @click="reset"
                >Descartar</AppButton
            >
            <AppButton
                variant="ink"
                type="submit"
                :disabled="
                    form.processing ||
                    !changed ||
                    payments.some((item) => item.error)
                "
            >
                <LoaderCircle
                    v-if="form.processing"
                    class="size-4 motion-safe:animate-spin"
                    aria-hidden="true"
                />
                Guardar rodapé
            </AppButton>
        </div>
    </form>
</template>
<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .channel-move,
    .channel-enter-active {
        transition:
            transform 190ms cubic-bezier(0.2, 0.8, 0.2, 1),
            opacity 150ms ease-out;
    }
    .channel-enter-from {
        transform: translateY(5px);
        opacity: 0;
    }
}
</style>
