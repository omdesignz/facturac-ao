<script setup lang="ts">
import { ArrowUpRight, ChevronDown, ShieldCheck } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';

defineProps<{ nif: string; onboarding?: boolean }>();
</script>

<template>
    <div
        class="space-y-5 text-[0.84375rem]/6 text-[var(--ui-ink-2)] [&_strong]:font-[600] [&_strong]:text-[var(--ui-ink)]"
    >
        <AppButton
            class="max-sm:w-full max-sm:px-2!"
            external
            target="_blank"
            rel="noopener noreferrer"
            href="https://portaldocontribuinte.minfin.gov.ao/"
        >
            Abrir Portal do Contribuinte
            <ArrowUpRight aria-hidden="true" class="size-4" />
        </AppButton>
        <ol role="list" class="grid gap-5">
            <li class="relative ps-10">
                <span
                    aria-hidden="true"
                    class="absolute inset-s-0 top-0 grid size-[1.625rem] place-items-center rounded-lg bg-[var(--ui-gold-wash)] text-xs font-semibold text-[var(--ui-gold-ink)] tabular-nums"
                    >1</span
                >
                Entre com a conta do representante. Em
                <strong>Espaço do Contribuinte</strong>, escolha
                <strong>Seleccionar</strong> junto ao NIF
                <strong class="[overflow-wrap:anywhere]">{{ nif }}</strong
                >. Confirme o nome da empresa no topo da página.
            </li>
            <li class="relative ps-10">
                <span
                    aria-hidden="true"
                    class="absolute inset-s-0 top-0 grid size-[1.625rem] place-items-center rounded-lg bg-[var(--ui-gold-wash)] text-xs font-semibold text-[var(--ui-gold-ink)] tabular-nums"
                    >2</span
                >
                No <strong>Menu de Serviços</strong>, abra
                <strong>Facturação Electrónica</strong>. Se aparecer
                <strong>Acessar</strong>, clique nessa opção. Continue no
                separador da AGT que se abrir.
                <details
                    v-if="onboarding"
                    class="group/new mt-3 rounded-xl bg-[var(--ui-wash)] px-3.5 py-2 open:pb-4"
                >
                    <summary
                        class="flex min-h-7 list-none items-center justify-between gap-2 rounded font-semibold text-[var(--ui-ink)] focus-ring [&::-webkit-details-marker]:hidden"
                    >
                        Primeira adesão ao serviço?
                        <ChevronDown
                            class="size-4 shrink-0 text-[var(--ui-ink-3)] group-open/new:rotate-180 motion-safe:transition-transform"
                            aria-hidden="true"
                        />
                    </summary>
                    <p class="mt-2">
                        Escolha
                        <strong>Aderir à Facturação Electrónica</strong>,
                        confira o NIF e seleccione <strong>Software</strong>.
                    </p>
                    <p class="mt-2">
                        Deixe a <strong>Rota de Callback</strong> (Callback URL)
                        em branco. A Facturac consulta directamente a AGT para
                        saber se os documentos foram validados ou rejeitados.
                    </p>
                    <p class="mt-2">
                        Se o Portal exigir um endereço, peça ajuda ao apoio
                        Facturac antes de avançar. Não use a página inicial nem
                        o endereço de exemplo. Se já emite por outra modalidade,
                        fale com a AGT antes de a alterar.
                    </p>
                    <p class="mt-2">
                        Confirme a adesão no Portal. Quando estiver activa,
                        avance para o passo seguinte.
                    </p>
                </details>
            </li>
            <li class="relative ps-10">
                <span
                    aria-hidden="true"
                    class="absolute inset-s-0 top-0 grid size-[1.625rem] place-items-center rounded-lg bg-[var(--ui-gold-wash)] text-xs font-semibold text-[var(--ui-gold-ink)] tabular-nums"
                    >3</span
                >
                Escolha <strong>Consultar → Detalhes da adesão</strong>.
                Verifique o NIF, o estado <strong>ACTIVA</strong> e a modalidade
                <strong>SOFTWARE</strong>.
            </li>
            <li class="relative ps-10">
                <span
                    aria-hidden="true"
                    class="absolute inset-s-0 top-0 grid size-[1.625rem] place-items-center rounded-lg bg-[var(--ui-gold-wash)] text-xs font-semibold text-[var(--ui-gold-ink)] tabular-nums"
                    >4</span
                >
                Em <strong>Chaves criptografadas</strong>, use o ícone de copiar
                junto a <strong>Chave Privada</strong>. Volte a este separador e
                cole a chave no campo protegido. Limpe a área de transferência
                depois de colar.
            </li>
        </ol>
        <p
            v-if="onboarding"
            class="flex items-start gap-2.5 border-t border-[var(--ui-line)] pt-4 text-[0.8125rem]/5"
        >
            <ShieldCheck
                class="mt-0.5 size-4 shrink-0 text-[var(--ui-positive)]"
                aria-hidden="true"
            />
            A Facturac identifica a chave pública neste dispositivo. Só precisa
            de colar a chave privada uma vez para verificar o NIF e pedir a
            série.
        </p>
    </div>
</template>
