<script setup lang="ts">
import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, useForm, usePage } from '@inertiajs/vue3';
import {
    BookOpen,
    Building2,
    ChevronDown,
    Check,
    Download,
    FileCode2,
    LoaderCircle,
    LockKeyhole,
    MapPin,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CompanyDocumentSamples from '@/components/CompanyDocumentSamples.vue';
import CompanyLogoEditor from '@/components/CompanyLogoEditor.vue';
import CompanyPhoneField from '@/components/CompanyPhoneField.vue';
import CompanySetupProgress from '@/components/CompanySetupProgress.vue';
import type { SetupProgress } from '@/components/CompanySetupProgress.vue';
import DateInput from '@/components/DateInput.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TaxpayerLookup from '@/components/TaxpayerLookup.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { localIsoDate, startOfYearIsoDate } from '@/lib/dates';
import { focusFirstInvalid } from '@/lib/focus';
import type { KeyState } from '@/lib/taxpayer-key';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { dashboard } from '@/routes';
import { update as updateBankDetails } from '@/routes/company/bank-details';
import { index as userGuideIndex } from '@/routes/help/guide';
import { contact, update as onboardingUpdate } from '@/routes/onboarding';
import { destroy as cancelReminder } from '@/routes/onboarding/reminder';
import { exportMethod as saftExport } from '@/routes/saft';

interface CompanyProfile {
    legal_name: string;
    trade_name: string;
    tax_identification_number: string;
    tax_regime: string;
    main_cae_code: string;
    status: string;
    status_label: string;
    establishment_code: string;
    establishment_name: string;
    address_line: string;
    municipality: string;
    province_code: string;
    province_label: string;
    has_logo: boolean;
    logo_updated_at: number | null;
}

interface TaxRegimeOption {
    value: string;
    label: string;
}

interface AgtConnectionSummary {
    configured: boolean;
    verified: boolean;
    status_label: string;
}

const props = defineProps<{
    profileReminderPending?: boolean;
    taxpayerKeyState: KeyState | null;
    setupProgress: SetupProgress;
    company: CompanyProfile;
    companyContact: { company: string | null; phone: string } | null;
    invalidCompanyNif: boolean;
    nifLookupStatus:
        'pending' | 'active' | 'inactive' | 'regime_mismatch' | null;
    taxRegimes: TaxRegimeOption[];
    provinces: { value: string; label: string }[];
    canUpdate: boolean;
    canUpdateBankDetails: boolean;
    canUpdateLogo: boolean;
    documentSamples: { value: string; label: string }[];
    bankDetails: {
        bank_name: string;
        bank_account_holder: string;
        bank_account_number: string;
        bank_iban: string;
    };
    agtConnection: AgtConnectionSummary;
}>();

const companyForm = ref<FormComponentRef>();
const contactForm = ref<FormComponentRef>();
const phone = ref(props.companyContact?.phone ?? '');
const banking = useForm({ ...props.bankDetails });
const logoPending = ref(false);
const markOwnVisit = useUnsavedChanges(
    () =>
        Boolean(
            companyForm.value?.isDirty ||
            contactForm.value?.isDirty ||
            banking.isDirty ||
            logoPending.value,
        ),
    () =>
        Boolean(
            companyForm.value?.processing ||
            contactForm.value?.processing ||
            banking.processing,
        ),
);

function clearFieldError(event: Event): void {
    if (event.target instanceof HTMLInputElement && event.target.name) {
        companyForm.value?.clearErrors(event.target.name);
    }
}

/** Inertia restores the disabled fieldset at finish, after the error event. */
function focusProfileError(): void {
    if (companyForm.value?.hasErrors) {
        void focusFirstInvalid(document.getElementById('company-profile'));
    }
}

const bankFields = [
    { name: 'bank_name', label: 'Banco', max: 120, optional: false },
    {
        name: 'bank_account_holder',
        label: 'Titular da conta',
        max: 255,
        optional: false,
    },
    {
        name: 'bank_account_number',
        label: 'Número da conta',
        max: 64,
        optional: true,
    },
    { name: 'bank_iban', label: 'IBAN', max: 42, optional: true },
] as const;

function saveBankDetails(): void {
    banking.put(updateBankDetails.url(), {
        preserveScroll: true,
        onBefore: markOwnVisit,
        onError: () => {
            void focusFirstInvalid(
                document.getElementById('bank-details-form'),
            );
        },
    });
}

const page = usePage();
const flashSuccess = computed(
    () => (page.props.flash as { success?: string }).success,
);
const profileIsConfigured = computed(
    () =>
        !props.invalidCompanyNif &&
        (props.company.status === 'configured' ||
            props.company.status === 'homologation' ||
            props.company.status === 'active'),
);

const profile = ref({ ...props.company });
const regimeConfirmed = ref(false);
const matchedRegime = ref('');

function resetTaxpayer(): void {
    if (
        matchedRegime.value &&
        profile.value.tax_regime === matchedRegime.value
    ) {
        profile.value.tax_regime = '';
    }

    matchedRegime.value = '';
    regimeConfirmed.value = false;
}

function applyRegime(regime: string | null): void {
    if (regime) {
        companyForm.value?.clearErrors('tax_regime');
    }

    regimeConfirmed.value = false;
    matchedRegime.value = regime ?? '';

    if (regime) {
        profile.value.tax_regime = regime;
    }
}

function syncSavedProfile(): void {
    profile.value = { ...props.company };
    phone.value = props.companyContact?.phone ?? '';
}

const nifNotice = computed(() => {
    if (props.invalidCompanyNif) {
        return props.canUpdate
            ? 'Corrija o NIF da empresa ou introduza o BI do titular antes de continuar.'
            : 'O NIF guardado não identifica o emitente. Contacte o apoio para corrigir o perfil protegido.';
    }

    switch (props.nifLookupStatus) {
        case 'pending':
            return 'NIF por confirmar na AGT. Os dados foram guardados manualmente. A Facturac volta a consultar a AGT todos os dias.';
        case 'inactive':
            return 'A AGT indica que o NIF está inactivo. Confira o cadastro no Portal do Contribuinte.';
        case 'regime_mismatch':
            return 'O regime de IVA difere do cadastro da AGT. Reveja os dados da empresa com o seu contabilista.';
        default:
            return '';
    }
});

const saftFrom = ref(startOfYearIsoDate());
const saftTo = ref(localIsoDate());

const saftUrl = computed(
    () => `${saftExport.url()}?from=${saftFrom.value}&to=${saftTo.value}`,
);

/**
 * A province saved before the list existed, or before the 2024 reform, keeps
 * its own entry.
 *
 * This field used to take a typed code, so some companies hold things like
 * "LU"; and Cuando Cubango existed until it was split. Dropping either on the
 * next save would quietly rewrite an address that is already on documents.
 */
const provinceOptions = computed(() => {
    const current = props.company.province_code;
    const known = props.provinces.map((province) => ({
        value: province.value,
        label: province.label,
    }));

    return current && !known.some((option) => option.value === current)
        ? [
              ...known,
              {
                  value: current,
                  label: `${props.company.province_label} · manter`,
              },
          ]
        : known;
});

const taxRegimeOptions = computed(() =>
    props.taxRegimes.map((regime) => ({
        value: regime.value,
        label: regime.label,
    })),
);
</script>

<template>
    <AppLayout>
        <Head title="Preparar empresa" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Configuração"
                    :title="
                        profileIsConfigured
                            ? 'Perfil da empresa'
                            : 'Fale-nos da sua empresa'
                    "
                    :description="
                        canUpdate
                            ? 'Confirme o NIF e a morada que vão aparecer nas suas facturas.'
                            : 'Consulte os dados fiscais e o estado da configuração da empresa.'
                    "
                >
                    <template #meta>
                        <StatusBadge
                            :label="
                                company.status === 'homologation'
                                    ? 'Perfil configurado'
                                    : company.status_label
                            "
                            :tone="profileIsConfigured ? 'success' : 'warning'"
                        />
                    </template>
                    <template #actions>
                        <CompanyDocumentSamples
                            v-if="
                                canUpdateLogo &&
                                documentSamples?.length &&
                                page.props.currentWorkspace
                            "
                            :key="page.props.currentWorkspace.public_id"
                            :workspace="page.props.currentWorkspace.public_id"
                            :options="documentSamples"
                        />
                        <AppButton
                            variant="outline"
                            :href="
                                userGuideIndex.url({
                                    query: { chapter: 'empresa' },
                                })
                            "
                        >
                            <BookOpen class="size-4" aria-hidden="true" /> Guia
                            passo a passo
                        </AppButton>
                        <AppButton variant="outline" :href="dashboard.url()">
                            Voltar ao painel
                        </AppButton>
                    </template>
                </PageHeader>

                <CompanySetupProgress
                    :progress="setupProgress"
                    :taxpayer-key-state="taxpayerKeyState"
                    on-company-page
                />

                <div
                    v-if="flashSuccess"
                    class="flex items-center gap-3 rounded-2xl bg-emerald-50 p-4 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20"
                    role="status"
                >
                    <Check class="size-5 shrink-0" aria-hidden="true" />
                    {{ flashSuccess }}
                </div>

                <Form
                    v-if="profileReminderPending"
                    v-bind="cancelReminder.form()"
                    :options="{ preserveScroll: true, preserveState: true }"
                    @before="markOwnVisit"
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                    #default="{ processing }"
                >
                    <span
                        >O seu lembrete por email será cancelado quando concluir
                        o perfil.</span
                    >
                    <button
                        type="submit"
                        :disabled="processing"
                        class="inline-flex min-h-11 items-center rounded font-semibold text-[var(--ui-ink)] underline-offset-4 focus-ring hover:underline disabled:opacity-60"
                    >
                        {{ processing ? 'A cancelar…' : 'Cancelar lembrete' }}
                    </button>
                </Form>

                <div
                    class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]"
                >
                    <Form
                        id="company-profile"
                        ref="companyForm"
                        novalidate
                        @before="markOwnVisit"
                        @input="clearFieldError"
                        @finish="focusProfileError"
                        v-bind="onboardingUpdate.form()"
                        :options="{ preserveScroll: true }"
                        set-defaults-on-success
                        @success="syncSavedProfile"
                        class="scroll-mt-2 space-y-6"
                        #default="{ errors, processing, isDirty }"
                    >
                        <section class="rounded-2xl surface">
                            <div
                                class="flex gap-3.5 border-b border-[var(--ui-line)] p-5 sm:p-6"
                            >
                                <span
                                    class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-wash)] text-[var(--ui-ink-2)]"
                                >
                                    <Building2
                                        class="size-5"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div>
                                    <h2
                                        class="font-semibold text-zinc-950 dark:text-white"
                                    >
                                        Identidade legal
                                    </h2>
                                    <p
                                        v-if="canUpdate"
                                        class="mt-1 text-sm/6 text-zinc-500 dark:text-zinc-400"
                                    >
                                        Use o NIF de 10 dígitos ou o BI do
                                        titular, com as letras e os zeros
                                        iniciais. A Facturac consulta o nome e o
                                        regime de IVA na AGT.
                                    </p>
                                    <p
                                        v-else
                                        class="mt-1 flex items-start gap-2 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                    >
                                        <LockKeyhole
                                            class="mt-0.5 size-4 shrink-0"
                                            aria-hidden="true"
                                        />Só para consulta. Para corrigir os
                                        dados fiscais, contacte o apoio.
                                    </p>
                                </div>
                            </div>

                            <p
                                v-if="
                                    nifNotice &&
                                    profile.tax_identification_number ===
                                        company.tax_identification_number
                                "
                                role="status"
                                class="mx-5 mt-4 rounded-lg bg-amber-50 px-4 py-3 text-sm/5 text-amber-900 sm:mx-6 dark:bg-amber-400/10 dark:text-amber-200"
                            >
                                {{ nifNotice }}
                            </p>
                            <fieldset
                                :disabled="!canUpdate || processing"
                                class="grid grid-cols-1 gap-x-5 gap-y-5 p-5 sm:grid-cols-6 sm:p-6 disabled:[&_:disabled]:text-[var(--ui-ink-2)]"
                            >
                                <FormField
                                    class="sm:col-span-2"
                                    for="tax-id"
                                    label="NIF ou BI"
                                    :error="errors.tax_identification_number"
                                    error-id="tax-id-error"
                                    ><input
                                        id="tax-id"
                                        :aria-invalid="
                                            !!errors.tax_identification_number
                                        "
                                        :aria-describedby="
                                            errors.tax_identification_number
                                                ? 'tax-id-error'
                                                : undefined
                                        "
                                        name="tax_identification_number"
                                        type="text"
                                        inputmode="text"
                                        required
                                        v-model="
                                            profile.tax_identification_number
                                        "
                                        class="block form-input font-mono uppercase"
                                /></FormField>
                                <FormField
                                    class="sm:col-span-4"
                                    for="legal-name"
                                    label="Denominação social"
                                    :error="errors.legal_name"
                                    error-id="legal-name-error"
                                    ><input
                                        id="legal-name"
                                        :aria-invalid="!!errors.legal_name"
                                        :aria-describedby="
                                            errors.legal_name
                                                ? 'legal-name-error'
                                                : undefined
                                        "
                                        name="legal_name"
                                        type="text"
                                        autocomplete="organization"
                                        required
                                        v-model="profile.legal_name"
                                        class="block form-input"
                                /></FormField>
                                <TaxpayerLookup
                                    v-if="canUpdate"
                                    class="sm:col-span-6"
                                    purpose="company"
                                    :number="profile.tax_identification_number"
                                    v-model:name="profile.legal_name"
                                    @reset="resetTaxpayer"
                                    @matched="applyRegime"
                                />
                                <FormField
                                    class="sm:col-span-4"
                                    for="trade-name"
                                    label="Nome comercial"
                                    optional
                                    :error="errors.trade_name"
                                    error-id="trade-name-error"
                                    ><input
                                        id="trade-name"
                                        :aria-invalid="!!errors.trade_name"
                                        :aria-describedby="
                                            errors.trade_name
                                                ? 'trade-name-error'
                                                : undefined
                                        "
                                        name="trade_name"
                                        type="text"
                                        v-model="profile.trade_name"
                                        class="block form-input"
                                /></FormField>
                                <FormField
                                    class="sm:col-span-2"
                                    for="cae"
                                    label="CAE principal"
                                    optional
                                    :error="errors.main_cae_code"
                                    error-id="cae-error"
                                    ><input
                                        id="cae"
                                        :aria-invalid="!!errors.main_cae_code"
                                        :aria-describedby="
                                            errors.main_cae_code
                                                ? 'cae-error'
                                                : undefined
                                        "
                                        name="main_cae_code"
                                        type="text"
                                        v-model="profile.main_cae_code"
                                        class="block form-input font-mono uppercase"
                                        placeholder="Ex.: 62010"
                                /></FormField>
                                <div
                                    class="grid gap-x-5 gap-y-3 border-t border-[var(--ui-hairline)] pt-5 sm:col-span-6 sm:grid-cols-2"
                                >
                                    <div>
                                        <label
                                            for="tax-regime"
                                            class="field-label"
                                            >Regime de IVA</label
                                        >
                                        <SelectInput
                                            id="tax-regime"
                                            :invalid="!!errors.tax_regime"
                                            :describedby="
                                                errors.tax_regime
                                                    ? 'tax-regime-error'
                                                    : undefined
                                            "
                                            :disabled="!!matchedRegime"
                                            v-model="profile.tax_regime"
                                            name="tax_regime"
                                            class="mt-2"
                                            :options="taxRegimeOptions"
                                            placeholder="Escolha o regime do seu cadastro"
                                            @update:model-value="
                                                regimeConfirmed = false;
                                                companyForm?.clearErrors(
                                                    'tax_regime',
                                                );
                                            "
                                        />
                                        <FormError
                                            id="tax-regime-error"
                                            :message="errors.tax_regime"
                                        />
                                        <p
                                            class="mt-2 text-xs/5 text-[var(--ui-ink-2)]"
                                        >
                                            {{
                                                matchedRegime
                                                    ? 'Regime indicado pela AGT para este NIF.'
                                                    : 'Confira o regime no Portal do Contribuinte.'
                                            }}
                                        </p>
                                    </div>
                                    <div class="min-w-0">
                                        <p
                                            v-if="profile.tax_regime"
                                            class="text-[0.8125rem]/5 text-[var(--ui-ink-2)] sm:mt-0.5"
                                            aria-live="polite"
                                        >
                                            <template
                                                v-if="
                                                    profile.tax_regime ===
                                                    'general'
                                                "
                                                >A taxa normal é 14%. Reveja as
                                                taxas reduzidas e isenções
                                                aplicáveis a cada
                                                venda.</template
                                            >
                                            <template
                                                v-else-if="
                                                    profile.tax_regime ===
                                                    'simplified'
                                                "
                                                >O cliente não paga IVA em
                                                separado. Em Hoje, consulte a
                                                estimativa de 7% sobre os
                                                recebimentos.</template
                                            >
                                            <template v-else
                                                >A factura indica IVA - Regime
                                                de Exclusão e não soma IVA ao
                                                preço.</template
                                            >
                                        </p>
                                        <label
                                            v-if="canUpdate"
                                            class="mt-2 flex min-h-11 cursor-pointer items-start gap-2.5 text-[0.8125rem]/5 font-medium max-sm:mt-3"
                                            for="tax-regime-confirmed"
                                        >
                                            <input
                                                id="tax-regime-confirmed"
                                                v-model="regimeConfirmed"
                                                name="tax_regime_confirmed"
                                                type="checkbox"
                                                value="1"
                                                required
                                                class="form-checkbox mt-0.5 shrink-0 self-start"
                                                :aria-invalid="
                                                    !!errors.tax_regime_confirmed
                                                "
                                                aria-describedby="tax-regime-confirmed-error"
                                            />
                                            Confirmo que o nome, o NIF ou BI e o
                                            regime de IVA correspondem ao meu
                                            cadastro fiscal.
                                        </label>
                                        <FormError
                                            id="tax-regime-confirmed-error"
                                            :message="
                                                errors.tax_regime_confirmed
                                            "
                                        />
                                    </div>
                                </div>
                            </fieldset>
                        </section>

                        <section class="rounded-2xl surface">
                            <div
                                class="flex gap-3.5 border-b border-[var(--ui-line)] p-5 sm:p-6"
                            >
                                <span
                                    class="grid size-10 shrink-0 place-items-center rounded-xl bg-amber-100 text-amber-800 dark:bg-amber-400/10 dark:text-amber-300"
                                >
                                    <MapPin class="size-5" aria-hidden="true" />
                                </span>
                                <div>
                                    <h2
                                        class="font-semibold text-zinc-950 dark:text-white"
                                    >
                                        Estabelecimento principal
                                    </h2>
                                    <p
                                        class="mt-1 text-sm/6 text-zinc-500 dark:text-zinc-400"
                                    >
                                        É daqui que saem as suas facturas. Pode
                                        acrescentar mais estabelecimentos quando
                                        precisar.
                                    </p>
                                </div>
                            </div>

                            <fieldset
                                :disabled="!canUpdate || processing"
                                class="grid grid-cols-1 gap-x-5 gap-y-5 p-5 sm:grid-cols-6 sm:p-6 disabled:[&_:disabled]:text-[var(--ui-ink-2)]"
                            >
                                <FormField
                                    class="sm:col-span-2"
                                    for="establishment-code"
                                    label="Código interno"
                                    :error="errors.establishment_code"
                                    error-id="establishment-code-error"
                                    ><input
                                        id="establishment-code"
                                        :aria-invalid="
                                            !!errors.establishment_code
                                        "
                                        :aria-describedby="
                                            errors.establishment_code
                                                ? 'establishment-code-error'
                                                : undefined
                                        "
                                        name="establishment_code"
                                        type="text"
                                        required
                                        v-model="profile.establishment_code"
                                        class="block form-input font-mono uppercase"
                                /></FormField>
                                <FormField
                                    class="sm:col-span-4"
                                    for="establishment-name"
                                    label="Nome do estabelecimento"
                                    :error="errors.establishment_name"
                                    error-id="establishment-name-error"
                                    ><input
                                        id="establishment-name"
                                        :aria-invalid="
                                            !!errors.establishment_name
                                        "
                                        :aria-describedby="
                                            errors.establishment_name
                                                ? 'establishment-name-error'
                                                : undefined
                                        "
                                        name="establishment_name"
                                        type="text"
                                        required
                                        v-model="profile.establishment_name"
                                        class="block form-input"
                                /></FormField>
                                <FormField
                                    class="sm:col-span-6"
                                    for="address-line"
                                    label="Morada"
                                    :error="errors.address_line"
                                    error-id="address-line-error"
                                    ><input
                                        id="address-line"
                                        :aria-invalid="!!errors.address_line"
                                        :aria-describedby="
                                            errors.address_line
                                                ? 'address-line-error'
                                                : undefined
                                        "
                                        name="address_line"
                                        type="text"
                                        autocomplete="street-address"
                                        required
                                        v-model="profile.address_line"
                                        class="block form-input"
                                /></FormField>
                                <FormField
                                    class="sm:col-span-4"
                                    for="municipality"
                                    label="Município"
                                    :error="errors.municipality"
                                    error-id="municipality-error"
                                    ><input
                                        id="municipality"
                                        :aria-invalid="!!errors.municipality"
                                        :aria-describedby="
                                            errors.municipality
                                                ? 'municipality-error'
                                                : undefined
                                        "
                                        name="municipality"
                                        type="text"
                                        required
                                        v-model="profile.municipality"
                                        class="block form-input"
                                /></FormField>
                                <FormField
                                    class="sm:col-span-2"
                                    for="province-code"
                                    label="Província"
                                    error-id="province-code-error"
                                    :error="errors.province_code"
                                    ><SelectInput
                                        id="province-code"
                                        :invalid="!!errors.province_code"
                                        :describedby="
                                            errors.province_code
                                                ? 'province-code-error'
                                                : undefined
                                        "
                                        @update:model-value="
                                            companyForm?.clearErrors(
                                                'province_code',
                                            )
                                        "
                                        v-model="profile.province_code"
                                        name="province_code"
                                        :options="provinceOptions"
                                        placeholder="Escolha a província"
                                /></FormField>
                                <CompanyPhoneField
                                    v-if="canUpdate && companyContact"
                                    v-model="phone"
                                    class="sm:col-span-6"
                                    :error="errors.contact_phone"
                                />
                            </fieldset>

                            <div
                                class="flex flex-col gap-3 border-t border-zinc-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-7 dark:border-white/10"
                            >
                                <p
                                    v-if="!canUpdate"
                                    class="flex items-center gap-2 text-sm text-amber-700 dark:text-amber-300"
                                >
                                    <LockKeyhole
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    Este perfil está protegido contra
                                    alterações.
                                </p>
                                <p
                                    v-else
                                    class="text-xs text-zinc-500 dark:text-zinc-400"
                                >
                                    {{
                                        isDirty
                                            ? 'Existem alterações por guardar.'
                                            : 'Confirme os dados e guarde para continuar.'
                                    }}
                                </p>
                                <AppButton
                                    variant="ink"
                                    v-if="canUpdate"
                                    type="submit"
                                    :disabled="processing"
                                >
                                    <LoaderCircle
                                        v-if="processing"
                                        class="size-4 animate-spin"
                                        aria-hidden="true"
                                    />
                                    {{
                                        processing
                                            ? 'A guardar…'
                                            : 'Guardar perfil da empresa'
                                    }}
                                </AppButton>
                            </div>
                        </section>
                    </Form>
                    <aside class="space-y-5 self-start">
                        <Form
                            v-if="!canUpdate && companyContact?.company"
                            ref="contactForm"
                            v-bind="contact.form()"
                            @before="markOwnVisit"
                            :options="{ preserveScroll: true }"
                            set-defaults-on-success
                            @success="phone = companyContact?.phone ?? ''"
                            class="space-y-4 rounded-2xl surface p-5"
                            #default="{
                                errors,
                                processing,
                                isDirty,
                                clearErrors,
                            }"
                        >
                            <input
                                type="hidden"
                                name="company"
                                :value="companyContact.company"
                            />
                            <CompanyPhoneField
                                v-model="phone"
                                :error="errors.contact_phone"
                                :disabled="processing"
                                @update:model-value="
                                    clearErrors('contact_phone')
                                "
                            />
                            <FormError :message="errors.company" />
                            <AppButton
                                type="submit"
                                variant="outline"
                                :disabled="processing || !isDirty"
                            >
                                {{
                                    processing
                                        ? 'A guardar…'
                                        : 'Guardar contacto'
                                }}
                            </AppButton>
                        </Form>
                        <details
                            class="group/options overflow-hidden rounded-2xl surface"
                        >
                            <summary
                                class="flex cursor-pointer list-none items-center gap-3 p-5 text-sm font-semibold text-[var(--ui-ink)] focus-ring -outline-offset-2 transition hover:bg-[var(--ui-wash)] [&::-webkit-details-marker]:hidden"
                            >
                                <span class="flex-1"
                                    >Logótipo, banco e arquivo<span
                                        class="mt-1 block text-xs font-normal text-[var(--ui-ink-3)]"
                                        >Opções adicionais</span
                                    ></span
                                >
                                <ChevronDown
                                    class="size-4 shrink-0 text-[var(--ui-ink-3)] group-open/options:rotate-180 motion-safe:transition-transform"
                                    aria-hidden="true"
                                />
                            </summary>
                            <p
                                class="px-5 pt-1 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                            >
                                Pode tratar destas opções mais tarde. Não
                                impedem a preparação do acesso à AGT.
                            </p>
                            <div
                                class="mt-4 divide-y divide-[var(--ui-line)] border-t border-[var(--ui-line)]"
                            >
                                <CompanyLogoEditor
                                    :key="company.tax_identification_number"
                                    :can-update="canUpdateLogo"
                                    :has-logo="company.has_logo"
                                    :has-profile="!!company.legal_name"
                                    :version="company.logo_updated_at"
                                    @pending="logoPending = $event"
                                />

                                <section class="p-5">
                                    <div class="flex gap-4">
                                        <span
                                            class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ui-wash)] text-[var(--ui-ink-2)]"
                                        >
                                            <FileCode2
                                                class="size-5"
                                                aria-hidden="true"
                                            />
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <h2
                                                class="font-semibold text-zinc-950 dark:text-white"
                                            >
                                                Ficheiro SAF-T (AO)
                                            </h2>
                                            <p
                                                class="mt-1 max-w-xl text-sm/6 text-zinc-500 dark:text-zinc-400"
                                            >
                                                Exportação para arquivo e
                                                revisão contabilística. Escolha
                                                o período e guarde o XML.
                                            </p>

                                            <div
                                                class="mt-4 flex flex-wrap items-end gap-3"
                                            >
                                                <div class="w-40">
                                                    <label
                                                        class="block text-xs font-medium text-zinc-700 dark:text-zinc-300"
                                                        >De</label
                                                    >
                                                    <DateInput
                                                        v-model="saftFrom"
                                                        class="mt-1.5"
                                                        :clearable="false"
                                                        aria-label="Início do período SAF-T"
                                                    />
                                                </div>
                                                <div class="w-40">
                                                    <label
                                                        class="block text-xs font-medium text-zinc-700 dark:text-zinc-300"
                                                        >Até</label
                                                    >
                                                    <DateInput
                                                        v-model="saftTo"
                                                        class="mt-1.5"
                                                        :clearable="false"
                                                        :min-date="saftFrom"
                                                        aria-label="Fim do período SAF-T"
                                                    />
                                                </div>
                                                <AppButton
                                                    variant="gold"
                                                    external
                                                    :href="saftUrl"
                                                >
                                                    <Download
                                                        class="size-4"
                                                        aria-hidden="true"
                                                    />
                                                    Gerar SAF-T
                                                </AppButton>
                                            </div>
                                        </div>
                                    </div>
                                </section>

                                <section
                                    class="p-5"
                                    aria-labelledby="bank-details-heading"
                                >
                                    <h2
                                        id="bank-details-heading"
                                        class="font-semibold text-zinc-950 dark:text-white"
                                    >
                                        Dados bancários
                                    </h2>
                                    <p
                                        class="mt-1 text-sm/6 text-zinc-500 dark:text-zinc-400"
                                    >
                                        Os dados bancários só aparecem nas
                                        facturas e notas de débito por pagar se
                                        indicar o IBAN ou o número da conta. As
                                        alterações aplicam-se apenas aos
                                        próximos documentos.
                                    </p>
                                    <form
                                        class="mt-5 space-y-4"
                                        id="bank-details-form"
                                        @submit.prevent="saveBankDetails"
                                    >
                                        <FormField
                                            v-for="field in bankFields"
                                            :key="field.name"
                                            :for="field.name"
                                            :label="field.label"
                                            :optional="field.optional"
                                            :error="banking.errors[field.name]"
                                            :error-id="`${field.name}-error`"
                                        >
                                            <input
                                                :id="field.name"
                                                v-model="banking[field.name]"
                                                :name="field.name"
                                                :maxlength="field.max"
                                                :disabled="
                                                    !canUpdateBankDetails
                                                "
                                                type="text"
                                                class="block form-input"
                                                :aria-invalid="
                                                    !!banking.errors[field.name]
                                                "
                                                :aria-describedby="
                                                    banking.errors[field.name]
                                                        ? `${field.name}-error`
                                                        : undefined
                                                "
                                            />
                                        </FormField>
                                        <AppButton
                                            variant="gold"
                                            v-if="canUpdateBankDetails"
                                            type="submit"
                                            :disabled="banking.processing"
                                        >
                                            {{
                                                banking.processing
                                                    ? 'A guardar…'
                                                    : 'Guardar dados bancários'
                                            }}
                                        </AppButton>
                                        <p v-else class="text-sm text-zinc-500">
                                            Um administrador pode configurar os
                                            dados bancários depois de guardar o
                                            perfil da empresa.
                                        </p>
                                    </form>
                                </section>
                            </div>
                        </details>
                    </aside>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
