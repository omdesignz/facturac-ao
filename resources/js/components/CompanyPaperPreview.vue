<script setup lang="ts">
import { computed } from 'vue';

export interface PaperCompany {
    legal_name: string;
    trade_name: string;
    tax_identification_number: string;
    establishment_name: string;
    address_line: string;
    municipality: string;
    province_code: string;
}

export interface PaperBank {
    bank_name: string;
    bank_account_holder: string;
    bank_account_number: string;
    bank_iban: string;
}

/**
 * The top of the company's own invoice, filled in as the person types, so they
 * see what a customer will read before anything is saved. It follows the
 * current PDF (`documents/pdf/v6`): mark and number, a rule, the issuer. Paper
 * is white at night too. The field being edited is marked on the sheet.
 */
const props = defineProps<{
    company: PaperCompany;
    bank: PaperBank;
    logoUrl: string | null;
    /** The name of the field that has the focus, when there is one. */
    editing: string | null;
}>();

/* The PDF prints bank details only with a bank and an account to pay into. */
const showsBank = computed(
    () =>
        props.bank.bank_name !== '' &&
        (props.bank.bank_iban !== '' || props.bank.bank_account_number !== ''),
);

function mark(...fields: string[]): string {
    return props.editing !== null && fields.includes(props.editing)
        ? 'bg-[#ffe9b8] shadow-[0_0_0_3px_#ffe9b8]'
        : 'bg-transparent';
}
</script>

<template>
    <figure>
        <div
            class="rounded-md bg-white px-6 pt-7 pb-6 text-[#161616] shadow-[0_0_0_1px_rgb(0_0_0/0.06),0_18px_40px_-20px_rgb(0_0_0/0.3)] [&_.w]:rounded-[2px] [&_.w]:transition-colors [&_.w]:duration-150"
            aria-hidden="true"
        >
            <div class="flex items-end justify-between gap-4">
                <img
                    v-if="logoUrl"
                    :src="logoUrl"
                    alt=""
                    class="max-h-9 max-w-[55%] object-contain object-left-bottom"
                />
                <p
                    v-else
                    class="min-w-0 text-base/5 font-bold [overflow-wrap:anywhere]"
                >
                    <span
                        class="w"
                        :class="
                            company.trade_name
                                ? mark('trade_name')
                                : mark('legal_name')
                        "
                        >{{
                            company.trade_name ||
                            company.legal_name ||
                            'O nome da sua empresa'
                        }}</span
                    >
                </p>
                <p class="shrink-0 text-right">
                    <span class="block text-base/5 font-bold">Factura</span>
                    <span class="numeric text-[0.6875rem] text-[#5f5f5f]"
                        >FT 2026/1</span
                    >
                </p>
            </div>
            <div class="mt-3 h-px bg-[#161616]" />

            <div
                class="mt-6 grid grid-cols-[1fr_1.15fr] gap-5 text-[0.6875rem]/[1.6]"
            >
                <div>
                    <p class="text-[#5f5f5f]">Cliente</p>
                    <div class="mt-1 space-y-2 border border-[#dcdcdc] p-3">
                        <div class="h-1.5 w-4/5 rounded-full bg-[#e6e6e4]" />
                        <div class="h-1.5 w-3/5 rounded-full bg-[#efefed]" />
                        <div class="h-1.5 w-11/12 rounded-full bg-[#efefed]" />
                    </div>
                </div>
                <div class="min-w-0 [overflow-wrap:anywhere]">
                    <p class="text-[#5f5f5f]">Emitente</p>
                    <p class="text-xs/5 font-bold">
                        <span class="w" :class="mark('legal_name')">{{
                            company.legal_name || 'Denominação social'
                        }}</span>
                    </p>
                    <p>
                        <span class="text-[#5f5f5f]">NIF </span
                        ><span
                            class="w numeric uppercase"
                            :class="mark('tax_identification_number')"
                            >{{
                                company.tax_identification_number || '—'
                            }}</span
                        >
                    </p>
                    <p>
                        <span class="w" :class="mark('address_line')">{{
                            company.address_line || 'Morada'
                        }}</span>
                    </p>
                    <p>
                        <span class="w" :class="mark('municipality')">{{
                            company.municipality || 'Município'
                        }}</span>
                        ·
                        <span class="w" :class="mark('province_code')">{{
                            company.province_code || 'Província'
                        }}</span>
                    </p>
                    <p class="text-[#5f5f5f]">
                        <span class="w" :class="mark('establishment_name')">{{
                            company.establishment_name || 'Estabelecimento'
                        }}</span>
                    </p>
                </div>
            </div>

            <!-- The lines and totals: there, but not what this page is about. -->
            <div class="mt-6 border-t border-[#161616]">
                <div
                    v-for="width in ['w-2/5', 'w-1/2', 'w-1/3']"
                    :key="width"
                    class="flex items-center justify-between border-b border-[#e8e8e6] py-2.5"
                >
                    <div :class="[width, 'h-1.5 rounded-full bg-[#e6e6e4]']" />
                    <div class="h-1.5 w-12 rounded-full bg-[#e6e6e4]" />
                </div>
                <div class="mt-3 flex items-center justify-end gap-3">
                    <span class="text-[0.6875rem] font-bold"
                        >Total do documento</span
                    >
                    <span class="h-2.5 w-20 rounded-full bg-[#d5d5d2]" />
                </div>
            </div>

            <div v-if="showsBank" class="mt-5 text-[0.6875rem]/[1.55]">
                <p class="text-[#5f5f5f]">Dados para pagamento</p>
                <p class="font-bold">
                    <span class="w" :class="mark('bank_name')">{{
                        bank.bank_name
                    }}</span>
                </p>
                <p v-if="bank.bank_account_holder">
                    <span class="w" :class="mark('bank_account_holder')">{{
                        bank.bank_account_holder
                    }}</span>
                </p>
                <p v-if="bank.bank_iban" class="[overflow-wrap:anywhere]">
                    IBAN
                    <span class="w numeric" :class="mark('bank_iban')">{{
                        bank.bank_iban
                    }}</span>
                </p>
                <p v-if="bank.bank_account_number">
                    Conta
                    <span
                        class="w numeric"
                        :class="mark('bank_account_number')"
                        >{{ bank.bank_account_number }}</span
                    >
                </p>
            </div>

            <p
                class="mt-6 border-t border-[#dcdcdc] pt-2 text-[0.625rem] [overflow-wrap:anywhere] text-[#5f5f5f]"
            >
                {{ company.legal_name || 'Denominação social' }} · NIF
                {{ company.tax_identification_number || '—' }} · Factura FT
                2026/1
            </p>
        </div>
        <figcaption
            class="mt-3 text-center text-[0.8125rem]/5 text-pretty text-[var(--ui-ink-3)]"
        >
            Exemplo: é assim que os seus clientes vão ver estes dados.
        </figcaption>
    </figure>
</template>
