<script setup lang="ts">
import {
    Banknote,
    CalendarClock,
    FileMinus2,
    Inbox,
    Landmark,
    Minus,
    Plus,
    ReceiptText,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { formatPrice } from '@/lib/packages';

const examples = [
    {
        id: 'sale',
        label: 'Venda',
        icon: ReceiptText,
        title: 'O cliente paga na hora.',
        detail: 'A factura-recibo regista a venda e o pagamento num só documento. Mude a quantidade de café para ver o total.',
        field: 'Pacotes de café',
    },
    {
        id: 'counter',
        label: 'Balcão',
        icon: Banknote,
        title: 'Quanto tem de dar de troco?',
        detail: 'A venda ficou em 15 000 Kz. Escolha quanto o cliente entregou em numerário. O ponto de venda calcula o troco e prepara o talão para impressão.',
        field: 'Valor entregue',
        choices: ['15 000 Kz', '20 000 Kz', '25 000 Kz'],
    },
    {
        id: 'balance',
        label: 'Cobrança',
        icon: CalendarClock,
        title: 'O cliente só pagou uma parte.',
        detail: 'A Mercearia Kilamba comprou a crédito. Registe o que recebeu e veja quanto continua em aberto na conta corrente.',
        field: 'Pagamento recebido',
        choices: ['0 Kz', '15 000 Kz', '45 000 Kz'],
    },
    {
        id: 'purchases',
        label: 'Despesa',
        icon: Inbox,
        title: 'Duas facturas, um fornecedor.',
        detail: 'Na Caixa AGT, escolha as facturas recebidas e confirme a categoria antes de importar. O NIF identifica o fornecedor e cada factura só entra uma vez.',
        field: 'Despesas a rever',
        choices: ['1 factura', '2 facturas'],
    },
    {
        id: 'credit',
        label: 'Correcção',
        icon: FileMinus2,
        title: 'O cliente devolveu café.',
        detail: 'Indique a quantidade devolvida. A nota de crédito desconta esse valor e fica ligada à factura original, que continua no arquivo.',
        field: 'Pacotes devolvidos',
    },
    {
        id: 'net',
        label: 'Estado',
        icon: Landmark,
        title: 'Quanto vai receber do Estado?',
        detail: 'Neste serviço de catering, o IVA cativo e a retenção na fonte aparecem em separado. Compare o total da factura com o valor líquido a receber.',
        field: 'Valores do exemplo',
        choices: ['Facturado', 'A receber'],
    },
] as const;
type Example = (typeof examples)[number]['id'];
const selected = ref(0);
const current = computed(() => examples[selected.value]!);
const buttons = ref<HTMLButtonElement[]>([]);
const values = ref<Record<Example, number>>({
    sale: 2,
    counter: 1,
    balance: 1,
    purchases: 1,
    credit: 1,
    net: 1,
});
const choice = computed({
    get: () => values.value[current.value.id],
    set: (value: number) => {
        values.value[current.value.id] = value;
    },
});
const maximum = computed(() => (current.value.id === 'credit' ? 3 : 9));
const pointer = ref(false);

function choose(index: number, event: MouseEvent): void {
    pointer.value = event.detail > 0;
    selected.value = index;
}

function navigate(event: KeyboardEvent): void {
    const index = selected.value;
    const count = examples.length;
    const next: Record<string, number> = {
        ArrowRight: (index + 1) % count,
        ArrowLeft: (index + count - 1) % count,
        Home: 0,
        End: count - 1,
    };
    const position = next[event.key];

    if (typeof position !== 'number') {
        return;
    }

    event.preventDefault();
    pointer.value = false;
    selected.value = position;
    buttons.value[position]?.focus();
}

const price = (kwanzas: number) => formatPrice(kwanzas * 100, 'Kz');
const buyer = 'Mercearia Kilamba';
const packPrice = 7500;

/** Fictional, local examples. The last one compares two views of a fixed invoice. */
const paper = computed(() => {
    const n = choice.value;

    const id = current.value.id;

    switch (id) {
        case 'sale':
            return {
                title: 'Factura-recibo',
                reference: 'FR LOJA/184',
                rows: [
                    ['Cliente', buyer],
                    ['Café torrado, 500 g', n + ' × ' + price(packPrice)],
                    ['Pagamento', 'Multicaixa'],
                ],
                label: 'Total pago',
                amount: price(n * packPrice),
            };
        case 'counter': {
            const received = [15000, 20000, 25000][n]!;

            return {
                title: 'Talão de venda',
                reference: 'FR LOJA/185',
                rows: [
                    ['Café torrado, 500 g', '2 × ' + price(packPrice)],
                    ['Total', price(15000)],
                    ['Numerário', price(received)],
                ],
                label: 'Troco',
                amount: price(received - 15000),
            };
        }
        case 'balance': {
            const paid = [0, 15000, 45000][n]!;

            return {
                title: 'Conta corrente',
                reference: 'FT LOJA/179',
                rows: [
                    ['Cliente', buyer],
                    ['Facturado', price(45000)],
                    ['Recebido', price(paid)],
                ],
                label: 'Em aberto',
                amount: price(45000 - paid),
            };
        }
        case 'purchases':
            return {
                title: 'Caixa AGT',
                reference: '1 fornecedor',
                rows: [
                    ['Fornecedor', 'Grãos do Sul'],
                    ['FT GS/432', price(18000)],
                    n
                        ? ['FT GS/438', price(12000)]
                        : ['Categoria', 'Mercadorias'],
                ],
                label: n ? '2 despesas' : '1 despesa',
                amount: price(n ? 30000 : 18000),
            };
        case 'credit':
            return {
                title: 'Nota de crédito',
                reference: 'NC LOJA/12',
                rows: [
                    ['Factura original', 'FT LOJA/170'],
                    ['3 pacotes', price(3 * packPrice)],
                    ['Devolução', n + ' × ' + price(packPrice)],
                ],
                label: 'A creditar',
                amount: price(n * packPrice),
            };
        case 'net':
            return {
                title: 'Serviço de catering',
                reference: 'FT LOJA/180',
                rows: n
                    ? [
                          ['Total facturado', price(114000)],
                          ['IVA cativo', '−' + price(7000)],
                          ['Retenção', '−' + price(6500)],
                      ]
                    : [
                          ['Serviço', 'Catering'],
                          ['Base', price(100000)],
                          ['IVA', price(14000)],
                      ],
                label: n ? 'A receber' : 'Facturado',
                amount: price(n ? 100500 : 114000),
            };
        default:
            throw new Error('Unrecognised example: ' + (id satisfies never));
    }
});
</script>

<template>
    <div class="practice" :class="{ pointer }">
        <div
            class="modes"
            role="tablist"
            aria-label="Escolher um momento do negócio"
            @keydown="navigate"
        >
            <button
                v-for="(example, index) in examples"
                :id="'momento-' + example.id"
                :key="example.id"
                ref="buttons"
                type="button"
                class="focus-ring"
                role="tab"
                :aria-selected="selected === index"
                :tabindex="selected === index ? 0 : -1"
                aria-controls="momento-detalhe"
                @click="choose(index, $event)"
            >
                <component
                    :is="example.icon"
                    aria-hidden="true"
                    :size="18"
                    :stroke-width="1.7"
                />
                {{ example.label }}
            </button>
        </div>

        <div
            id="momento-detalhe"
            class="scene"
            role="tabpanel"
            :aria-labelledby="'momento-' + current.id"
        >
            <div class="story">
                <div :key="current.id" class="entry">
                    <h3>{{ current.title }}</h3>
                    <p>{{ current.detail }}</p>
                </div>
                <div
                    class="try"
                    @keydown="pointer = false"
                    @pointerdown="pointer = true"
                >
                    <p id="practice-field">{{ current.field }}</p>
                    <div
                        v-if="'choices' in current"
                        class="choices"
                        role="group"
                        aria-labelledby="practice-field"
                    >
                        <button
                            v-for="(option, index) in current.choices"
                            :key="option"
                            class="focus-ring"
                            type="button"
                            :aria-pressed="choice === index"
                            @click="choice = index"
                        >
                            {{ option }}
                        </button>
                    </div>
                    <div
                        v-else
                        class="stepper"
                        role="group"
                        aria-labelledby="practice-field"
                    >
                        <button
                            type="button"
                            class="focus-ring"
                            :aria-disabled="choice === 1"
                            aria-label="Diminuir quantidade"
                            @click="choice = Math.max(1, choice - 1)"
                        >
                            <Minus :size="16" aria-hidden="true" />
                        </button>
                        <span>{{ choice }}</span>
                        <button
                            type="button"
                            class="focus-ring"
                            :aria-disabled="choice === maximum"
                            aria-label="Aumentar quantidade"
                            @click="choice = Math.min(maximum, choice + 1)"
                        >
                            <Plus :size="16" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>

            <div class="desk">
                <div class="sheet">
                    <div class="paper">
                        <div class="shop">
                            <svg
                                viewBox="0 0 42 39"
                                width="38"
                                height="35"
                                aria-hidden="true"
                                fill="none"
                            >
                                <circle cx="21" cy="17" r="15" fill="#ffb02e" />
                                <path
                                    d="M8 16h26c0 10-5 15-13 15S8 26 8 16ZM34 18h2c7 0 4 9-5 9M6 34h30"
                                    fill="#fff"
                                    stroke="currentColor"
                                    stroke-width="2.2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                />
                                <path
                                    d="M17 11c-2-4 3-5 1-9m6 9c-1-3 2-4 1-7"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                />
                            </svg>
                            Café do Planalto
                        </div>
                        <div :key="current.id" class="entry">
                            <div class="paper-heading">
                                <strong>{{ paper.title }}</strong>
                                <span>{{ paper.reference }}</span>
                            </div>
                            <dl>
                                <div
                                    v-for="[key, value] in paper.rows"
                                    :key="key"
                                >
                                    <dt>{{ key }}</dt>
                                    <dd>{{ value }}</dd>
                                </div>
                            </dl>
                        </div>
                        <p class="total" aria-live="polite" aria-atomic="true">
                            <span class="sr-only"
                                >{{ current.label }}. {{ current.field }}
                                {{
                                    'choices' in current
                                        ? current.choices[choice]
                                        : choice
                                }}.</span
                            >
                            <span>{{ paper.label }}</span>
                            <strong :key="paper.amount" class="entry">{{
                                paper.amount
                            }}</strong>
                        </p>
                        <p class="notice">Exemplo sem valor fiscal</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
<style scoped>
.practice {
    margin-block-start: 2rem;
}
.modes {
    display: flex;
    align-items: stretch;
    gap: clamp(1.5rem, 3.8vw, 4rem);
    border-block-end: 1px solid var(--line);
}
.modes button {
    display: inline-flex;
    align-items: center;
    gap: 0.625rem;
    min-block-size: 3.625rem;
    color: var(--muted);
    font-weight: 500;
    line-height: 1.35;
    font-size: 0.9375rem;
    letter-spacing: -0.014em;
    border-block-end: 2px solid transparent;
    margin-block-end: -1px;
}
.modes button[aria-selected='true'] {
    color: var(--ui-ink);
    border-color: currentColor;
}
.scene {
    display: grid;
    grid-template-columns: minmax(0, 0.82fr) minmax(0, 1.18fr);
    gap: clamp(1.5rem, 6.6vw, 7.5rem);
    align-items: center;
    margin-block-start: 2.5rem;
}
.story h3 {
    font-weight: 565;
    font-size: clamp(1.5rem, 2.4vw, 2.125rem);
    line-height: 1.16;
    letter-spacing: -0.04em;
    text-wrap: balance;
}
.story .entry p {
    color: var(--paragraph);
    margin-block-start: 1rem;
    line-height: 1.65;
    font-size: 1.0625rem;
    max-inline-size: 40ch;
    text-wrap: pretty;
}
.try {
    margin-block-start: 2rem;
    display: grid;
    justify-items: start;
    gap: 0.625rem;
}
.try p {
    font-size: 0.875rem;
    font-weight: 550;
}
.stepper,
.choices {
    display: flex;
    align-items: center;
    font-variant-numeric: tabular-nums;
}
.stepper {
    border-radius: 0.5625rem;
    border: 1px solid var(--ui-line-strong);
    box-shadow: 0 2px 3px rgb(23 25 30/0.04);
}
.stepper span {
    text-align: center;
    min-inline-size: 3rem;
    font-weight: 550;
}
.try button {
    display: grid;
    place-items: center;
    min-block-size: 2.75rem;
    min-inline-size: 2.75rem;
    border-radius: 0.5rem;
}
.stepper button[aria-disabled='true'] {
    opacity: 0.42;
    cursor: default;
}
.choices {
    gap: 0.5rem;
    flex-wrap: wrap;
}
.choices button {
    border: 1px solid var(--ui-line-strong);
    padding: 0.5rem 0.875rem;
    font-size: 0.875rem;
    line-height: 1.2;
    font-weight: 500;
}
.choices button[aria-pressed='true'] {
    background: var(--ui-ink);
    color: var(--surface-page);
    border-color: transparent;
}
.desk {
    display: grid;
    place-items: center;
    background-color: #f5f4ef;
    background-image: image-set(
        url('/images/landing/cafe-768.webp') 1x,
        url('/images/landing/cafe-1440.webp') 2x
    );
    background-size: cover;
    background-position: center;
    background-blend-mode: multiply;
    padding-block: clamp(2rem, 4vw, 4rem);
    border-radius: 0.875rem;
    color: #191b20;
    container-type: inline-size;
}
:global(.dark .practice .desk) {
    background-color: #2b2b30;
    background-blend-mode: soft-light;
}
.sheet {
    inline-size: min(21.75rem, 100% - 2rem);
    filter: drop-shadow(0 1px 2px rgb(30 20 9 / 0.08))
        drop-shadow(0 12px 16px rgb(40 28 11/0.095));
}
.paper {
    padding: 1.75rem clamp(1rem, 5cqi, 1.75rem) 1.625rem;
    background: white;
    mask:
        linear-gradient(black, black) top / 100% calc(100% - 5px) no-repeat,
        conic-gradient(from -45deg at bottom, black 90deg, transparent 0) 50%
            100% / 10px 6px repeat-x;
    font-variant-numeric: tabular-nums;
}
.shop {
    display: grid;
    justify-items: center;
    gap: 0.4rem;
    margin-block-end: 1.375rem;
    font:
        600 1.4375rem/1.1 Georgia,
        'Times New Roman',
        serif;
    letter-spacing: -0.046em;
}
.paper-heading,
.paper dl > div,
.total {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.375rem;
    font-size: 0.8125rem;
    line-height: 1.5;
    flex-wrap: wrap;
}
.paper-heading strong {
    font-weight: 570;
}
.paper-heading span,
.notice {
    color: #68696c;
    font-size: 0.75rem;
}
.paper-heading span {
    font-family: var(--font-mono);
}
.paper dl {
    margin-block: 0.8125rem;
    display: grid;
    gap: 0.5625rem;
    padding-block: 1.0625rem;
    border-block: 1px dashed #c7c7c5;
}
.paper dt {
    color: #56565a;
}
.paper dd {
    margin-inline-start: auto;
    text-align: end;
    font-weight: 500;
}
.total {
    font-weight: 550;
    font-size: 0.9375rem;
    letter-spacing: -0.025em;
}
.total strong {
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.035em;
    font-weight: 600;
    font-size: 1.25rem;
}
.notice {
    margin-block-start: 1.375rem;
    text-align: center;
}
@media (hover: hover) {
    .modes button:hover {
        color: var(--ui-ink);
    }
    .stepper button:not([aria-disabled='true']):hover,
    .choices button[aria-pressed='false']:hover {
        background: var(--ui-head);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .pointer .entry {
        transition:
            opacity 220ms cubic-bezier(0.16, 1, 0.3, 1),
            transform 280ms cubic-bezier(0.16, 1, 0.3, 1),
            filter 230ms cubic-bezier(0.16, 1, 0.3, 1);
    }
    @starting-style {
        .pointer .entry {
            opacity: 0.25;
            transform: translateY(4px);
            filter: blur(1px);
        }
    }
}
@media (width < 62rem) {
    .modes {
        justify-content: space-between;
        gap: 0.5rem;
    }
    .modes button {
        font-size: 0.875rem;
        gap: 0.375rem;
    }
    .scene {
        gap: 1.875rem;
    }
    .choices button {
        font-size: 0.8125rem;
        padding-inline: 0.625rem;
    }
    .story .entry p {
        font-size: 1rem;
    }
    .sheet {
        inline-size: min(20.5rem, 100% - 2rem);
    }
}
@media (width < 48rem) {
    .practice {
        margin-block-start: 1.375rem;
    }
    .modes {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 0 0.375rem;
        border: 0;
    }
    .modes button {
        justify-content: center;
        border-block-end-width: 1px;
        border-color: var(--line);
        font-size: 0.8125rem;
        min-block-size: 2.875rem;
        margin-block-end: 0;
    }
    .modes button[aria-selected='true'] {
        box-shadow: inset 0 -1px;
    }
    .modes svg {
        width: 0.9375rem;
    }
    .scene {
        grid-template-columns: minmax(0, 1fr);
        margin-block-start: 1.5rem;
        gap: 1.25rem;
    }
    .story .entry p {
        margin-block-start: 0.625rem;
        max-inline-size: none;
        font-size: 0.9375rem;
        line-height: 1.5;
    }
    .try {
        margin-block-start: 1rem;
        gap: 0.5rem;
    }
    .try:has(.stepper) {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
    }
    .desk {
        padding-block: 1.75rem;
        background-size: 100% auto;
        background-repeat: no-repeat;
        background-position: top;
    }
    .sheet {
        inline-size: min(18.5rem, 100% - 4.5rem);
    }
    .paper {
        padding-block: 1.25rem;
    }
    .shop {
        font-size: 1.25rem;
        margin-block-end: 1.125rem;
    }
    .paper dl {
        margin-block: 0.75rem;
        padding-block: 0.75rem;
        gap: 0.4375rem;
    }
    .paper-heading,
    .paper dl > div {
        font-size: 0.75rem;
    }
    .notice {
        margin-block-start: 1rem;
    }
}
@media (width < 25rem) {
    .modes button {
        font-size: 0.8125rem;
    }
    .modes svg {
        display: none;
    }
    .sheet {
        inline-size: calc(100% - 3.5rem);
    }
    .choices {
        gap: 0.375rem;
    }
    .choices button {
        font-size: 0.75rem;
        padding-inline: 0.5rem;
    }
}
@media (width < 22rem) {
    .sheet {
        inline-size: calc(100% - 1.5rem);
    }
    .paper-heading span {
        font-size: 0.6875rem;
    }
    .total strong {
        font-size: 1.0625rem;
    }
}
</style>
