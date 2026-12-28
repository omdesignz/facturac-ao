<script setup lang="ts">
import { ArrowUpRight } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';

defineProps<{ nif: string; onboarding?: boolean }>();
</script>

<template>
    <div class="space-y-4 text-sm/6 text-[var(--ui-ink-2)]">
        <AppButton
            external
            target="_blank"
            rel="noopener noreferrer"
            href="https://portaldocontribuinte.minfin.gov.ao/"
        >
            Abrir Portal do Contribuinte
            <ArrowUpRight aria-hidden="true" class="size-4" />
        </AppButton>
        <ol class="list-decimal space-y-3 pl-5 marker:font-semibold">
            <li>
                Entre com a conta do representante. Em
                <strong>Espaço do Contribuinte</strong>, escolha
                <strong>Seleccionar</strong> junto ao NIF
                <strong class="[overflow-wrap:anywhere]">{{ nif }}</strong
                >. Confirme o nome da empresa no topo da página.
            </li>
            <li>
                No <strong>Menu de Serviços</strong>, abra
                <strong>Facturação Electrónica</strong>. Se aparecer
                <strong>Acessar</strong>, clique nessa opção. Continue no
                separador da AGT que se abrir.
                <details v-if="onboarding" class="mt-2">
                    <summary
                        class="cursor-pointer rounded font-semibold focus-ring"
                    >
                        Primeira adesão ao serviço?
                    </summary>
                    <p class="mt-2">
                        Escolha
                        <strong>Aderir à Facturação Electrónica</strong>,
                        confira o NIF, seleccione <strong>Software</strong> e
                        confirme a adesão no Portal. Quando a adesão estiver
                        activa, avance para o passo seguinte.
                    </p>
                    <p class="mt-2">
                        Se o Portal pedir um endereço de retorno (Callback URL),
                        confirme-o com o apoio antes de aderir. Se já emite por
                        outra modalidade, fale com a AGT antes de a alterar.
                    </p>
                </details>
            </li>
            <li>
                Escolha <strong>Consultar → Detalhes da adesão</strong>.
                Verifique o NIF, o estado <strong>ACTIVA</strong> e a modalidade
                <strong>SOFTWARE</strong>.
            </li>
            <li>
                Em <strong>Chaves criptografadas</strong>, use o ícone de copiar
                junto a <strong>Chave Privada</strong>. Volte a este separador e
                cole a chave no campo protegido. Limpe a área de transferência
                depois de colar.
            </li>
        </ol>
        <p v-if="onboarding">
            A Facturac identifica a chave pública neste dispositivo. Só precisa
            de colar a chave privada uma vez para verificar o NIF e pedir a
            série.
        </p>
    </div>
</template>
