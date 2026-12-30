<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ArrowLeft, CircleCheck, Fingerprint, Smartphone } from '@lucide/vue';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatMinor } from '@/lib/pos';

const props = defineProps<{
    order: {
        company: string;
        name: string;
        checkout: string;
        series: string;
        code: string;
        type: string;
        label: string;
        year: number;
        establishment: string;
        site: string;
        total: number;
        register: string | null;
        expires: number;
    };
}>();
const number = ref('');
const uncertain = ref(false);
const dialog = ref<InstanceType<typeof DeviceApproval> | null>(null);
const amount = formatMinor(props.order.total) + ' Kz';
</script>

<template>
    <AppLayout>
        <Head title="Aprovar documento" />
        <div class="mx-auto max-w-xl px-4 py-8 sm:px-6 sm:py-12">
            <div class="flex items-center gap-2 text-sm text-[var(--ui-ink-2)]">
                <Smartphone class="size-4" aria-hidden="true" /> Aplicação móvel
                · Produção
            </div>
            <section
                class="mt-4 rounded-2xl surface p-5 sm:p-7"
                aria-live="polite"
            >
                <template v-if="number || uncertain">
                    <CircleCheck
                        v-if="number"
                        class="mb-4 size-8 text-[var(--ui-positive)]"
                        aria-hidden="true"
                    />
                    <h1 class="text-xl font-semibold text-[var(--ui-ink)]">
                        {{
                            number
                                ? 'Documento emitido'
                                : 'Confirme o resultado na aplicação'
                        }}
                    </h1>
                    <p v-if="number" class="mt-2 font-mono wrap-anywhere">
                        {{ number }}
                    </p>
                    <p
                        class="mt-4 flex gap-2 text-sm leading-6 text-[var(--ui-ink-2)]"
                    >
                        <ArrowLeft
                            class="mt-1 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        Volte à aplicação Facturac e consulte o resultado. Não
                        repita a operação.
                    </p>
                </template>
                <template v-else>
                    <p class="text-sm wrap-anywhere text-[var(--ui-ink-2)]">
                        {{ order.name }}
                    </p>
                    <h1 class="mt-1 text-xl font-semibold text-[var(--ui-ink)]">
                        {{ order.label }}
                    </h1>
                    <p
                        class="mt-5 text-3xl font-semibold tracking-tight wrap-anywhere tabular-nums"
                    >
                        {{ amount }}
                    </p>
                    <dl
                        class="my-5 divide-y divide-[var(--ui-line)] border-y border-[var(--ui-line)] text-sm"
                    >
                        <div
                            v-for="(value, label) in {
                                Estabelecimento: order.site,
                                Caixa: order.register,
                                Série: order.code,
                                Ano: order.year,
                            }"
                            :key="label"
                        >
                            <div
                                v-if="value"
                                class="flex items-baseline justify-between gap-4 py-3"
                            >
                                <dt class="text-[var(--ui-ink-2)]">
                                    {{ label }}
                                </dt>
                                <dd class="text-end font-medium wrap-anywhere">
                                    {{ value }}
                                </dd>
                            </div>
                        </div>
                    </dl>
                    <p class="mb-4 text-sm leading-6 text-[var(--ui-ink-2)]">
                        Confira os artigos e o cliente antes de assinar. Só a
                        aprovação final emite o documento e o envia à AGT.
                    </p>
                    <AppButton
                        variant="ink"
                        class="w-full"
                        @click="dialog?.start()"
                    >
                        <Fingerprint class="size-4" aria-hidden="true" /> Rever
                        para aprovação
                    </AppButton>
                    <DeviceApproval
                        ref="dialog"
                        embedded
                        purpose="issue"
                        :context="{
                            company: order.company,
                            checkout: order.checkout,
                            series: order.series,
                        }"
                        :expected-type="order.type"
                        :expected-checkout="{
                            site: order.establishment,
                            code: order.code,
                            total: order.total,
                        }"
                        @checkout="(value) => (number = value)"
                        @cancelled="(submitted) => (uncertain = submitted)"
                    />
                </template>
            </section>
        </div>
    </AppLayout>
</template>
