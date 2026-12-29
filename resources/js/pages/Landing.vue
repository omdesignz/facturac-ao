<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowRight,
    ArrowUpRight,
    BookOpen,
    BadgeCheck,
    Plus,
    Minus,
    Check,
    ChevronDown,
    Menu,
    RotateCcw,
    X,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import PeriodSwitch from '@/components/billing/PeriodSwitch.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import CookieConsent from '@/components/CookieConsent.vue';
import DevicePhone from '@/components/DevicePhone.vue';
import LandingDevelopers from '@/components/LandingDevelopers.vue';
import LandingShowcase from '@/components/LandingShowcase.vue';
import {
    initialPeriod,
    monthlyDocumentLabel,
    periodOptions,
} from '@/lib/packages';
import { currencyLabel } from '@/lib/pos-ui';
import { login, register } from '@/routes';
import { show as legalShow } from '@/routes/legal';

const props = defineProps<{
    plans: {
        name: string;
        summary: string | null;
        amount: string;
        currency: string;
        interval: string;
        monthly_document_limit: number | null;
        trial_days: number;
        features: string[];
    }[];
    /** Every figure arrives formatted by the server; the page only chooses which to show. */
    packages: {
        name: string;
        summary: string | null;
        features: string[];
        monthly_document_limit: number | null;
        trial_days: number;
        is_featured: boolean;
        prices: {
            interval: string;
            interval_label: string;
            period_label: string;
            months: number;
            amount: string;
            currency: string;
            monthly_equivalent: string;
            saving_percentage: number | null;
        }[];
    }[];
    trialDays: number;
    setupGuideUrl?: string;
    provinceCount: number;
    contact: { support_email: string | null; company: string | null };
}>();

const menuOpen = ref(false);
const compactMenu = useMediaQuery('(max-width: 62rem)');

watch(compactMenu, () => {
    menuOpen.value = false;
});

const integrationPackages = computed(() => [
    ...new Set(
        (props.packages.length ? props.packages : props.plans)
            .filter((offer) =>
                offer.features.includes('API e integrações externas'),
            )
            .map((offer) => offer.name),
    ),
]);

/*
 * Packages are priced for one payment period at a time. Only the periods some
 * package sells are offered, starting on monthly (or the first on offer).
 */
const periods = computed(() =>
    periodOptions(
        props.packages.flatMap((offer) =>
            offer.prices.map((price) => ({
                interval: price.interval,
                interval_label: price.interval_label,
                months: price.months,
                saving_percentage: price.saving_percentage,
            })),
        ),
    ),
);
const chosenPeriod = ref(initialPeriod(periods.value, null) ?? '');
const activePeriod = computed(() =>
    periods.value.some((option) => option.value === chosenPeriod.value)
        ? chosenPeriod.value
        : (initialPeriod(periods.value, null) ?? ''),
);
const periodAnnouncement = ref('');

function choosePeriod(value: string): void {
    chosenPeriod.value = value;

    const option = periods.value.find((candidate) => candidate.value === value);

    periodAnnouncement.value = option
        ? `Preços para o período ${option.label}.`
        : '';
}

/**
 * Packages are usually sold as steps: each one includes everything the one
 * before it does. When that holds, a card names the package it builds on and
 * lists only what it adds, so the difference is the first thing a visitor
 * reads. A package that is not a superset keeps its whole list.
 */
const packageCards = computed(() =>
    props.packages.map((offer, index) => {
        const previous = index > 0 ? props.packages[index - 1]! : null;
        const buildsOnPrevious =
            previous !== null &&
            previous.features.length > 0 &&
            previous.features.every((feature) =>
                offer.features.includes(feature),
            );

        return {
            offer,
            price:
                offer.prices.find(
                    (candidate) => candidate.interval === activePeriod.value,
                ) ?? null,
            fallbackPrice: offer.prices[0],
            otherPeriods: offer.prices
                .map((candidate) => candidate.interval_label.toLowerCase())
                .join(', '),
            buildsOn: buildsOnPrevious ? previous.name : null,
            features: buildsOnPrevious
                ? offer.features.filter(
                      (feature) => !previous.features.includes(feature),
                  )
                : offer.features,
        };
    }),
);

/** Every feature on sale, in the order it is first offered, ticked per package. */
const comparison = computed(() =>
    [...new Set(props.packages.flatMap((offer) => offer.features))].map(
        (feature) => ({
            feature,
            included: props.packages.map((offer) =>
                offer.features.includes(feature),
            ),
        }),
    ),
);

/** Only worth a table when there is more than one package and they differ. */
const showComparison = computed(
    () =>
        props.packages.length > 1 &&
        (comparison.value.some((row) => row.included.includes(false)) ||
            props.packages.some(
                (offer) =>
                    offer.monthly_document_limit !==
                    props.packages[0]?.monthly_document_limit,
            )),
);

/** What holds for every package, said once above the cards. */
const pricingTerms: { term: string; value: string }[] = [
    {
        term: 'Sem cartão para começar',
        value: 'Abre a conta e experimenta sem dar dados de pagamento.',
    },
    {
        term: 'Emissão mensal por empresa',
        value: 'Só contam os documentos fiscais emitidos em produção. Testes, rascunhos e guias de transporte ficam de fora.',
    },
    {
        term: 'Arquivo sempre disponível',
        value: 'A consulta dos documentos fica disponível após o fim da assinatura.',
    },
];
const menuButton = ref<HTMLButtonElement | null>(null);
const selectedMomentIndex = ref<number | null>(0);
const closingWordmark = ref<InstanceType<typeof BrandWordmark> | null>(null);

/**
 * Escape closes the menu, which is the one shortcut people try without asking,
 * and hands focus back to the button that opened it so the keyboard is not
 * left on a link that has just disappeared.
 */
function closeOnEscape(event: KeyboardEvent): void {
    if (event.key === 'Escape' && menuOpen.value) {
        menuOpen.value = false;
        menuButton.value?.focus();
    }
}

onMounted(() => window.addEventListener('keydown', closeOnEscape));
onUnmounted(() => window.removeEventListener('keydown', closeOnEscape));

const sections = [
    { href: '#dia', label: 'Produto' },
    { href: '#mudar', label: 'Mudar de programa' },
    { href: '#precos', label: 'Preços' },
    { href: '#perguntas', label: 'Perguntas' },
];

/**
 * The footer lists every door the header does, plus the counter. The header
 * stays at four links; the footer is where someone looking for the till goes.
 */
const footerSections = [
    sections[0]!,
    { href: '#momentos', label: 'Como funciona' },
    { href: '#comecar', label: 'Primeiros passos' },
    { href: '#balcao', label: 'Ponto de venda' },
    { href: '#integracoes', label: 'API & SDK' },
    ...sections.slice(1),
];

const firstSteps = [
    {
        title: 'Crie e proteja a conta',
        detail: 'Confirme o seu email e active a autenticação de dois factores.',
    },
    {
        title: 'Identifique a empresa',
        detail: 'Introduza o NIF. Confira os dados devolvidos pela AGT, o regime de IVA e o estabelecimento.',
    },
    {
        title: 'Ligue-se à AGT',
        detail: 'O representante verifica a chave e aprova o pedido de série para o tipo de documento e o ano pretendidos.',
    },
    {
        title: 'Prepare a primeira factura',
        detail: 'Escolha o cliente e os artigos. Pode simular a assinatura sem emitir a factura nem gastar um número da série.',
    },
];

const moments: {
    tag: string;
    situation: string;
    answer: string;
    proof: {
        eyebrow: string;
        title: string;
        status: string;
        tone: 'valid' | 'pending' | 'neutral';
        rows: { label: string; value: string; numeric?: boolean }[];
        note?: string;
    };
}[] = [
    {
        tag: 'FR',
        situation: 'O cliente está à sua frente e pede a factura.',
        answer: 'Passa a factura-recibo no telemóvel. O cliente recebe o documento com número, assinatura e QR.',
        proof: {
            eyebrow: 'Documento emitido',
            title: 'FR LOJA2026/00184',
            status: 'Validada pela AGT',
            tone: 'valid',
            rows: [
                { label: 'Cliente', value: 'Mercearia Kilamba' },
                { label: 'Total', value: '139 080,00 Kz', numeric: true },
                { label: 'Pagamento', value: 'Multicaixa' },
            ],
        },
    },
    {
        tag: 'PDV',
        situation: 'Tem fila ao balcão e cada cliente quer o talão.',
        answer: 'Toca no artigo ou lê o código de barras. A venda sai como factura-recibo, com o troco calculado.',
        proof: {
            eyebrow: 'Venda ao balcão',
            title: 'FR LOJA2026/00185',
            status: 'Comunicada à AGT',
            tone: 'valid',
            rows: [
                { label: 'Cliente', value: 'Consumidor final' },
                { label: 'Total', value: '139 080,00 Kz', numeric: true },
                { label: 'Pagamento', value: 'Numerário' },
                { label: 'Troco', value: '10 920,00 Kz', numeric: true },
            ],
            note: 'O talão imprime numa impressora térmica de 80 mm.',
        },
    },
    {
        tag: 'Conta',
        situation: 'Vendeu fiado e já não sabe ao certo quem lhe deve.',
        answer: 'Cada cliente tem conta corrente com o que comprou, o que pagou e o que ainda deve.',
        proof: {
            eyebrow: 'Conta corrente',
            title: 'Mercearia Kilamba',
            status: '62 000,00 Kz por receber',
            tone: 'pending',
            rows: [
                { label: 'Facturado', value: '201 080,00 Kz', numeric: true },
                { label: 'Recebido', value: '139 080,00 Kz', numeric: true },
                { label: 'Documentos em aberto', value: '1', numeric: true },
            ],
        },
    },
    {
        tag: 'AGT',
        situation: 'Recebeu uma factura de um fornecedor.',
        answer: 'Na Caixa AGT, seleccione a factura e confirme a categoria da despesa. O NIF permite reutilizar o fornecedor e a mesma factura só entra uma vez.',
        proof: {
            eyebrow: 'Despesa importada',
            title: 'Oficina do Atlântico',
            status: 'Registada',
            tone: 'valid',
            rows: [
                { label: 'Documento', value: 'FR OA/892' },
                { label: 'Categoria', value: 'Serviços' },
                { label: 'Total', value: '104 310,00 Kz', numeric: true },
            ],
        },
    },
    {
        tag: 'NC',
        situation: 'Enganou-se no valor de uma factura já emitida.',
        answer: 'Emite uma nota de crédito ligada à factura original, com o motivo da correcção.',
        proof: {
            eyebrow: 'Nota de crédito',
            title: 'NC LOJA2026/00012',
            status: 'Ligada à original',
            tone: 'neutral',
            rows: [
                { label: 'Documento de origem', value: 'FT LOJA2026/00179' },
                { label: 'Motivo', value: 'Valor facturado a mais' },
                { label: 'Ajuste', value: '−12 400,00 Kz', numeric: true },
            ],
        },
    },
    {
        tag: 'Estado',
        situation: 'Vendeu ao Estado e retiveram-lhe parte do imposto.',
        answer: 'A retenção na fonte e o IVA cativo ficam registados no documento, cada um na sua base.',
        proof: {
            eyebrow: 'Venda ao Estado',
            title: 'Impostos no documento',
            status: 'Bases separadas',
            tone: 'neutral',
            rows: [
                { label: 'IVA cativo', value: 'Apurado no documento' },
                { label: 'Retenção', value: 'Indicada à parte' },
                { label: 'Líquido a receber', value: 'Calculado no documento' },
            ],
        },
    },
];

/** Arrow keys move between moments, and open the one they land on. */
function moveMoment(event: KeyboardEvent, index: number): void {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
        return;
    }

    event.preventDefault();

    const next =
        (index + (event.key === 'ArrowDown' ? 1 : moments.length - 1)) %
        moments.length;

    selectedMomentIndex.value = next;
    document.getElementById(`momento-${next}`)?.focus();
}

/**
 * The promises made to a one-person business, in its own terms.
 *
 * The province count is interpolated rather than typed out, so the page cannot
 * contradict the picker the day the map changes again.
 */
const forSmallBusiness = computed(() => [
    `Em português e em kwanzas, com as ${props.provinceCount} províncias.`,
    'Vários estabelecimentos na mesma conta.',
    'Facturas e recibos em AOA (Kz).',
]);

/** What the till promises, in the order a sale happens. */
const atTheCounter: string[] = [
    'Toque no artigo ou leia o código de barras.',
    'Numerário com troco calculado, Multicaixa ou transferência.',
    'O stock desce sozinho a cada venda.',
    'Abre e fecha a caixa com a contagem do dinheiro.',
    'O talão sai em impressoras térmicas de 80 mm.',
];

/**
 * What is true about opening an account, price list or no price list.
 *
 * Carries the section on its own while nothing is published, so a visitor who
 * arrives before the plans do still knows exactly what happens if they say yes.
 */
const openingAnAccount: { term: string; value: string }[] = [
    {
        term: 'Sem cartão',
        value: 'Abre a conta e configura a empresa sem dar dados de pagamento.',
    },
    {
        term: 'Antes de emitir',
        value: 'Prepare rascunhos e reveja os totais sem usar um número da série.',
    },
    {
        term: 'Exportação dos dados',
        value: 'Exporte os documentos e os clientes em ficheiros abertos.',
    },
];

/** Stated plainly and without adjectives: this part is not selling. */
const obligations: { term: string; value: string }[] = [
    {
        term: 'Comunicação à AGT',
        value: 'Acompanhe a submissão e consulte a resposta da AGT por documento.',
    },
    {
        term: 'Arquivo',
        value: 'Consulte os documentos já emitidos mesmo depois do fim da assinatura.',
    },
    {
        term: 'Exportação dos dados',
        value: 'Leve os relatórios para Excel e partilhe-os com o contabilista.',
    },
];

/** What comes with the account, set as an inventory rather than as cards. */
const included: { group: string; items: string[] }[] = [
    {
        group: 'Documentos',
        items: [
            'Facturas (FT) e facturas-recibo (FR)',
            'Facturas genéricas (GF)',
            'Talões de venda (TV)',
            'Recibos (RG) que liquidam várias facturas',
            'Notas de crédito e de débito (NC, ND)',
            'Orçamentos que se convertem em factura',
            'Avenças com preparação de rascunhos',
            'PDF com QR, assinatura e o seu logótipo',
            'Envio dos documentos por email ao cliente',
        ],
    },
    {
        group: 'Gestão',
        items: [
            'Ponto de venda com abertura e fecho de caixa',
            'Clientes com prazos e limite de crédito',
            'Tabelas de preços e preços por cliente',
            'Artigos, inventário e movimentos de stock',
            'Vários estabelecimentos, cada um com a sua série',
            'Extractos, dívidas e análise de vendas',
            'Despesas e fornecedores a partir da Caixa AGT',
        ],
    },
];

/**
 * The AGT certificate, quoted exactly as issued for facturac.ao version 1.1.0.
 * Nothing here goes beyond what it states; the issue date is left out because
 * it tells a buyer nothing.
 */
const certification = {
    number: 'FE/419/AGT/2026',
    version: '1.1.0',
};

/** Moving over is a real sequence, so it is the one place numbers are used. */
const switchingSteps: { title: string; detail: string }[] = [
    {
        title: 'Exporte do programa actual',
        detail: 'O Excel ou o CSV que já usa, ou a exportação de outra aplicação.',
    },
    {
        title: 'Carregue e confira',
        detail: 'Vê o que vai entrar e o que precisa de revisão antes de gravar.',
    },
    {
        title: 'Confirme',
        detail: 'Clientes e artigos ficam prontos para facturar.',
    },
];

const questions = [
    {
        question: 'Posso experimentar antes de emitir uma factura?',
        answer: 'Sim. Pode importar clientes e artigos, preparar um rascunho e rever os totais. Com a ligação à AGT configurada, pode ainda simular a assinatura. A simulação não usa um número da série nem envia uma factura.',
    },
    {
        question: 'O que preciso de ter à mão para começar?',
        answer: 'O NIF, os dados da empresa e do estabelecimento, acesso ao email e um dispositivo para proteger a conta. O representante vai precisar da chave do contribuinte do Portal do Contribuinte para verificar a ligação e pedir uma série.',
    },
    {
        question: 'Posso usar a chave guardada no telemóvel?',
        answer: 'Nos dispositivos compatíveis, pode guardar a chave cifrada no navegador. Ao aprovar uma operação, confirme com o método de desbloqueio do dispositivo. Também pode introduzir a chave em cada aprovação.',
    },
    {
        question: 'E se já tiver emitido facturas noutro programa?',
        answer: 'Conserve o arquivo do programa anterior. Na Facturac, peça a série à AGT para o ano, o estabelecimento e o tipo de documento que vai usar. A importação traz clientes e artigos.',
    },
    {
        question: 'O que acontece se esgotar os documentos do mês?',
        answer: 'Pode continuar a guardar rascunhos. Se houver pacotes extra disponíveis, um administrador pode comprá-los em «Plano e cobrança». Os documentos extra expiram no fim do mês em que o pagamento é confirmado, à hora de Luanda.',
    },
    {
        question: 'O que faço se perder a ligação?',
        answer: 'Quando a ligação voltar, consulte Documentos e o Monitor AGT antes de repetir qualquer operação. Confirme se a factura já recebeu um número e se a AGT respondeu.',
    },
    {
        question: 'Posso corrigir uma factura já emitida?',
        answer: 'O documento original permanece no registo. Para corrigir um valor facturado a mais, prepare uma nota de crédito ligada à factura, indique o motivo e confira os valores antes de aprovar.',
    },
];
</script>
<template>
    <div class="landing">
        <Head>
            <title>Facturação electrónica em Angola</title>
            <meta
                name="description"
                content="Software de facturação certificado pela AGT. Emita facturas electrónicas em Angola, confira cobranças e importe despesas da Caixa AGT. Conheça os planos em kwanzas."
            />
        </Head>
        <a
            href="#conteudo"
            class="sr-only focus-ring focus:not-sr-only focus:absolute focus:z-[70] focus:bg-[var(--surface-page)] focus:p-4"
            >Saltar para o conteúdo</a
        >
        <header class="masthead">
            <nav aria-label="Principal" class="wrap">
                <a
                    href="#topo"
                    class="brand focus-ring"
                    aria-label="Facturac, início"
                    @click="menuOpen = false"
                >
                    <BrandWordmark class="w-full" />
                </a>
                <div class="wide-links">
                    <a
                        v-for="section in sections"
                        :key="section.href"
                        :href="section.href"
                        class="focus-ring"
                        >{{ section.label }}</a
                    >
                </div>
                <div class="header-actions">
                    <Link :href="login.url()" class="sign-in focus-ring"
                        >Entrar</Link
                    >
                    <Link :href="register.url()" class="primary focus-ring">
                        Abrir conta grátis<ArrowRight
                            class="size-4"
                            aria-hidden="true"
                        />
                    </Link>
                    <button
                        ref="menuButton"
                        type="button"
                        class="menu-switch focus-ring"
                        :aria-expanded="menuOpen"
                        aria-controls="menu-movel"
                        @click="menuOpen = !menuOpen"
                    >
                        <span class="sr-only">{{
                            menuOpen ? 'Fechar menu' : 'Abrir menu'
                        }}</span>
                        <component
                            :is="menuOpen ? X : Menu"
                            class="size-5"
                            aria-hidden="true"
                        />
                    </button>
                </div>
            </nav>
            <nav
                id="menu-movel"
                aria-label="Navegação móvel"
                class="small-links wrap"
                v-show="menuOpen"
            >
                <a
                    v-for="section in sections"
                    :key="section.href"
                    :href="section.href"
                    class="focus-ring"
                    @click="menuOpen = false"
                    >{{ section.label
                    }}<ArrowRight class="size-4" aria-hidden="true"
                /></a>
                <Link :href="register.url()" class="focus-ring"
                    >Abrir conta grátis<ArrowRight
                        class="size-4"
                        aria-hidden="true"
                /></Link>
            </nav>
        </header>
        <main id="conteudo" tabindex="-1">
            <section id="topo" class="wrap introduction">
                <div class="opening">
                    <a href="#prazo" class="certified focus-ring">
                        <BadgeCheck
                            aria-hidden="true"
                            :stroke-width="1.7"
                            class="size-[1.125rem] shrink-0"
                        />
                        Software de facturação certificado pela AGT
                    </a>
                    <h1>Facture e saiba<br />quem lhe deve<span>.</span></h1>
                    <p class="lead">
                        Emita facturas electrónicas em Angola, acompanhe os
                        pagamentos e importe despesas da AGT. No computador ou
                        no telemóvel.
                    </p>
                    <div class="actions">
                        <Link :href="register.url()" class="primary focus-ring"
                            >Abrir conta grátis<ArrowRight
                                aria-hidden="true"
                                class="size-4"
                        /></Link>
                        <a href="#precos" class="secondary focus-ring"
                            >Ver preços</a
                        >
                    </div>
                    <p class="fineprint">
                        <template v-if="trialDays > 0"
                            >{{
                                trialDays === 1
                                    ? '1 dia grátis'
                                    : trialDays + ' dias grátis'
                            }}, sem cartão.</template
                        >
                        <template v-else
                            >Sem cartão para abrir a conta.</template
                        >
                    </p>
                </div>
                <picture class="bay">
                    <img
                        width="1320"
                        height="880"
                        src="/images/landing/luanda-1320.webp"
                        srcset="
                            /images/landing/luanda-720.webp   720w,
                            /images/landing/luanda-1320.webp 1320w
                        "
                        sizes="(max-width: 760px) 96vw, (max-width: 1280px) 52vw, 680px"
                        alt="Ilustração da Marginal de Luanda vista da baía, com o sol por trás dos edifícios."
                        fetchpriority="high"
                    />
                </picture>
            </section>

            <LandingShowcase class="wrap" />

            <section id="comecar" class="wrap block-section split">
                <div>
                    <p class="eyeline">Primeiros passos</p>
                    <h2>Da conta à primeira factura.</h2>
                    <p class="description">
                        Veja o que precisa de preparar antes de emitir. A última
                        palavra é sempre do representante que aprova a
                        assinatura.
                    </p>
                    <a
                        v-if="setupGuideUrl"
                        :href="setupGuideUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-action focus-ring"
                    >
                        <BookOpen class="size-4" aria-hidden="true" />Guia
                        ilustrado (PDF)<ArrowUpRight
                            class="size-4"
                            aria-hidden="true"
                        />
                    </a>
                </div>
                <ol class="steps" role="list">
                    <li v-for="(step, index) in firstSteps" :key="step.title">
                        <span aria-hidden="true">{{ index + 1 }}</span>
                        <div>
                            <h3>{{ step.title }}</h3>
                            <p>{{ step.detail }}</p>
                        </div>
                    </li>
                </ol>
            </section>

            <section id="momentos" class="wrap block-section ruled">
                <p class="eyeline">No dia a dia</p>
                <h2>Como funciona na prática?</h2>
                <div
                    class="situations"
                    role="group"
                    aria-label="Escolher um momento do negócio"
                >
                    <template
                        v-for="(moment, index) in moments"
                        :key="moment.tag"
                    >
                        <h3>
                            <button
                                :id="`momento-${index}`"
                                class="focus-ring"
                                type="button"
                                :aria-expanded="selectedMomentIndex === index"
                                :aria-controls="`momento-detalhe-${index}`"
                                @click="
                                    selectedMomentIndex =
                                        selectedMomentIndex === index
                                            ? null
                                            : index
                                "
                                @keydown="moveMoment($event, index)"
                            >
                                {{ moment.situation }}
                                <component
                                    :is="
                                        index === selectedMomentIndex
                                            ? Minus
                                            : Plus
                                    "
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                />
                            </button>
                        </h3>
                        <div
                            v-show="selectedMomentIndex === index"
                            :id="`momento-detalhe-${index}`"
                            role="region"
                            :aria-labelledby="`momento-${index}`"
                            class="example"
                            :style="{ gridRowEnd: 'span ' + moments.length }"
                        >
                            <p>{{ moment.answer }}</p>
                            <div class="example-document">
                                <p class="example-label">
                                    {{ moment.proof.eyebrow }}
                                    <span>Exemplo</span>
                                </p>
                                <h4>{{ moment.proof.title }}</h4>
                                <dl>
                                    <div
                                        v-for="row in moment.proof.rows"
                                        :key="row.label"
                                    >
                                        <dt>{{ row.label }}</dt>
                                        <dd
                                            :class="{
                                                'tabular-nums': row.numeric,
                                            }"
                                        >
                                            {{ row.value }}
                                        </dd>
                                    </div>
                                </dl>
                                <p
                                    class="example-status"
                                    :data-tone="moment.proof.tone"
                                >
                                    {{ moment.proof.status }}
                                </p>
                            </div>
                            <p v-if="moment.proof.note" class="fineprint">
                                {{ moment.proof.note }}
                            </p>
                        </div>
                    </template>
                    <div
                        v-if="selectedMomentIndex === null"
                        class="example-empty"
                        :style="{ gridRowEnd: 'span ' + moments.length }"
                    >
                        Escolha uma situação para ver um exemplo.
                    </div>
                </div>
            </section>

            <section id="pequenos" class="band">
                <div class="wrap split">
                    <div>
                        <p class="eyeline">No telemóvel</p>
                        <h2>O que tem a receber, onde estiver.</h2>
                        <p class="description">
                            Abra a conta do cliente e reveja o valor em atraso.
                            Se quiser enviar um lembrete, pode ler e editar a
                            mensagem antes de confirmar.
                        </p>
                        <ul class="ticks" role="list">
                            <li
                                v-for="promise in forSmallBusiness"
                                :key="promise"
                            >
                                <Check aria-hidden="true" class="size-4" />{{
                                    promise
                                }}
                            </li>
                        </ul>
                        <Link
                            :href="register.url()"
                            class="text-action focus-ring"
                            >Abrir conta grátis<ArrowRight
                                class="size-4"
                                aria-hidden="true"
                        /></Link>
                    </div>
                    <div class="phones">
                        <div>
                            <DevicePhone
                                kind="iphone"
                                src="/images/landing/iphone-today.webp"
                                :width="786"
                                :height="1554"
                                time="14:36"
                                alt="Ecrã Hoje no iPhone com a facturação do dia e os valores por receber."
                            />
                        </div>
                        <div>
                            <DevicePhone
                                kind="android"
                                src="/images/landing/android-debts.webp"
                                :width="824"
                                :height="1720"
                                time="14:36"
                                alt="Dívidas dos clientes e respectivos prazos no Android."
                            />
                        </div>
                    </div>
                </div>
            </section>

            <!-- ------------------------------------------------------- counter -->
            <section id="balcao" class="wrap block-section counter">
                <div>
                    <p class="eyeline">Ponto de venda</p>
                    <h2>Ao balcão, é tocar e cobrar.</h2>
                    <ul class="ticks" role="list">
                        <li v-for="promise in atTheCounter" :key="promise">
                            <Check aria-hidden="true" class="size-4" />{{
                                promise
                            }}
                        </li>
                    </ul>
                </div>
                <a
                    href="/images/landing/till-2880.webp"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="focus-ring"
                >
                    <img
                        src="/images/landing/till-1440.webp"
                        srcset="
                            /images/landing/till-1440.webp 1440w,
                            /images/landing/till-2880.webp 2880w
                        "
                        sizes="(max-width: 900px) 94vw, 720px"
                        alt="O ponto de venda da aplicação com três artigos na venda e o total a cobrar."
                        loading="lazy"
                        decoding="async"
                        width="1440"
                        height="900"
                    />
                    <span
                        >Ampliar exemplo
                        <ArrowUpRight aria-hidden="true" class="size-4"
                    /></span>
                </a>
            </section>

            <section id="mudar" class="wrap block-section split ruled">
                <div>
                    <p class="eyeline">Mudar de programa</p>
                    <h2>Clientes e artigos mudam consigo.</h2>
                    <p class="description">
                        Traga os dados que usa todos os dias em Excel ou CSV.
                        Guarde o arquivo de facturas do programa anterior.
                    </p>
                    <Link :href="register.url()" class="text-action focus-ring"
                        >Abrir conta grátis<ArrowRight
                            class="size-4"
                            aria-hidden="true"
                    /></Link>
                </div>
                <ol class="steps" role="list">
                    <li
                        v-for="(step, index) in switchingSteps"
                        :key="step.title"
                    >
                        <span aria-hidden="true">{{ index + 1 }}</span>
                        <div>
                            <h3>{{ step.title }}</h3>
                            <p>{{ step.detail }}</p>
                        </div>
                    </li>
                </ol>
            </section>

            <section id="prazo" class="wrap trust ruled">
                <div id="certificacao">
                    <BadgeCheck
                        class="size-6 shrink-0"
                        :stroke-width="1.6"
                        aria-hidden="true"
                    />
                    <div>
                        <h2>Certificação da AGT</h2>
                        <p>
                            {{ certification.number }} · Versão
                            {{ certification.version }}
                        </p>
                    </div>
                </div>
                <div>
                    <p>
                        A AGT indica 1 de Janeiro de 2027 para a extensão da
                        factura electrónica aos restantes contribuintes dos
                        regimes Geral e Simplificado do IVA.
                    </p>
                    <a
                        href="https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw43/mjq2/~edisp/minfin7246724.pdf#page=30"
                        class="text-action focus-ring"
                        target="_blank"
                        rel="noopener noreferrer"
                        >Consultar a Folha Tributária da AGT (PDF)<ArrowUpRight
                            class="size-4"
                            aria-hidden="true"
                    /></a>
                </div>
            </section>
            <section class="wrap block-section ruled" id="precos">
                <div class="price-heading">
                    <div>
                        <h2>Preços</h2>
                        <p class="description">
                            <template v-if="trialDays > 0"
                                >Experimente durante
                                {{
                                    trialDays === 1
                                        ? '1 dia'
                                        : trialDays + ' dias'
                                }}
                                sem cartão.</template
                            >
                            <template v-else>Abra a conta sem cartão.</template>
                            <template v-if="packages.length || plans.length">
                                Escolha um pacote à medida da empresa.
                            </template>
                        </p>
                    </div>
                    <PeriodSwitch
                        v-if="packages.length > 0 && periods.length > 1"
                        :model-value="activePeriod"
                        :options="periods"
                        label="Período de pagamento"
                        compact
                        @update:model-value="choosePeriod"
                    />
                </div>

                <template v-if="packages.length > 0">
                    <p class="sr-only" role="status" aria-live="polite">
                        {{ periodAnnouncement }}
                    </p>
                    <div class="packages">
                        <article
                            v-for="(card, index) in packageCards"
                            :key="card.offer.name"
                            :data-featured="!!card.offer.is_featured"
                            :aria-labelledby="`pacote-${index}`"
                        >
                            <header>
                                <div class="package-name">
                                    <h3 :id="`pacote-${index}`">
                                        {{ card.offer.name }}
                                    </h3>
                                    <span v-if="card.offer.is_featured"
                                        >Recomendado</span
                                    >
                                </div>
                                <p
                                    v-if="card.offer.summary"
                                    class="package-summary"
                                >
                                    {{ card.offer.summary }}
                                </p>
                            </header>
                            <div>
                                <template v-if="card.price">
                                    <p class="price">
                                        <strong>{{ card.price.amount }}</strong>
                                        <span
                                            >{{
                                                currencyLabel(
                                                    card.price.currency,
                                                )
                                            }}
                                            {{ card.price.period_label }}</span
                                        >
                                    </p>
                                    <p
                                        class="savings"
                                        v-if="card.price.months > 1"
                                    >
                                        ≈ {{ card.price.monthly_equivalent }}
                                        {{ currencyLabel(card.price.currency) }}
                                        por mês
                                        <span
                                            v-if="
                                                card.price.saving_percentage !==
                                                null
                                            "
                                            >Poupa
                                            {{
                                                card.price.saving_percentage
                                            }}%</span
                                        >
                                    </p>
                                </template>
                                <template v-else>
                                    <p class="unavailable">
                                        Indisponível neste período
                                    </p>
                                    <p v-if="card.otherPeriods" class="savings">
                                        Opções para este pacote ·
                                        {{ card.otherPeriods }}
                                    </p>
                                </template>
                            </div>
                            <p class="limit">
                                {{
                                    monthlyDocumentLabel(
                                        card.offer.monthly_document_limit,
                                    )
                                }}
                            </p>
                            <Link
                                v-if="card.price"
                                :href="register.url()"
                                :class="
                                    card.offer.is_featured
                                        ? 'primary'
                                        : 'secondary'
                                "
                                class="focus-ring"
                            >
                                Abrir conta grátis<span class="sr-only">
                                    para o pacote {{ card.offer.name }}</span
                                >
                                <ArrowRight
                                    v-if="card.offer.is_featured"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                            </Link>
                            <button
                                v-else-if="card.fallbackPrice"
                                type="button"
                                class="secondary focus-ring"
                                @click="
                                    choosePeriod(
                                        card.fallbackPrice?.interval ??
                                            activePeriod,
                                    )
                                "
                            >
                                Ver preço
                                {{
                                    card.fallbackPrice.interval_label.toLowerCase()
                                }}
                            </button>
                            <span v-else></span>
                            <div class="features">
                                <p v-if="card.buildsOn">
                                    Tudo do {{ card.buildsOn
                                    }}{{
                                        card.features.length ? ' e ainda' : ''
                                    }}
                                </p>
                                <p v-else-if="card.features.length">
                                    Incluído no pacote
                                </p>
                                <ul
                                    v-if="card.features.length"
                                    class="ticks"
                                    role="list"
                                >
                                    <li
                                        v-for="feature in card.features"
                                        :key="feature"
                                    >
                                        <Check
                                            class="size-4"
                                            aria-hidden="true"
                                        />{{ feature }}
                                    </li>
                                </ul>
                            </div>
                            <p class="fineprint">
                                <template
                                    v-if="
                                        card.offer.trial_days > 0 &&
                                        card.offer.trial_days !== trialDays
                                    "
                                >
                                    {{
                                        card.offer.trial_days === 1
                                            ? '1 dia de experiência, sem cartão.'
                                            : card.offer.trial_days +
                                              ' dias de experiência, sem cartão.'
                                    }}
                                </template>
                            </p>
                        </article>
                    </div>
                    <details v-if="showComparison" class="group compare">
                        <summary class="focus-ring">
                            <span class="group-open:hidden"
                                >Comparar os pacotes linha a linha</span
                            >
                            <span class="hidden group-open:inline"
                                >Esconder a comparação</span
                            >
                            <ChevronDown class="size-4" aria-hidden="true" />
                        </summary>
                        <div
                            class="relative mt-6 overflow-x-auto"
                            tabindex="0"
                            role="region"
                            aria-label="Comparar pacotes"
                        >
                            <table class="w-full min-w-[36rem] text-left">
                                <caption class="sr-only">
                                    O que cada pacote inclui
                                </caption>
                                <thead>
                                    <tr
                                        class="border-b border-brand-950 dark:border-white"
                                    >
                                        <th
                                            scope="col"
                                            class="w-2/5 pb-3 text-sm font-semibold text-brand-500 normal-case dark:text-zinc-400"
                                        >
                                            Funcionalidade
                                        </th>
                                        <th
                                            v-for="offer in packages"
                                            :key="offer.name"
                                            scope="col"
                                            :style="{
                                                width: `${60 / packages.length}%`,
                                            }"
                                            :class="[
                                                offer.is_featured
                                                    ? 'bg-accent-50 dark:bg-accent-400/[0.06]'
                                                    : '',
                                                'pt-3 pb-3 text-center font-display text-lg font-normal tracking-[-0.02em]',
                                            ]"
                                        >
                                            {{ offer.name }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        class="border-b border-zinc-900/10 dark:border-white/10"
                                    >
                                        <th
                                            scope="row"
                                            class="py-3 pe-4 text-[0.95rem] font-normal"
                                        >
                                            Documentos fiscais por mês
                                        </th>
                                        <td
                                            v-for="offer in packages"
                                            :key="offer.name"
                                            :class="[
                                                offer.is_featured
                                                    ? 'bg-accent-50 dark:bg-accent-400/[0.06]'
                                                    : '',
                                                'py-3 text-center numeric font-semibold',
                                            ]"
                                        >
                                            {{
                                                offer.monthly_document_limit?.toLocaleString(
                                                    'pt-AO',
                                                ) ?? 'Sem limite'
                                            }}
                                        </td>
                                    </tr>
                                    <tr
                                        v-for="row in comparison"
                                        :key="row.feature"
                                        class="border-b border-zinc-900/10 dark:border-white/10"
                                    >
                                        <th
                                            scope="row"
                                            class="py-3 pe-4 text-[0.95rem] font-normal"
                                        >
                                            {{ row.feature }}
                                        </th>
                                        <td
                                            v-for="(
                                                included, column
                                            ) in row.included"
                                            :key="column"
                                            :class="[
                                                packages[column]?.is_featured
                                                    ? 'bg-accent-50 dark:bg-accent-400/[0.06]'
                                                    : '',
                                                'py-3 text-center',
                                            ]"
                                        >
                                            <Check
                                                v-if="included"
                                                class="mx-auto size-4 text-accent-500"
                                                aria-hidden="true"
                                            />
                                            <span
                                                v-else
                                                class="text-brand-400 dark:text-zinc-600"
                                                aria-hidden="true"
                                                >—</span
                                            >
                                            <span class="sr-only">{{
                                                included
                                                    ? 'Incluído'
                                                    : 'Não incluído'
                                            }}</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </details>
                </template>
                <div v-else-if="plans.length > 0" class="packages simple">
                    <article v-for="plan in plans" :key="plan.name">
                        <header>
                            <h3>{{ plan.name }}</h3>
                            <p v-if="plan.summary" class="package-summary">
                                {{ plan.summary }}
                            </p>
                        </header>
                        <p class="price">
                            <strong>{{ plan.amount }}</strong
                            ><span
                                >{{ currencyLabel(plan.currency) }} /
                                {{ plan.interval }}</span
                            >
                        </p>
                        <p class="limit">
                            {{
                                monthlyDocumentLabel(
                                    plan.monthly_document_limit,
                                )
                            }}
                        </p>
                        <Link
                            :href="register.url()"
                            class="secondary focus-ring"
                            >Abrir conta grátis<span class="sr-only">
                                para o plano {{ plan.name }}</span
                            ></Link
                        >
                        <ul class="ticks" role="list">
                            <li v-for="feature in plan.features" :key="feature">
                                <Check class="size-4" aria-hidden="true" />{{
                                    feature
                                }}
                            </li>
                        </ul>
                        <p class="fineprint" v-if="plan.trial_days > 0">
                            {{
                                plan.trial_days === 1
                                    ? '1 dia grátis'
                                    : plan.trial_days + ' dias grátis'
                            }}
                        </p>
                    </article>
                </div>
                <dl v-else class="conditions">
                    <div
                        v-for="assurance in openingAnAccount"
                        :key="assurance.term"
                    >
                        <dt>{{ assurance.term }}</dt>
                        <dd>{{ assurance.value }}</dd>
                    </div>
                </dl>
                <dl v-if="packages.length || plans.length" class="conditions">
                    <div v-for="term in pricingTerms" :key="term.term">
                        <dt>{{ term.term }}</dt>
                        <dd>{{ term.value }}</dd>
                    </div>
                </dl>
                <details class="inventory" id="incluido">
                    <summary class="focus-ring">
                        Documentos e funcionalidades disponíveis<ChevronDown
                            class="size-4"
                            aria-hidden="true"
                        />
                    </summary>
                    <div class="inventory-grid">
                        <div v-for="group in included" :key="group.group">
                            <h3>{{ group.group }}</h3>
                            <ul role="list">
                                <li v-for="item in group.items" :key="item">
                                    {{ item }}
                                </li>
                            </ul>
                        </div>
                        <div>
                            <h3>Fiscal</h3>
                            <dl>
                                <div v-for="row in obligations" :key="row.term">
                                    <dt>{{ row.term }}</dt>
                                    <dd>{{ row.value }}</dd>
                                </div>
                            </dl>
                        </div>
                    </div>
                </details>
            </section>
            <LandingDevelopers
                :support-email="contact.support_email"
                :integration-packages="integrationPackages"
                class="integration wrap block-section ruled"
            />
            <section id="perguntas" class="wrap block-section split ruled">
                <div>
                    <h2>Perguntas frequentes</h2>
                    <a
                        v-if="contact.support_email"
                        :href="'mailto:' + contact.support_email"
                        class="text-action focus-ring"
                        >{{ contact.support_email
                        }}<ArrowUpRight class="size-4" aria-hidden="true"
                    /></a>
                </div>
                <div class="faq-list">
                    <details
                        v-for="(item, index) in questions"
                        :key="item.question"
                        :open="index === 0"
                    >
                        <summary class="focus-ring">
                            {{ item.question
                            }}<ChevronDown class="size-4" aria-hidden="true" />
                        </summary>
                        <p>{{ item.answer }}</p>
                    </details>
                </div>
            </section>
            <section class="wrap finale ruled">
                <div>
                    <h2>Prepare a sua primeira factura.</h2>
                    <Link :href="register.url()" class="primary focus-ring"
                        >Abrir conta grátis<ArrowRight
                            aria-hidden="true"
                            class="size-4"
                    /></Link>
                </div>
                <div class="closing-logo">
                    <BrandWordmark
                        ref="closingWordmark"
                        animated
                        title="facturação transforma-se em facturac.ao"
                        class="w-full"
                    />
                    <button
                        type="button"
                        class="focus-ring"
                        @click="closingWordmark?.replay()"
                    >
                        <RotateCcw class="size-3.5" aria-hidden="true" />Ver
                        outra vez
                    </button>
                </div>
            </section>
        </main>
        <footer class="wrap ruled">
            <div>
                <a
                    href="#topo"
                    class="brand focus-ring"
                    aria-label="Facturac, voltar ao início"
                    ><BrandWordmark class="w-full"
                /></a>
                <p v-if="contact.company">{{ contact.company }}</p>
                <p>Certificado da AGT n.º {{ certification.number }}</p>
            </div>
            <nav aria-label="Produto">
                <p>Produto</p>
                <a
                    v-for="section in footerSections"
                    :key="section.href"
                    :href="section.href"
                    class="focus-ring"
                    >{{ section.label }}</a
                >
            </nav>
            <nav aria-label="Legal">
                <p>Legal</p>
                <Link :href="legalShow.url('termos')" class="focus-ring"
                    >Termos</Link
                >
                <Link :href="legalShow.url('privacidade')" class="focus-ring"
                    >Privacidade</Link
                >
                <Link :href="legalShow.url('cookies')" class="focus-ring"
                    >Cookies</Link
                >
                <a
                    v-if="contact.support_email"
                    :href="'mailto:' + contact.support_email"
                    class="focus-ring"
                    >{{ contact.support_email }}</a
                >
            </nav>
        </footer>
        <CookieConsent />
    </div>
</template>
<style scoped>
.landing {
    --rhythm: clamp(4rem, 7.2vw, 7.25rem);
    --landing-inset: clamp(1.25rem, 5vw, 5rem);
    --paragraph: var(--ui-ink-2);
    --muted: var(--ui-ink-3);
    --line: var(--ui-hairline);
    background-color: var(--surface-page);
    color: var(--ui-ink);
    font-size: 1rem;
    line-height: 1.55;
    letter-spacing: -0.013em;
    min-block-size: 100dvh;
    overflow: clip;
}
.landing .wrap {
    inline-size: min(calc(100% - 2 * var(--landing-inset)), 75rem);
    margin-inline: auto;
    max-inline-size: none;
}
:where(section, figure, details, main, div)[id] {
    scroll-margin-block-start: 5.5rem;
}
.landing .block-section {
    padding-block: var(--rhythm);
}
.ruled {
    border-block-start: 1px solid var(--line);
}
.brand {
    display: inline-flex;
    inline-size: 9.25rem;
    flex: none;
    align-items: center;
}
.masthead {
    position: sticky;
    inset-block-start: 0;
    z-index: 40;
    color: var(--ui-ink);
    background: var(--surface-page);
    border-block-end: 1px solid var(--line);
}
.masthead nav:first-child,
.header-actions,
.wide-links,
.actions,
.primary,
.secondary,
.text-action,
.certified,
.menu-switch {
    display: flex;
    align-items: center;
}
.masthead nav:first-child {
    min-block-size: 4.5rem;
    justify-content: space-between;
    font-size: 0.875rem;
    line-height: 1.35;
    font-weight: 500;
}
.header-actions {
    gap: 1.375rem;
}
.wide-links {
    gap: clamp(1.125rem, 2.4vw, 2.25rem);
    color: var(--paragraph);
}
.sign-in,
.wide-links a {
    display: inline-flex;
    align-items: center;
    min-block-size: 2.75rem;
}
.menu-switch,
.small-links {
    display: none;
}
.primary,
.secondary {
    justify-content: center;
    width: fit-content;
    min-block-size: 2.875rem;
    gap: 0.75rem;
    padding: 0.6875rem 1.25rem;
    font-size: 0.9375rem;
    line-height: 1.4;
    font-weight: 550;
    letter-spacing: -0.015em;
    border-radius: 0.5rem;
    transition:
        background-color 0.15s,
        border-color 0.15s;
}
.primary {
    background: var(--ui-ink);
    color: var(--surface-page);
    box-shadow: 0 1px 2px rgb(15 22 38/0.1);
}
.secondary {
    color: var(--ui-ink);
    border: 1px solid var(--ui-line-strong);
}
.masthead .primary {
    min-block-size: 2.375rem;
    padding: 0.5rem 0.875rem;
    gap: 0.625rem;
    font-size: 0.875rem;
    border-radius: 0.4375rem;
}
.primary svg,
.text-action svg:last-child {
    flex: none;
    transition: translate 0.16s ease-out;
}
.text-action,
.certified {
    display: inline-flex;
    width: fit-content;
    min-block-size: 2.75rem;
    gap: 0.5rem;
    font-weight: 550;
    line-height: 1.35;
    font-size: 0.9375rem;
}
.text-action {
    margin-block-start: 1.25rem;
}
.introduction {
    display: grid;
    grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr);
    gap: 2%;
    align-items: center;
    padding-block: clamp(3rem, 5.75vw, 6.25rem) clamp(2.5rem, 5.5vw, 5.5rem);
}
.certified {
    min-block-size: 1.5rem;
    font-size: 0.84375rem;
    font-weight: 500;
    letter-spacing: -0.004em;
    color: var(--paragraph);
}
.certified svg {
    color: var(--ui-ink);
}
h1 {
    margin-block-start: 1.25rem;
    font-size: clamp(2.625rem, 5.1vw, 4.375rem);
    line-height: 1.03;
    font-weight: 590;
    letter-spacing: -0.062em;
    text-wrap: balance;
}
h1 span {
    color: var(--color-accent-400);
}
.lead {
    max-inline-size: 28.5rem;
    margin-block-start: 1.5rem;
    color: var(--paragraph);
    font-size: clamp(1rem, 1.34vw, 1.1875rem);
    line-height: 1.56;
    text-wrap: pretty;
}
.bay {
    display: block;
    inline-size: 110%;
    mask-image: linear-gradient(
        to bottom,
        transparent,
        #000 13%,
        #000 97%,
        transparent
    );
    margin-block-start: -7%;
    margin-inline-start: -4%;
    pointer-events: none;
    user-select: none;
    mix-blend-mode: multiply;
}
.bay img {
    display: block;
    inline-size: 100%;
    mask-image: linear-gradient(
        to right,
        transparent,
        #000 3%,
        #000 97%,
        transparent
    );
}
:global(.dark .landing .bay) {
    mix-blend-mode: screen;
    filter: invert(1) hue-rotate(180deg);
}
.actions {
    flex-wrap: wrap;
    gap: 0.75rem;
    margin-block-start: 1.875rem;
}
.fineprint {
    font-size: 0.8125rem;
    line-height: 1.55;
    color: var(--muted);
}
.opening .fineprint {
    margin-block-start: 0.8125rem;
}
.split,
.trust,
.finale {
    display: grid;
    grid-template-columns: minmax(0, 0.82fr) minmax(0, 1.18fr);
    gap: clamp(2rem, 7vw, 7.5rem);
}
h2,
.integration :deep(h2) {
    font-family: var(--font-sans);
    font-size: clamp(2rem, 3.55vw, 3rem);
    line-height: 1.1;
    letter-spacing: -0.05em;
    font-weight: 570;
    text-wrap: balance;
}
.eyeline {
    color: var(--muted);
    font-size: 0.875rem;
    font-weight: 500;
    margin-block-end: 1.125rem;
}
h3,
h4 {
    font-weight: 550;
    letter-spacing: -0.025em;
}
.description {
    margin-block-start: 1.125rem;
    max-inline-size: 40ch;
    font-size: 1.0625rem;
    color: var(--paragraph);
    line-height: 1.65;
}
.steps li {
    display: flex;
    align-items: baseline;
    gap: clamp(1.25rem, 3.2vw, 3rem);
    padding-block: 1.375rem;
}
.steps li:first-child {
    padding-block-start: 0;
}
.steps li:last-child {
    padding-block-end: 0;
}
.steps li + li {
    border-block-start: 1px solid var(--line);
}
.steps li > span {
    font-size: 0.875rem;
    font-weight: 450;
    color: var(--muted);
    font-variant-numeric: tabular-nums;
}
.steps li > span::before {
    content: '0';
}
.steps h3 {
    font-size: 1.125rem;
}
.steps p {
    margin-block-start: 0.25rem;
    color: var(--paragraph);
    max-inline-size: 58ch;
    line-height: 1.6;
}
.situations {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr);
    column-gap: clamp(2rem, 6vw, 6rem);
    margin-block-start: 3rem;
}
.situations h3 {
    grid-column: 1;
    display: grid;
    min-inline-size: 0;
}
.situations h3 + h3,
.situations h3:not(:first-child) {
    border-block-start: 1px solid var(--line);
}
.situations button,
.landing summary {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    padding-block: 1.25rem;
    text-align: start;
    line-height: 1.45;
    font-size: 1.0625rem;
    font-weight: 500;
    letter-spacing: -0.02em;
}
.situations button {
    inline-size: 100%;
    font-size: clamp(1rem, 1.4vw, 1.1875rem);
    color: var(--muted);
}
.situations button[aria-expanded='true'] {
    color: var(--ui-ink);
}
.situations button svg {
    margin-inline-end: 0.25rem;
}
.situations button[aria-expanded='true'] svg {
    stroke-width: 2.25;
}
.example,
.example-empty {
    grid-column: 2;
    grid-row-start: 1;
    background: var(--ui-head);
    border-radius: 0.75rem;
    padding: clamp(1.25rem, 3.6vw, 3rem);
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 1.5rem;
    min-inline-size: 0;
}
.example > p:first-child {
    font-size: 1.0625rem;
    line-height: 1.55;
    max-inline-size: 42ch;
}
.example-document {
    background-color: var(--surface-raised);
    padding: 1.5rem;
    border-radius: 0.375rem;
    box-shadow:
        0 0 0 1px var(--line),
        0 12px 30px -15px rgb(25 32 48/0.19);
    font-size: 0.875rem;
    overflow-wrap: anywhere;
}
.example-label,
.example-document dl > div {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 0.25rem 0.75rem;
}
.example-label {
    font-size: 0.8125rem;
    color: var(--muted);
}
.example-document h4 {
    font-size: 1.125rem;
    margin-block: 0.125rem 1rem;
}
.example-document dl > div {
    padding-block: 0.5rem;
    border-block-start: 1px solid var(--line);
}
.example-document dt {
    color: var(--paragraph);
}
.example-document dd {
    font-weight: 500;
    text-align: end;
}
.example-status {
    font-weight: 550;
    margin-block-start: 0.75rem;
}
.example-status[data-tone='valid'] {
    color: var(--ui-positive);
}
.example-status[data-tone='pending'] {
    color: var(--ui-gold-ink);
}
.band {
    background-color: var(--ui-head);
    padding-block: calc(var(--rhythm) * 0.8);
}
.band .split,
.counter,
.finale {
    align-items: center;
}
.ticks {
    margin-block-start: 1.5rem;
    display: grid;
    gap: 0.625rem;
}
.ticks li {
    display: flex;
    gap: 0.75rem;
    align-items: flex-start;
    color: var(--paragraph);
    line-height: 1.5;
}
.ticks li svg {
    flex: none;
    margin-block-start: 0.25em;
    stroke-width: 1.75;
    color: var(--ui-ink);
}
.phones {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: clamp(0.875rem, 2.75vw, 2.5rem);
}
.phones > div {
    width: 46%;
    max-inline-size: 13.5rem;
}
.phones > div:last-child {
    max-inline-size: 13rem;
    transform: translateY(4%);
}
.counter {
    display: grid;
    grid-template-columns: minmax(0, 0.68fr) minmax(0, 1.32fr);
    gap: clamp(2rem, 5vw, 5.5rem);
}
.counter > a {
    display: block;
    min-inline-size: 0;
}
.counter img {
    border-radius: 0.5rem;
    box-shadow:
        0 0 0 1px var(--line),
        0 12px 40px -24px rgb(25 32 48/0.26);
}
.counter a span {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.375rem;
    margin-block-start: 1rem;
    font-size: 0.8125rem;
    color: var(--muted);
}
.trust {
    padding-block: 2.75rem;
}
.trust h2 {
    font-size: 1.125rem;
    line-height: 1.4;
    font-weight: 550;
    letter-spacing: -0.02em;
}
.trust > div:first-child {
    display: flex;
    gap: 0.875rem;
}
.trust p {
    font-size: 0.9375rem;
    color: var(--paragraph);
}
.trust h2 + p {
    margin-block-start: 0.375rem;
}
.trust .text-action {
    font-size: 0.875rem;
    margin-block-start: 0.25rem;
}

.price-heading,
.package-name,
.price,
.savings,
.conditions,
.inventory-grid {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 1.75rem;
}
.price-heading .description {
    max-inline-size: 50ch;
}
.packages {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
    margin-block-start: 2.5rem;
    gap: 0 2.5rem;
}
.packages article {
    display: grid;
    grid-template-rows: subgrid;
    grid-row: span 6;
    align-items: start;
    gap: 1.25rem;
    min-inline-size: 0;
    border-block-start: 1px solid var(--ui-line-strong);
    padding-block: 1.5rem;
    overflow-wrap: anywhere;
}
.packages [data-featured='true'] {
    border-block-start-color: var(--ui-ink);
    box-shadow: inset 0 1px var(--ui-ink);
}
.package-name {
    gap: 0.5rem;
}
.packages h3 {
    font-size: 1.3125rem;
    font-weight: 600;
}
.package-name span {
    display: flex;
    align-items: center;
    gap: 0.45rem;
    font-size: 0.8125rem;
    font-weight: 500;
    line-height: 1.5;
}
.package-name span::before {
    content: '';
    display: block;
    inline-size: 0.5rem;
    block-size: 0.5rem;
    background-color: var(--color-accent-400);
    border-radius: 50%;
}
.package-summary {
    margin-block-start: 0.375rem;
    font-size: 0.9375rem;
    color: var(--paragraph);
    max-inline-size: 40ch;
}
.price,
.savings {
    justify-content: flex-start;
    align-items: baseline;
    gap: 0 0.5rem;
    font-size: 0.875rem;
    line-height: 1.4;
    color: var(--paragraph);
}
.price strong {
    font-size: clamp(2rem, 2.7vw, 2.5rem);
    color: var(--ui-ink);
    font-weight: 550;
    letter-spacing: -0.05em;
    line-height: 1.15;
}
.savings {
    margin-block-start: 0.5rem;
    font-size: 0.8125rem;
}
.savings span {
    color: var(--ui-positive);
    font-weight: 500;
}
.limit,
.unavailable {
    font-size: 0.9375rem;
    font-weight: 540;
}
.packages .primary,
.packages .secondary {
    inline-size: 100%;
    min-block-size: 2.625rem;
    font-size: 0.875rem;
}
.packages .ticks {
    margin-block-start: 0.625rem;
    gap: 0.5rem;
    font-size: 0.875rem;
}
.features > p {
    font-size: 0.875rem;
    font-weight: 550;
}
.conditions,
.inventory-grid {
    align-items: start;
    gap: clamp(1.5rem, 3vw, 2.5rem);
}
.conditions {
    padding-block: 2rem;
    color: var(--ui-ink);
    border-block-start: 1px solid var(--line);
}
.conditions > div,
.inventory-grid > div {
    flex: 1 1 14rem;
}
.conditions dt,
.inventory-grid h3 {
    font-size: 0.9375rem;
    font-weight: 550;
}
.conditions dd,
.inventory-grid dd,
.inventory-grid li {
    color: var(--paragraph);
    font-size: 0.875rem;
    line-height: 1.58;
    margin-block-start: 0.375rem;
}
.inventory-grid {
    padding-block-end: 1.75rem;
}
.inventory-grid dt {
    font-size: 0.875rem;
    font-weight: 500;
    margin-block-start: 0.5rem;
}
.landing summary {
    cursor: pointer;
    list-style: none;
}
.landing summary::-webkit-details-marker {
    display: none;
}
.landing summary svg {
    flex: none;
    transition: rotate 0.15s;
}
.landing details[open] > summary svg {
    rotate: 180deg;
}
.compare {
    padding-block-end: 2.5rem;
}
.compare summary {
    justify-content: center;
    inline-size: fit-content;
    margin-inline: auto;
    min-block-size: 2.75rem;
    font-size: 0.9375rem;
    padding-block: 0.5rem;
}
.compare table {
    line-height: 1.6;
}
.inventory,
.faq-list details + details {
    border-block-start: 1px solid var(--line);
}
.inventory summary {
    font-size: 0.9375rem;
}
.landing .integration {
    padding-inline: 0;
}
.integration :deep(h2) {
    font-size: clamp(2rem, 2.9vw, 2.625rem);
}
.faq-list summary {
    font-weight: 500;
}
.faq-list p {
    line-height: 1.65;
    color: var(--paragraph);
    padding-block-end: 1.5rem;
    max-inline-size: 64ch;
}
.faq-list details:first-child summary {
    padding-block-start: 0;
}
.finale {
    padding-block: var(--rhythm);
    grid-template-columns: 1fr 0.95fr;
}
.finale .primary {
    margin-block-start: 1.75rem;
}
.closing-logo {
    display: flex;
    flex-direction: column;
    align-items: center;
}
.closing-logo button {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    min-block-size: 2.75rem;
    font-size: 0.8125rem;
    color: var(--muted);
    margin-block-start: 1rem;
}
footer {
    display: grid;
    grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr) minmax(0, 1fr);
    gap: 2.25rem;
    color: var(--muted);
    padding-block: 3.5rem;
    font-size: 0.875rem;
    overflow-wrap: anywhere;
}
footer nav {
    display: flex;
    flex-direction: column;
    align-items: start;
}
footer .brand {
    color: var(--ui-ink);
    margin-block-end: 1.25rem;
}
footer nav p {
    color: var(--ui-ink);
    font-weight: 550;
    margin-block-end: 0.625rem;
}
footer nav a {
    padding-block: 0.3125rem;
    color: var(--paragraph);
}
footer > div p + p {
    margin-block-start: 0.25rem;
}
@media (hover: hover) {
    .primary:hover {
        background: color-mix(in oklch, var(--ui-ink) 88%, var(--surface-page));
    }
    .secondary:hover {
        background-color: var(--ui-head);
        border-color: var(--ui-ink-3);
    }
    .primary:hover svg,
    .text-action:hover svg:last-child {
        translate: 2px;
    }
    .text-action:hover,
    .certified:hover,
    .sign-in:hover,
    .wide-links a:hover,
    footer nav a:hover,
    .counter a:hover span {
        color: var(--ui-ink);
        text-decoration: underline;
        text-underline-offset: 0.25em;
    }
    .situations button:hover {
        color: var(--ui-ink);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .example-document {
        animation: appear 0.18s ease-out;
    }
}
@keyframes appear {
    from {
        opacity: 0.55;
        translate: 0 0.25rem;
    }
}
@media (max-width: 62rem) {
    .masthead nav:first-child {
        min-block-size: 4rem;
    }
    .wide-links {
        display: none;
    }
    .menu-switch {
        display: grid;
        place-items: center;
        inline-size: 2.75rem;
        block-size: 2.75rem;
        margin-inline-end: -0.625rem;
    }
    .header-actions {
        gap: 1rem;
    }
    .small-links {
        display: flex;
        flex-direction: column;
        padding-block-end: 1rem;
    }
    .small-links a {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding-block: 0.875rem;
        border-block-start: 1px solid var(--line);
    }
    .certified {
        font-size: 0.8125rem;
    }
    .introduction {
        grid-template-columns: 1fr 0.98fr;
    }
    .opening .primary,
    .opening .secondary {
        font-size: 0.875rem;
        padding-inline: 0.875rem;
    }
    .split,
    .counter {
        gap: 2.5rem;
    }
    .counter {
        grid-template-columns: minmax(0, 0.82fr) minmax(0, 1fr);
    }
    .packages {
        gap: 0 1.5rem;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr));
    }
    .package-summary {
        font-size: 0.875rem;
    }
    .price-heading {
        align-items: flex-start;
    }
    .trust {
        gap: 2rem;
    }
}
@media (width < 48rem) {
    .introduction,
    .split,
    .counter,
    .trust,
    .finale,
    .situations {
        grid-template-columns: minmax(0, 1fr);
    }
    .introduction {
        padding-block: 3rem 2rem;
        row-gap: 1.75rem;
    }
    .bay {
        inline-size: 100%;
        max-inline-size: 31rem;
        margin-inline: auto;
        margin-block-start: -2rem;
    }
    h1 {
        font-size: clamp(2.375rem, 9.85vw, 4rem);
        line-height: 1.045;
        letter-spacing: -0.054em;
        margin-block-start: 0.875rem;
    }
    .opening .lead {
        margin-block-start: 1.125rem;
        line-height: 1.55;
        max-inline-size: 45ch;
    }
    .description {
        font-size: 1rem;
        max-inline-size: 48ch;
    }
    .actions {
        margin-block-start: 1.5rem;
        gap: 0.625rem;
    }
    .actions a {
        min-block-size: 2.75rem;
    }
    .split,
    .counter {
        gap: 2rem;
    }
    .steps li {
        gap: 1.25rem;
        padding-block: 1rem;
    }
    .steps p,
    .ticks li,
    .example > p:first-child,
    .faq-list p {
        font-size: 0.9375rem;
    }
    .steps h3 {
        font-size: 1.0625rem;
    }
    .situations {
        margin-block-start: 1.5rem;
    }
    .example,
    .example-empty {
        grid-column: 1;
        grid-row: auto !important;
    }
    .example-empty {
        display: none;
    }
    .example {
        gap: 1rem;
        margin-block-end: 1.25rem;
        padding: 1rem;
    }
    .example-document {
        padding: 1rem;
    }
    .example-document dl > div {
        font-size: 0.8125rem;
    }
    .situations h3:not(:first-child) {
        border-block-start: unset;
    }
    .situations button {
        border-block-end: 1px solid var(--line);
        padding-block: 1.125rem;
    }
    .situations button[aria-expanded='true'] {
        border-color: transparent;
    }
    .phones {
        margin-block: 0.75rem 1rem;
    }
    .price-heading {
        gap: 1.5rem;
    }
    .conditions {
        gap: 1.25rem;
    }
    .trust {
        row-gap: 1.25rem;
    }
    .packages {
        grid-template-columns: 1fr;
    }
    .packages article {
        gap: 1rem;
        padding-block: 1.75rem;
    }
    .packages .fineprint:empty {
        display: none;
    }
    .faq-list summary {
        font-size: 1rem;
    }
    .finale {
        gap: 3rem;
    }
    .closing-logo {
        margin-block-start: 1rem;
        max-inline-size: 24rem;
    }
    footer {
        grid-template-columns: 1fr 1fr;
        gap: 1.625rem;
        padding-block: 2.5rem;
    }
    footer > div {
        grid-column: 1/-1;
    }
    footer nav a {
        padding-block: 0.625rem;
    }
}
@media (max-width: 37.5rem) {
    .brand {
        inline-size: 7.625rem;
    }
    .masthead .primary {
        display: none;
    }
    .masthead .sign-in {
        font-size: 0.875rem;
        padding-inline: 0.625rem;
    }
    .masthead nav:first-child {
        min-block-size: 3.75rem;
    }
    .header-actions {
        gap: 0.5rem;
    }
    .certified {
        font-size: 0.78125rem;
    }
    .introduction {
        padding-block-start: 2.375rem;
    }
}
@media (max-width: 22rem) {
    .brand {
        inline-size: 6.875rem;
    }

    .certified {
        font-size: 0.75rem;
    }
    .actions {
        gap: 0.5rem;
    }
    .opening .primary,
    .opening .secondary {
        padding-inline: 0.75rem;
        gap: 0.5rem;
    }
    .introduction {
        padding-block-start: 1.75rem;
    }
}
</style>
