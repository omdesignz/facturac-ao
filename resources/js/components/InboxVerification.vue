<script setup lang="ts">
import { ArrowUpRight } from '@lucide/vue';
import { computed, useId } from 'vue';
import AppButton from '@/components/AppButton.vue';
import type { DocumentRow } from '@/lib/agt-inbox';
import { agtVerificationUrl } from '@/lib/agt-qr';
import { purchaseReference } from '@/lib/purchases';

const props = defineProps<{
    row?: Pick<DocumentRow, 'supplier' | 'type' | 'number'>;
}>();
const description = useId();
const verification = computed(() => {
    if (!props.row) {
        return null;
    }

    const number = purchaseReference(props.row);

    return number.startsWith(props.row.type + ' ')
        ? agtVerificationUrl(props.row.supplier, number)
        : null;
});

function openDocument() {
    if (verification.value) {
        window.open(verification.value, '_blank', 'noopener,noreferrer');
    }
}
</script>

<template>
    <div class="space-y-3 text-[0.8125rem]/5 text-[var(--ui-ink-2)]">
        <div
            v-if="verification"
            class="flex flex-col items-start gap-2 sm:flex-row sm:items-center sm:gap-4"
        >
            <AppButton
                size="sm"
                :aria-describedby="description"
                @click="openDocument"
                >Abrir documento na AGT<ArrowUpRight
                    class="size-4"
                    aria-hidden="true"
            /></AppButton>
            <p :id="description">
                Verifique a validade num novo separador. O endereço inclui o NIF
                do emitente e o número da factura.
            </p>
        </div>
        <p>
            Para ver os artigos e serviços, entre no
            <a
                href="https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consulta"
                target="_blank"
                rel="noopener noreferrer"
                referrerpolicy="no-referrer"
                class="font-medium text-[var(--ui-ink)] underline decoration-[var(--ui-line)] underline-offset-4 focus-ring hover:decoration-current"
                >Portal do Contribuinte<ArrowUpRight
                    class="ms-0.5 inline size-3.5 align-text-bottom"
                    aria-hidden="true"
            /></a>
            e abra a factura na conta da empresa.
        </p>
    </div>
</template>
