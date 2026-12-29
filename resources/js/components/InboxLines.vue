<script setup lang="ts">
import type { DocumentRow } from '@/lib/agt-inbox';
import { displayMoney } from '@/lib/purchases';

const props = defineProps<{ row: DocumentRow }>();
function display(amount?: number | null) {
    return amount == null ? '—' : displayMoney(amount, props.row.currency);
}
function decimals(value: string) {
    const [whole, fraction] = value.split('.');
    const digits = whole.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');

    return fraction ? digits + ',' + fraction : digits;
}
</script>
<template>
    <div class="min-w-0" data-testid="inbox-lines">
        <div
            class="flex justify-between gap-3 border-b border-[var(--ui-hairline)] pb-2.5 text-[0.8125rem] font-medium text-[var(--ui-ink-2)]"
        >
            <span>Artigos e serviços</span><span>Líquido</span>
        </div>
        <div
            v-for="(line, index) in row.lines"
            :key="index"
            class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-2 border-b border-[var(--ui-hairline)] py-3.5 text-sm wrap-anywhere"
        >
            <div>
                <p class="font-semibold">
                    {{
                        line.description || line.code || 'Linha ' + (index + 1)
                    }}
                </p>
                <p
                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)] tabular-nums"
                >
                    <template v-if="line.quantity"
                        >{{ decimals(line.quantity) }} {{ line.unit }}</template
                    >
                    <template v-if="line.price"
                        >{{ line.quantity ? ' × ' : ''
                        }}{{ decimals(line.price) }}
                        {{
                            row.currency === 'AOA' ? 'Kz' : row.currency
                        }}</template
                    >
                </p>
                <p v-if="line.reference" class="text-[0.8125rem]">
                    Referência · {{ line.reference }}
                </p>
                <p
                    v-for="(tax, i) in line.taxes"
                    :key="i"
                    class="mt-1 text-[0.8125rem] text-[var(--ui-ink-2)]"
                >
                    {{ tax.type || 'Imposto' }}
                    {{ tax.rate ? decimals(tax.rate) + '%' : tax.code }}
                    {{ tax.exemption
                    }}<template v-if="tax.amount != null">
                        · {{ display(tax.amount) }}</template
                    >
                </p>
            </div>
            <span
                class="max-w-[8rem] text-end font-medium tabular-nums sm:max-w-48"
                >{{ display(line.net) }}</span
            >
        </div>
    </div>
</template>
