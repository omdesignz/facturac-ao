<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ShieldCheck,
    ArrowUpRight,
    CalendarClock,
    FileCheck2,
    Plus,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import CompanySetupProgress from '@/components/CompanySetupProgress.vue';
import type { SetupProgress } from '@/components/CompanySetupProgress.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import DeviceKeyManager from '@/components/DeviceKeyManager.vue';
import PageHeader from '@/components/PageHeader.vue';
import SeriesFields from '@/components/SeriesFields.vue';
import SeriesOfficeSelect from '@/components/SeriesOfficeSelect.vue';
import type { SeriesOffice } from '@/components/SeriesOfficeSelect.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import type { VerifiedStorage } from '@/lib/device-key-store';
import { useSeriesRefresh } from '@/lib/production-series';
import type { ProductionSeries } from '@/lib/production-series';
import type { KeyState } from '@/lib/taxpayer-key';
import { show as showConnection } from '@/routes/agt/connection';

import { create as createInvoice } from '@/routes/invoices';

const props = defineProps<{
    deviceStorage?: VerifiedStorage | null;
    companySeries?: ProductionSeries[];
    deviceApproval: {
        company: string;
        series: string | null;
        establishment?: string;
        offices?: SeriesOffice[];
        live: boolean;
        currentYear: number;
        years: number[];
        choices?: { value: string; label: string; years: number[] }[];
        otherSeries: {
            type?: string;
            code: string;
            year: number;
            available: boolean;
        }[];
    } | null;
    productionSigning: {
        type?: string;
        series: string;
        year: number;
        establishment: string;
        next: number;
        verified_at: string;
    } | null;
    taxpayerKeyState: KeyState | null;
    setupProgress: SetupProgress;
    requestedOffice?: string | null;
    companyName: string;
}>();

useSeriesRefresh(props.deviceApproval?.company ?? '', [
    'companySeries',
    'productionSigning',
    'deviceApproval',
    'setupProgress',
]);
const otherOffices = computed(() =>
    (props.companySeries ?? []).filter(
        (row) => row.establishment !== props.deviceApproval?.establishment,
    ),
);
const selectedSummary = computed(() =>
    props.companySeries?.find(
        (row) => row.public_id === props.deviceApproval?.series,
    ),
);
const switching = ref(false);
const site = computed(() =>
    props.deviceApproval?.offices?.find(
        (office) => office.id === props.deviceApproval?.establishment,
    ),
);
function selectSite(id: string) {
    if (switching.value || id === site.value?.id) {
        return;
    }

    switching.value = true;
    router.visit(showConnection.url({ query: { estabelecimento: id } }), {
        preserveScroll: true,
        fresh: true,
        onFinish: () => {
            switching.value = false;
        },
    });
}
const choices = computed(() => props.deviceApproval?.choices ?? []);
const signingStatus = computed(() => {
    if (site.value?.representative_required) {
        return 'Apenas consulta';
    }

    if (props.deviceApproval?.live) {
        return 'Emissão com aprovação';
    }

    if (site.value && !site.value.number && !props.productionSigning) {
        return 'Falta o número da agência';
    }

    if (!props.productionSigning) {
        return 'Sem série autorizada';
    }

    if (
        selectedSummary.value &&
        !['available', 'future'].includes(selectedSummary.value.status)
    ) {
        return selectedSummary.value.label;
    }

    if (
        props.deviceApproval &&
        props.productionSigning.year > props.deviceApproval.currentYear
    ) {
        return 'Série futura';
    }

    return 'Emissão indisponível';
});
const selected = ref('');
const choice = computed(
    () =>
        choices.value.find((item) => item.value === selected.value) ??
        choices.value[0],
);
const selectedYear = ref<number>();
const year = computed(
    () =>
        choice.value?.years.find((y) => y === selectedYear.value) ??
        choice.value?.years[0],
);

function formatDate(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('pt-AO', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Africa/Luanda',
    }).format(new Date(value));
}
</script>

<template>
    <AppLayout>
        <Head title="Ligação AGT" />

        <div class="px-4 py-6 sm:px-6 lg:px-8 lg:py-7">
            <div class="page-shell space-y-6">
                <PageHeader
                    eyebrow="Facturação"
                    title="Ligação à AGT"
                    :description="companyName"
                >
                    <template
                        v-if="
                            deviceApproval?.offices &&
                            deviceApproval.establishment
                        "
                        #actions
                    >
                        <SeriesOfficeSelect
                            class="w-full lg:w-80"
                            :model-value="deviceApproval.establishment"
                            :offices="deviceApproval.offices"
                            :disabled="switching"
                            @update:model-value="selectSite"
                        />
                    </template>
                </PageHeader>
                <CompanySetupProgress
                    :progress="setupProgress"
                    :requested-office="requestedOffice"
                    :office="site"
                    :taxpayer-key-state="taxpayerKeyState"
                    on-connection-page
                />
                <section
                    v-if="deviceApproval"
                    id="authorized-series"
                    aria-labelledby="device-title"
                    class="scroll-mt-20 rounded-2xl surface p-5 sm:p-6"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <h2
                            id="device-title"
                            class="flex min-w-0 items-center gap-2 text-lg font-semibold"
                        >
                            <ShieldCheck
                                class="size-5 text-emerald-600 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            <span class="min-w-0 wrap-anywhere"
                                >Séries e assinatura<span
                                    v-if="site"
                                    class="font-normal text-[var(--ui-ink-3)]"
                                >
                                    · {{ site.name }}</span
                                ></span
                            >
                        </h2>
                        <StatusBadge
                            :label="signingStatus"
                            :tone="deviceApproval?.live ? 'success' : 'neutral'"
                        />
                    </div>
                    <p
                        v-if="site?.representative_required"
                        class="mt-2 text-sm/6 text-[var(--ui-ink-2)]"
                    >
                        Pode consultar as séries e preparar rascunhos. Peça a um
                        representante deste estabelecimento que aprove os
                        documentos ou peça uma nova série.
                    </p>
                    <p
                        v-else
                        class="mt-2 text-sm/6 text-zinc-600 dark:text-zinc-400"
                    >
                        Cada assinatura requer aprovação do representante no
                        dispositivo. A chave privada fica consigo.
                    </p>
                    <dl
                        v-if="productionSigning"
                        class="mt-5 grid grid-cols-2 gap-x-4 gap-y-5 rounded-xl bg-[var(--ui-wash)] p-4 text-[0.84375rem] sm:grid-cols-4 sm:p-5 [&_dd]:wrap-anywhere [&_dt]:text-xs [&_dt]:text-[var(--ui-ink-3)]"
                    >
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">
                                Série {{ productionSigning.type ?? 'FT' }} ·
                                {{ productionSigning.year }}
                            </dt>
                            <dd class="mt-1 font-semibold break-all">
                                {{ productionSigning.series }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">
                                Agência da série
                            </dt>
                            <dd class="mt-1 font-semibold">
                                {{ productionSigning.establishment }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">
                                Próximo número
                            </dt>
                            <dd class="mt-1 font-semibold tabular-nums">
                                {{ productionSigning.next }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">
                                Ligação verificada
                            </dt>
                            <dd class="mt-1 font-semibold">
                                {{ formatDate(productionSigning.verified_at) }}
                            </dd>
                        </div>
                    </dl>
                    <template v-if="productionSigning">
                        <p
                            v-if="
                                productionSigning.year >
                                    deviceApproval.currentYear &&
                                (!selectedSummary ||
                                    selectedSummary.status === 'future')
                            "
                            class="mt-3 text-sm"
                        >
                            Série válida a partir de 1 de Janeiro de
                            {{ productionSigning.year }} (hora de Luanda).
                        </p>
                        <p
                            v-else-if="
                                productionSigning.year <
                                deviceApproval.currentYear
                            "
                            class="mt-3 text-sm"
                        >
                            Ano encerrado para emissão.
                        </p>
                        <ul
                            v-if="deviceApproval.otherSeries.length"
                            aria-label="Outras séries autorizadas"
                            class="mt-4 divide-y divide-[var(--ui-line)]"
                        >
                            <li
                                v-for="item in deviceApproval.otherSeries"
                                :key="item.code"
                                class="flex flex-wrap items-center gap-3 py-3 text-[0.8125rem]"
                            >
                                <span
                                    :class="[
                                        'grid size-9 shrink-0 place-items-center rounded-xl',
                                        item.year ===
                                            deviceApproval.currentYear &&
                                        item.available
                                            ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                                            : 'bg-[var(--ui-wash)] text-[var(--ui-ink-3)]',
                                    ]"
                                >
                                    <CalendarClock
                                        v-if="
                                            item.year !==
                                            deviceApproval.currentYear
                                        "
                                        class="size-[1.125rem]"
                                        aria-hidden="true"
                                    />
                                    <FileCheck2
                                        v-else
                                        class="size-[1.125rem]"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div class="min-w-[min(100%,10rem)] flex-1">
                                    <p
                                        class="flex flex-wrap items-center gap-x-2 gap-y-0.5 font-semibold text-[var(--ui-ink)]"
                                    >
                                        {{ item.type ?? 'FT' }} ·
                                        {{ item.year }}
                                        <span
                                            class="font-mono font-medium wrap-anywhere text-[var(--ui-ink-2)]"
                                            >{{ item.code }}</span
                                        >
                                    </p>
                                    <p
                                        class="mt-1 text-xs/5 text-[var(--ui-ink-3)]"
                                    >
                                        <template
                                            v-if="
                                                item.year >
                                                deviceApproval.currentYear
                                            "
                                            >Válida a partir de 1 de Janeiro de
                                            {{ item.year }} (hora de
                                            Luanda)</template
                                        >
                                        <template
                                            v-else-if="
                                                item.year <
                                                deviceApproval.currentYear
                                            "
                                            >Ano encerrado para
                                            emissão</template
                                        >
                                        <template v-else>{{
                                            item.available
                                                ? 'Ano actual'
                                                : 'Série indisponível para emissão'
                                        }}</template>
                                    </p>
                                </div>
                                <Link
                                    v-if="
                                        deviceApproval.live &&
                                        item.available &&
                                        item.year === deviceApproval.currentYear
                                    "
                                    class="inline-flex min-h-9 items-center gap-1.5 rounded-lg px-2 font-semibold text-[var(--ui-ink)] focus-ring transition hover:bg-[var(--ui-wash)] pointer-coarse:min-h-11"
                                    :href="
                                        createInvoice.url({
                                            query: {
                                                type: item.type ?? 'FT',
                                                estabelecimento: site?.id,
                                            },
                                        })
                                    "
                                >
                                    Preparar {{ item.type ?? 'FT' }}
                                    <ArrowUpRight
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </li>
                        </ul>
                        <p
                            v-if="!site?.representative_required"
                            class="mt-3 text-sm/6 text-[var(--ui-ink-2)]"
                        >
                            A numeração é independente por estabelecimento, tipo
                            e ano. Para testar sem emitir, guarde o rascunho,
                            seleccione a série do ano actual e escolha Simular
                            assinatura.
                        </p>
                    </template>
                    <div
                        v-if="
                            !site?.representative_required &&
                            choice &&
                            year &&
                            !switching
                        "
                        class="mt-5 space-y-4 rounded-xl border border-[var(--ui-line)] p-4 sm:p-5"
                    >
                        <h3
                            class="flex items-center gap-2 text-[0.9375rem] font-semibold tracking-[-0.015em]"
                        >
                            <span
                                class="grid size-7 place-items-center rounded-lg bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]"
                                ><Plus
                                    class="size-4"
                                    :stroke-width="2.2"
                                    aria-hidden="true" /></span
                            >{{
                                productionSigning
                                    ? 'Pedir outra série'
                                    : 'Pedir a primeira série deste estabelecimento'
                            }}
                        </h3>
                        <SeriesFields
                            :types="choices"
                            :years="choice.years"
                            :document-type="choice.value"
                            :year="year"
                            @update:document-type="
                                selected = $event;
                                selectedYear = undefined;
                            "
                            @update:year="selectedYear = $event"
                        />
                        <p class="text-sm/6">
                            {{
                                year === deviceApproval.currentYear
                                    ? 'Série válida até 31 de Dezembro de ' +
                                      year +
                                      '.'
                                    : 'Série válida a partir de 1 de Janeiro de ' +
                                      year +
                                      ' (hora de Luanda).'
                            }}
                            O pedido exige aprovação do representante e não
                            emite documentos.
                        </p>
                        <DeviceApproval
                            :key="(site?.id ?? '') + choice.value + year"
                            purpose="series"
                            :expected-office="site?.number ?? undefined"
                            :allow-saved-series="!!deviceStorage"
                            :context="{
                                company: deviceApproval.company,
                                ...(site ? { establishment: site.id } : {}),
                                year,
                                document_type: choice.value,
                            }"
                        />
                    </div>
                    <DeviceKeyManager
                        v-if="deviceStorage"
                        :key="deviceStorage.company + deviceStorage.account"
                        class="mt-5"
                        :settings="deviceStorage"
                        :nif="deviceStorage.nif"
                        :fingerprint="deviceStorage.fingerprint"
                    />
                    <div
                        v-if="
                            deviceApproval.series &&
                            !site?.representative_required &&
                            productionSigning &&
                            !switching &&
                            (productionSigning.type ?? 'FT') === 'FT' &&
                            (!selectedSummary ||
                                ['available', 'future'].includes(
                                    selectedSummary.status,
                                ))
                        "
                        class="mt-5 flex flex-wrap items-center gap-3"
                    >
                        <DeviceApproval
                            :key="deviceApproval.series"
                            purpose="simulation"
                            :context="{
                                company: deviceApproval.company,
                                series: deviceApproval.series,
                            }"
                        />
                    </div>
                </section>
                <section
                    v-if="otherOffices.length"
                    class="rounded-2xl surface p-5 sm:p-6"
                    aria-labelledby="more-series"
                >
                    <h2
                        id="more-series"
                        class="font-semibold text-[var(--ui-ink)]"
                    >
                        Séries noutros estabelecimentos
                    </h2>
                    <p class="mt-1 text-sm leading-6 text-[var(--ui-ink-2)]">
                        Cada série pertence ao local autorizado. Seleccione um
                        estabelecimento para consultar os detalhes.
                    </p>
                    <ul class="mt-3 divide-y divide-[var(--ui-line)]">
                        <li
                            v-for="row in otherOffices"
                            :key="row.public_id"
                            class="flex flex-wrap items-center gap-x-4 gap-y-1.5 py-3 text-sm"
                        >
                            <div class="min-w-0 flex-1 basis-44 wrap-anywhere">
                                <p class="font-medium text-[var(--ui-ink)]">
                                    {{ row.site }}
                                </p>
                                <p class="mt-1 text-xs text-[var(--ui-ink-2)]">
                                    {{ row.type }} · {{ row.year }} ·
                                    <span class="font-mono">{{
                                        row.code
                                    }}</span>
                                </p>
                            </div>
                            <StatusBadge
                                :tone="
                                    row.status === 'available'
                                        ? 'success'
                                        : 'neutral'
                                "
                                :label="row.label"
                            />
                            <Link
                                v-if="row.status !== 'inactive'"
                                :href="
                                    showConnection.url({
                                        query: {
                                            estabelecimento: row.establishment,
                                        },
                                    })
                                "
                                class="inline-flex min-h-10 items-center gap-1 rounded px-2 font-medium focus-ring hover:bg-[var(--ui-wash)]"
                                :aria-label="
                                    'Ver ' + row.code + ' em ' + row.site
                                "
                                >Ver série
                                <ArrowUpRight class="size-4" aria-hidden="true"
                            /></Link>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
