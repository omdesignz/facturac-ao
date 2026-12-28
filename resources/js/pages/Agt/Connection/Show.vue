<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ShieldCheck } from '@lucide/vue';
import CompanySetupProgress from '@/components/CompanySetupProgress.vue';
import type { SetupProgress } from '@/components/CompanySetupProgress.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import DeviceKeyManager from '@/components/DeviceKeyManager.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import type { VerifiedStorage } from '@/lib/device-key-store';
import type { KeyState } from '@/lib/taxpayer-key';

defineProps<{
    deviceStorage?: VerifiedStorage | null;
    deviceApproval: {
        company: string;
        series: string;
        live: boolean;
        currentYear: number;
        years: number[];
        otherSeries: { code: string; year: number }[];
    } | null;
    productionSigning: {
        series: string;
        year: number;
        establishment: string;
        next: number;
        verified_at: string;
    } | null;
    taxpayerKeyState: KeyState | null;
    setupProgress: SetupProgress;
    companyName: string;
}>();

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
            <div class="page-shell space-y-8">
                <PageHeader
                    eyebrow="Facturação"
                    title="Ligação à AGT"
                    :description="companyName"
                />
                <CompanySetupProgress
                    :progress="setupProgress"
                    :taxpayer-key-state="taxpayerKeyState"
                    on-connection-page
                />
                <section
                    v-if="productionSigning"
                    id="authorized-series"
                    aria-labelledby="device-title"
                    class="rounded-2xl surface p-5 sm:p-7"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <h2
                            id="device-title"
                            class="flex items-center gap-2 text-lg font-semibold"
                        >
                            <ShieldCheck
                                class="size-5 text-emerald-600 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            Séries e assinatura
                        </h2>
                        <StatusBadge
                            :label="
                                deviceApproval?.live
                                    ? 'Emissão com aprovação'
                                    : 'Emissão indisponível'
                            "
                            :tone="deviceApproval?.live ? 'success' : 'neutral'"
                        />
                    </div>
                    <p class="mt-2 text-sm/6 text-zinc-600 dark:text-zinc-400">
                        Cada assinatura requer aprovação do representante no
                        dispositivo. A chave privada fica consigo.
                    </p>
                    <dl
                        class="mt-5 grid grid-cols-2 gap-4 border-t border-zinc-200 pt-4 text-sm sm:grid-cols-4 dark:border-zinc-800"
                    >
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">
                                Série FT · {{ productionSigning.year }}
                            </dt>
                            <dd class="mt-1 font-semibold break-all">
                                {{ productionSigning.series }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">
                                Estabelecimento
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
                    <template v-if="deviceApproval">
                        <p
                            v-if="
                                productionSigning.year >
                                deviceApproval.currentYear
                            "
                            class="mt-3 text-sm"
                        >
                            Emissão a partir de 1 de Janeiro de
                            {{ productionSigning.year }} (hora de Luanda).
                        </p>
                        <p
                            v-for="item in deviceApproval.otherSeries"
                            :key="item.code"
                            class="mt-3 text-sm"
                        >
                            <strong>{{ item.year }} · {{ item.code }}</strong>
                            {{
                                item.year > deviceApproval.currentYear
                                    ? ' · Emissão a partir de 1 de Janeiro de ' +
                                      item.year +
                                      ' (hora de Luanda)'
                                    : ' · Ano encerrado para emissão'
                            }}
                        </p>
                        <div
                            v-for="year in deviceApproval.years"
                            :key="year"
                            class="mt-4 rounded-xl border border-[var(--ui-line)] p-4"
                        >
                            <h3 class="font-semibold">
                                Pedir série FT para {{ year }}
                            </h3>
                            <p class="my-2 text-sm/6">
                                {{
                                    year === deviceApproval.currentYear
                                        ? 'Ano actual. Pode emitir até 31 de Dezembro de ' +
                                          year +
                                          '.'
                                        : 'Pode preparar agora e emitir a partir de 1 de Janeiro de ' +
                                          year +
                                          '.'
                                }}
                                A aprovação do representante é obrigatória. O
                                pedido não emite facturas.
                            </p>
                            <DeviceApproval
                                purpose="series"
                                :allow-saved-series="!!deviceStorage"
                                :context="{
                                    company: deviceApproval.company,
                                    year,
                                }"
                            />
                        </div>
                    </template>
                    <DeviceKeyManager
                        v-if="deviceStorage"
                        :key="deviceStorage.company + deviceStorage.account"
                        class="mt-5"
                        :settings="deviceStorage"
                        :nif="deviceStorage.nif"
                        :fingerprint="deviceStorage.fingerprint"
                    />
                    <div
                        v-if="deviceApproval"
                        class="mt-5 flex flex-wrap items-center gap-3"
                    >
                        <DeviceApproval
                            purpose="simulation"
                            :context="{
                                company: deviceApproval.company,
                                series: deviceApproval.series,
                            }"
                        />
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
