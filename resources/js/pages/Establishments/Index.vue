<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    Boxes,
    Building2,
    FileClock,
    LoaderCircle,
    Files,
    Plus,
} from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import FormField from '@/components/FormField.vue';
import RecordActions from '@/components/RecordActions.vue';
import RecordDialog from '@/components/RecordDialog.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { focusFirstInvalid } from '@/lib/focus';
import { plural } from '@/lib/plural';
import { useSeriesRefresh } from '@/lib/production-series';
import type { ProductionSeries } from '@/lib/production-series';
import { useRecordDialog } from '@/lib/use-record-dialog';
import { show as agtConnection } from '@/routes/agt/connection';
import {
    destroy as destroyEstablishment,
    store as storeEstablishment,
    update as updateEstablishment,
} from '@/routes/establishments';
import type { SelectOption } from '@/types/select';

interface EstablishmentRow {
    public_id: string;
    code: string;
    agt_number: string | null;
    agency_authorised: boolean;
    pending_series: boolean;
    name: string;
    address_line: string;
    municipality: string;
    province_code: string;
    province_label: string;
    is_head_office: boolean;
    is_active: boolean;
    series_count: number;
    series?: ProductionSeries[];
    document_count: number;
    stock_count: number;
    can_delete: boolean;
}

const props = defineProps<{
    establishments: EstablishmentRow[];
    provinces: { value: string; label: string }[];
    canManage: boolean;
    canManageAgt?: boolean;
    companyId?: string;
    editOffice?: string | null;
}>();

useSeriesRefresh(props.companyId ?? '', ['establishments']);
const editing = ref<EstablishmentRow | null>(null);

const freshRecord = () => ({
    code: '',
    agt_number: '',
    name: '',
    address_line: '',
    municipality: '',
    province_code: '',
    is_head_office: false,
    is_active: true,
});
const form = useForm(freshRecord());
const { dialogOpen, confirmation, openRecord, closeDialog, markSave } =
    useRecordDialog(form, freshRecord);

/**
 * A province saved before this list existed is kept as its own option.
 *
 * This field once took a typed code, so some companies hold things like "LU";
 * and Cuando Cubango existed until the 2024 reform split it. Dropping either
 * on the next save would quietly rewrite an address already on documents.
 */
const provinceOptions = computed<SelectOption[]>(() => {
    const known = props.provinces.map((province) => ({
        value: province.value,
        label: province.label,
    }));

    const current = editing.value?.province_code;

    return current && !known.some((option) => option.value === current)
        ? [
              ...known,
              {
                  value: current,
                  label: `${editing.value?.province_label} · manter`,
              },
          ]
        : known;
});

function openCreate(): void {
    editing.value = null;
    openRecord();
}

function openEdit(establishment: EstablishmentRow): void {
    editing.value = establishment;
    openRecord({
        code: establishment.code,
        agt_number: establishment.agt_number ?? '',
        name: establishment.name,
        address_line: establishment.address_line,
        municipality: establishment.municipality,
        province_code: establishment.province_code,
        is_head_office: establishment.is_head_office,
        is_active: establishment.is_active,
    });
}

onMounted(() => {
    const target = props.establishments.find(
        (item) => item.public_id === props.editOffice,
    );

    if (props.canManageAgt && target) {
        openEdit(target);
    }
});

function submit(): void {
    form.transform((data) => ({
        ...data,
        agt_number: props.canManageAgt ? data.agt_number : undefined,
    }));
    const options = {
        onBefore: markSave,
        onError: () => void focusFirstInvalid(),
        preserveScroll: true,
        onSuccess: () => {
            dialogOpen.value = false;
        },
    };

    if (editing.value === null) {
        form.post(storeEstablishment.url(), options);

        return;
    }

    form.put(
        updateEstablishment.url({ establishment: editing.value.public_id }),
        options,
    );
}

async function remove(establishment: EstablishmentRow): Promise<void> {
    const confirmed = await confirmAction({
        tone: 'danger',
        title: establishment.can_delete
            ? `Remover ${establishment.name}?`
            : `Desactivar ${establishment.name}?`,
        message: establishment.can_delete
            ? 'Nada aponta ainda para este estabelecimento, por isso desaparece por completo.'
            : 'Já emitiu ou guarda inventário, por isso fica registado — deixa apenas de aparecer ao emitir.',
        confirmLabel: establishment.can_delete
            ? 'Remover estabelecimento'
            : 'Desactivar estabelecimento',
    });

    if (!confirmed) {
        return;
    }

    router.delete(
        destroyEstablishment.url({ establishment: establishment.public_id }),
        { preserveScroll: true },
    );
}

/** The head office is where the company is, not merely one more address. */
const headOffice = computed(() =>
    props.establishments.find((establishment) => establishment.is_head_office),
);

function address(establishment: EstablishmentRow): string {
    const parts = [establishment.address_line];

    for (const place of [
        establishment.municipality,
        establishment.province_label,
    ]) {
        const last = parts.at(-1)?.split(',').at(-1)?.trim().toLowerCase();

        if (place && last !== place.trim().toLowerCase()) {
            parts.push(place);
        }
    }

    return parts.filter(Boolean).join(' · ');
}

const withoutSeries = computed(() =>
    props.establishments.filter(
        (establishment) =>
            establishment.is_active && !establishment.series_count,
    ),
);
</script>

<template>
    <AppLayout>
        <Head title="Estabelecimentos" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <FlashBanner />

                <header
                    class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"
                >
                    <div>
                        <p class="text-[0.8125rem] text-[var(--ui-ink-3)]">
                            Onde a empresa opera
                        </p>
                        <h1
                            class="mt-0.5 text-[1.375rem] leading-[1.2] font-[650] tracking-[-0.025em] text-balance text-[var(--ui-ink)]"
                        >
                            Estabelecimentos
                        </h1>
                        <p
                            class="mt-1.5 max-w-2xl text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                        >
                            Consulte os locais de emissão e as séries associadas
                            a cada estabelecimento.
                        </p>
                    </div>

                    <AppButton
                        variant="gold"
                        v-if="canManage"
                        @click="openCreate"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        Novo estabelecimento
                    </AppButton>
                </header>

                <div
                    v-if="withoutSeries.length > 0"
                    class="flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm/6 text-amber-900 ring-1 ring-amber-200 dark:bg-amber-400/10 dark:text-amber-200 dark:ring-amber-400/20"
                >
                    <FileClock
                        class="mt-0.5 size-5 shrink-0"
                        aria-hidden="true"
                    />
                    <p>
                        {{
                            withoutSeries.length === 1
                                ? `${withoutSeries[0].name} ainda não tem série da AGT`
                                : `${withoutSeries.length} estabelecimentos ainda não têm série da AGT`
                        }}.
                        <Link
                            v-if="canManageAgt"
                            :href="
                                agtConnection.url({
                                    query: {
                                        estabelecimento:
                                            withoutSeries[0].public_id,
                                    },
                                })
                            "
                            class="font-semibold underline underline-offset-2"
                            >Ver séries e pedidos na ligação à AGT</Link
                        >
                    </p>
                </div>

                <ul class="grid gap-3">
                    <li
                        v-for="establishment in establishments"
                        :key="establishment.public_id"
                        class="grid gap-4 rounded-2xl surface p-4 sm:p-5"
                    >
                        <div class="flex items-start gap-3">
                            <span
                                :class="[
                                    establishment.is_head_office
                                        ? 'bg-accent-400/15 text-amber-800 dark:text-amber-200'
                                        : 'bg-[var(--ui-wash)] text-[var(--ui-ink-2)]',
                                    'grid size-10 shrink-0 place-items-center rounded-xl',
                                ]"
                            >
                                <Building2 class="size-5" aria-hidden="true" />
                            </span>
                            <div class="min-w-0 grow">
                                <h2
                                    class="flex flex-wrap items-center gap-2 text-base/6 font-semibold text-[var(--ui-ink)]"
                                >
                                    <span class="wrap-anywhere">{{
                                        establishment.name
                                    }}</span>
                                    <StatusBadge
                                        v-if="
                                            establishment.is_head_office &&
                                            establishment.name
                                                .trim()
                                                .toLowerCase() !== 'sede'
                                        "
                                        label="Sede"
                                        tone="info"
                                    />
                                    <StatusBadge
                                        v-if="!establishment.is_active"
                                        label="Inactivo"
                                        tone="neutral"
                                    />
                                </h2>
                                <p
                                    class="mt-1 text-[0.8125rem]/5 text-pretty wrap-anywhere text-[var(--ui-ink-3)]"
                                >
                                    {{ address(establishment) }}
                                </p>
                            </div>
                            <RecordActions
                                v-if="canManage"
                                :name="establishment.name"
                                :active="
                                    !establishment.is_head_office &&
                                    (establishment.can_delete ||
                                        establishment.is_active)
                                "
                                :remove="establishment.can_delete"
                                @edit="openEdit(establishment)"
                                @deactivate="remove(establishment)"
                            />
                        </div>
                        <div
                            class="flex flex-wrap items-center gap-x-5 gap-y-3 border-t border-[var(--ui-hairline)] pt-3 numeric text-[0.8125rem] text-[var(--ui-ink-2)]"
                        >
                            <span class="inline-flex items-center gap-2"
                                >Código interno
                                <strong
                                    class="font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                    >{{ establishment.code }}</strong
                                ></span
                            >
                            <span
                                v-if="establishment.agt_number"
                                class="min-w-0 wrap-anywhere"
                            >
                                Agência AGT
                                <strong
                                    class="font-semibold text-[var(--ui-ink)]"
                                    >{{ establishment.agt_number }}</strong
                                >
                            </span>
                            <span class="inline-flex items-center gap-1.5"
                                ><FileClock
                                    class="size-4 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />{{
                                    plural(
                                        establishment.series_count,
                                        'série',
                                        'séries',
                                    )
                                }}</span
                            >
                            <span class="inline-flex items-center gap-1.5"
                                ><Files
                                    class="size-4 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />{{
                                    plural(
                                        establishment.document_count,
                                        'documento emitido',
                                        'documentos emitidos',
                                    )
                                }}</span
                            >
                            <span
                                v-if="establishment.stock_count > 0"
                                class="inline-flex items-center gap-1.5"
                                ><Boxes
                                    class="size-4 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />{{
                                    plural(
                                        establishment.stock_count,
                                        'artigo',
                                        'artigos',
                                    )
                                }}
                                em stock</span
                            >
                            <Link
                                v-if="canManageAgt && establishment.is_active"
                                :href="
                                    agtConnection.url({
                                        query: {
                                            estabelecimento:
                                                establishment.public_id,
                                        },
                                    })
                                "
                                class="ms-auto inline-flex min-h-10 items-center font-medium text-[var(--ui-ink)] underline underline-offset-4 focus-ring active:opacity-70"
                                >{{
                                    establishment.pending_series
                                        ? 'Ver pedido pendente'
                                        : 'Séries deste estabelecimento'
                                }}</Link
                            >
                        </div>
                        <ul
                            v-if="establishment.series?.length"
                            class="mt-2 divide-y divide-[var(--ui-line)] border-t border-[var(--ui-line)]"
                            :aria-label="'Séries de ' + establishment.name"
                        >
                            <li
                                v-for="row in establishment.series"
                                :key="row.public_id"
                                class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5 text-xs"
                            >
                                <span
                                    class="font-medium text-[var(--ui-ink-2)] tabular-nums"
                                    >{{ row.type }} · {{ row.year }}</span
                                >
                                <span
                                    class="font-mono wrap-anywhere text-[var(--ui-ink)]"
                                    >{{ row.code }}</span
                                >
                                <StatusBadge
                                    class="ms-auto"
                                    :tone="
                                        row.status === 'available'
                                            ? 'success'
                                            : 'neutral'
                                    "
                                    :label="row.label"
                                />
                            </li>
                        </ul>
                    </li>
                </ul>

                <p
                    v-if="headOffice"
                    class="text-xs text-zinc-500 dark:text-zinc-400"
                >
                    Antes de emitir, confirme os estabelecimentos e o software
                    no Portal do Contribuinte. As alterações aqui só actualizam
                    a Facturac.
                </p>
            </div>
        </div>

        <RecordDialog
            eyebrow="Estabelecimentos"
            :open="dialogOpen"
            :confirmation="confirmation"
            :title="
                editing === null
                    ? 'Novo estabelecimento'
                    : `Editar ${editing.name}`
            "
            description="O código aparece nos documentos emitidos daqui e não pode repetir-se dentro da empresa."
            @close="closeDialog"
        >
            <form class="space-y-5" @submit.prevent="submit">
                <div class="grid gap-5 sm:grid-cols-2">
                    <FormField
                        for="establishment-code"
                        label="Código interno"
                        :error="form.errors.code"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="establishment-code"
                            v-model="form.code"
                            :readonly="
                                !!editing?.series_count ||
                                editing?.pending_series
                            "
                            type="text"
                            required
                            placeholder="LOJA2"
                            class="form-input numeric uppercase"
                    /></FormField>

                    <FormField
                        for="establishment-name"
                        label="Nome"
                        :error="form.errors.name"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="establishment-name"
                            v-model="form.name"
                            type="text"
                            required
                            placeholder="Loja do Kilamba"
                            class="form-input"
                    /></FormField>

                    <FormField
                        v-if="canManageAgt"
                        for="establishment-agency"
                        label="Número da agência na AGT"
                        :error="form.errors.agt_number"
                        hint-id="agency-detail"
                        class="sm:col-span-2"
                        #default="{ validation }"
                    >
                        <input
                            v-bind="validation"
                            id="establishment-agency"
                            v-model="form.agt_number"
                            :readonly="
                                editing?.pending_series ||
                                editing?.agency_authorised
                            "
                            type="text"
                            maxlength="200"
                            placeholder="Ex. 10"
                            autocomplete="off"
                            class="form-input numeric"
                        />
                        <p
                            id="agency-detail"
                            class="mbs-2 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                        >
                            <template v-if="editing?.pending_series"
                                >Aguarde a confirmação do pedido de série para
                                alterar este estabelecimento.</template
                            >
                            <template v-else-if="editing?.agency_authorised"
                                >Este número já identifica uma série de
                                produção.</template
                            >
                            <template v-else
                                >Copie o número da agência registada no Portal
                                do Contribuinte, incluindo os zeros iniciais.
                                Para uma empresa com um único local, pode deixar
                                em branco e usar SEDE.</template
                            >
                        </p>
                    </FormField>

                    <FormField
                        class="sm:col-span-2"
                        for="establishment-address"
                        label="Morada"
                        :error="form.errors.address_line"
                        #default="{ validation }"
                        ><input
                            v-bind="validation"
                            id="establishment-address"
                            v-model="form.address_line"
                            type="text"
                            required
                            placeholder="Rua 21 de Janeiro, n.º 4"
                            class="form-input"
                    /></FormField>

                    <FormField
                        for="establishment-municipality"
                        #default="{ validation }"
                        label="Município"
                        optional
                        :error="form.errors.municipality"
                        ><input
                            id="establishment-municipality"
                            v-bind="validation"
                            v-model="form.municipality"
                            type="text"
                            placeholder="Belas"
                            class="form-input"
                    /></FormField>

                    <FormField
                        for="establishment-province"
                        label="Província"
                        :error="form.errors.province_code"
                        ><div>
                            <SelectInput
                                id="establishment-province"
                                required
                                :invalid="!!form.errors.province_code"
                                :describedby="
                                    form.errors.province_code
                                        ? 'establishment-province-error'
                                        : undefined
                                "
                                @update:model-value="
                                    form.clearErrors('province_code')
                                "
                                v-model="form.province_code"
                                :options="provinceOptions"
                                placeholder="Escolha a província"
                            /></div
                    ></FormField>
                </div>

                <label
                    class="flex w-fit items-center gap-3 text-sm text-zinc-700 dark:text-zinc-300"
                >
                    <input
                        v-model="form.is_head_office"
                        type="checkbox"
                        :disabled="editing?.is_head_office"
                        class="form-checkbox"
                    />
                    É a sede da empresa
                </label>

                <ToggleSwitch
                    v-model="form.is_active"
                    :disabled="editing?.is_head_office"
                >
                    <template #label>Disponível ao emitir documentos</template>
                </ToggleSwitch>

                <p
                    v-if="editing?.is_head_office"
                    class="text-xs text-zinc-500 dark:text-zinc-400"
                >
                    A sede está sempre activa. Para a mudar, marque outro
                    estabelecimento como sede.
                </p>

                <div class="record-actions">
                    <AppButton
                        variant="outline"
                        @click="closeDialog"
                        :disabled="form.processing"
                    >
                        Cancelar
                    </AppButton>
                    <AppButton
                        variant="ink"
                        type="submit"
                        :disabled="form.processing"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        {{
                            editing === null
                                ? 'Criar estabelecimento'
                                : 'Guardar alterações'
                        }}
                    </AppButton>
                </div>
            </form>
        </RecordDialog>
    </AppLayout>
</template>
