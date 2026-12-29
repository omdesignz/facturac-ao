<script setup lang="ts">
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/vue';
import {
    X,
    ArrowLeftRight,
    ArrowUpRight,
    Check,
    ChevronDown,
    Copy,
    FileCode2,
    FileText,
    RotateCcw,
    Terminal,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import {
    connection,
    demoCommand,
    demoSession,
    developerExamples,
    documentFilters,
    installCommand,
    readDocumentsCode,
    sdkVersion,
    tokenize,
} from '@/lib/developer-examples';
import type { DocumentFilter } from '@/lib/developer-examples';
import { formatMinor } from '@/lib/packages';

const props = defineProps<{
    supportEmail: string | null;
    integrationPackages: string[];
}>();

const enquiryUrl = computed(() =>
    props.supportEmail
        ? `mailto:${props.supportEmail}?subject=${encodeURIComponent('API e integrações — facturac.ao')}`
        : null,
);

const tabs = [
    ...developerExamples.map(({ id, label }) => ({ id, label })),
    { id: 'sandbox', label: 'Experimentar' },
];
const selected = ref('documents');
const tabButtons = ref<HTMLButtonElement[]>([]);
const expanded = ref(false);
const repeated = ref(false);
const filter = ref<DocumentFilter>('FT');
const kwanzas = ref(true);
const highlighted = ref<'filter' | 'amount'>('filter');
const sample = [
    { type: 'FT', number: 'LOJA/179', minor: 4500000 },
    { type: 'FR', number: 'LOJA/184', minor: 1500000 },
    { type: 'FT', number: 'LOJA/180', minor: 11400000 },
    { type: 'NC', number: 'LOJA/12', minor: 750000 },
    { type: 'FR', number: 'LOJA/185', minor: 1500000 },
] as const;
const documents = computed(() =>
    sample.filter((doc) => filter.value === 'all' || doc.type === filter.value),
);

const copyStatus = ref('');
const manualCopy = ref('');
const manualCode = ref<HTMLElement | null>(null);
function selectCode(): void {
    if (!manualCode.value) {
        return;
    }

    const selection = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(manualCode.value);
    selection?.removeAllRanges();
    selection?.addRange(range);
}
let copyTimer: ReturnType<typeof setTimeout> | undefined;
async function copyText(value: string, key: string): Promise<void> {
    stopDemo();
    clearTimeout(copyTimer);
    copyStatus.value = '';
    manualCopy.value = '';

    try {
        await navigator.clipboard.writeText(value);
        copyStatus.value = key;
        copyTimer = setTimeout(() => {
            copyStatus.value = '';
        }, 2000);
    } catch {
        manualCopy.value = value;
    }
}

// Only the read example animates. User input always takes precedence.
const workbench = ref<HTMLElement | null>(null);
const still = useMediaQuery('(prefers-reduced-motion: reduce)');
let observer: IntersectionObserver | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
const typed = ref<string | null>(null);
const filterLine = readDocumentsCode('FT')
    .split('\n')
    .find((line) => line.trimStart().startsWith('type:'))!;
const pointer = ref(false);

function stopDemo(): void {
    observer?.disconnect();
    clearTimeout(timer);
    typed.value = null;
}

function playDemo(): void {
    stopDemo();

    if (still.value || selected.value !== 'documents') {
        return;
    }

    pointer.value = true;
    filter.value = 'all';
    kwanzas.value = false;
    highlighted.value = 'filter';
    typeEdit(filterLine, 500, () => {
        filter.value = 'FT';
        timer = setTimeout(() => {
            highlighted.value = 'amount';
            typeEdit(' / 100,', 160, () => {
                kwanzas.value = true;
            });
        }, 800);
    });
}

function typeEdit(text: string, pause: number, finish: () => void): void {
    typed.value = '';
    const typeNext = () => {
        if (typed.value === null) {
            return;
        }

        if (typed.value.length === text.length) {
            typed.value = null;
            finish();

            return;
        }

        typed.value = text.slice(0, typed.value.length + 1);
        timer = setTimeout(typeNext, 62);
    };
    timer = setTimeout(typeNext, pause);
}

onMounted(() => {
    if (
        still.value ||
        !workbench.value ||
        !('IntersectionObserver' in window)
    ) {
        return;
    }

    observer = new IntersectionObserver(
        ([entry]) => {
            if (entry && entry.intersectionRatio >= 0.65) {
                playDemo();
            }
        },
        { threshold: 0.65 },
    );
    const preview = workbench.value.querySelector('.read');

    if (preview) {
        filter.value = 'all';
        kwanzas.value = false;
        observer.observe(preview);
    }
});
watch(still, stopDemo);
onUnmounted(() => {
    stopDemo();
    clearTimeout(copyTimer);
});

function changeFilter(next: DocumentFilter, event: MouseEvent): void {
    stopDemo();
    pointer.value = event.detail > 0;
    highlighted.value = 'filter';
    filter.value = next;
    copyStatus.value = '';
    manualCopy.value = '';
}
function toggleUnit(event: MouseEvent): void {
    stopDemo();
    pointer.value = event.detail > 0;
    highlighted.value = 'amount';
    kwanzas.value = !kwanzas.value;
    copyStatus.value = '';
    manualCopy.value = '';
}
function openTab(id: string): void {
    stopDemo();
    selected.value = id;
    repeated.value = false;
    expanded.value = false;
    copyStatus.value = '';
    manualCopy.value = '';
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const count = tabs.length;
    const offsets: Record<string, number> = {
        ArrowRight: (index + 1) % count,
        ArrowLeft: (index + count - 1) % count,
        Home: 0,
        End: count - 1,
    };
    const next = offsets[event.key];

    if (typeof next !== 'number') {
        return;
    }

    event.preventDefault();
    openTab(tabs[next]!.id);
    tabButtons.value[next]?.focus();
}

const examples = computed(() =>
    developerExamples.map((example) => {
        const reading = example.id === 'documents';
        const code = reading
            ? readDocumentsCode(filter.value, kwanzas.value)
            : example.code;
        const rows = code.slice(connection.length + 2).split('\n');

        let active = -1;

        if (reading) {
            const filterRow =
                rows.findIndex((line) => line.includes('per_page:')) + 1;

            active =
                highlighted.value === 'filter'
                    ? filterRow
                    : rows.findIndex((line) =>
                          line.includes('doc.gross_total_minor'),
                      );

            if (typed.value !== null) {
                rows[active] =
                    highlighted.value === 'filter'
                        ? typed.value
                        : rows[active]!.slice(0, -1) + typed.value;
            }
        }

        if (repeated.value && !reading && selected.value === example.id) {
            active = rows.findIndex((line) => line.includes('idempotencyKey:'));
        }

        return {
            ...example,
            code,
            active,
            lines: rows.map((line) => tokenize(line)),
        };
    }),
);
const configuration = connection.split('\n').map((line) => tokenize(line));
</script>
<template>
    <section
        id="integracoes"
        aria-labelledby="integracoes-heading"
        class="developer"
    >
        <p class="eyeline">API e SDK</p>
        <div class="intro">
            <div>
                <h2 id="integracoes-heading">
                    O seu software, ligado ao facturac.ao
                </h2>
                <p>
                    Ligue o seu ERP, CRM ou sistema de contabilidade à API com
                    JavaScript ou TypeScript.
                </p>
            </div>
            <div class="links">
                <a
                    class="focus-ring"
                    href="https://github.com/omdesignz/facturac-sdk#try-an-integration-in-five-minutes"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    Guia de integração
                    <ArrowUpRight :size="16" aria-hidden="true" />
                </a>
                <a
                    class="focus-ring"
                    href="https://www.npmjs.com/package/@vapsolucoes.ao/facturac"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    SDK {{ sdkVersion }} no npm
                    <ArrowUpRight :size="16" aria-hidden="true" />
                </a>
            </div>
        </div>

        <div
            ref="workbench"
            class="workbench"
            @pointerdown="$event.pointerType === 'mouse' && stopDemo()"
            @focusin="stopDemo"
            @keydown="pointer = false"
        >
            <div
                role="tablist"
                aria-label="Exemplos de integração"
                class="tabs"
            >
                <button
                    v-for="(tab, index) in tabs"
                    :id="'sdk-tab-' + tab.id"
                    ref="tabButtons"
                    :key="tab.id"
                    class="focus-ring"
                    type="button"
                    role="tab"
                    :aria-selected="selected === tab.id"
                    :aria-controls="'sdk-panel-' + tab.id"
                    :tabindex="selected === tab.id ? 0 : -1"
                    @click="openTab(tab.id)"
                    @keydown="onTabKeydown($event, index)"
                >
                    {{ tab.label }}
                </button>
            </div>

            <div
                v-for="example in examples"
                v-show="selected === example.id"
                :id="'sdk-panel-' + example.id"
                :key="example.id"
                role="tabpanel"
                :aria-labelledby="'sdk-tab-' + example.id"
                class="panel"
            >
                <div class="editor">
                    <div class="editor-head">
                        <span
                            ><FileCode2 :size="16" aria-hidden="true" />{{
                                example.file
                            }}</span
                        >
                        <button
                            class="focus-ring-inverted"
                            type="button"
                            :aria-expanded="expanded"
                            :aria-controls="'sdk-settings-' + example.id"
                            @click="expanded = !expanded"
                        >
                            Ligação
                            <ChevronDown :size="14" aria-hidden="true" />
                        </button>
                        <button
                            class="focus-ring-inverted"
                            type="button"
                            aria-label="Copiar código"
                            title="Copiar código com a ligação ao servidor"
                            @click="copyText(example.code, example.id)"
                        >
                            <component
                                :is="copyStatus === example.id ? Check : Copy"
                                aria-hidden="true"
                                :size="16"
                            />
                            <span>{{
                                copyStatus === example.id ? 'Copiado' : 'Copiar'
                            }}</span>
                        </button>
                    </div>
                    <div
                        tabindex="0"
                        role="region"
                        :aria-label="'Código do exemplo de ' + example.label"
                        class="source focus-ring-inverted"
                    >
                        <pre
                            v-show="expanded"
                            :id="'sdk-settings-' + example.id"
                            class="config"
                        ><code><span v-for="(line,n) in configuration" :key="n" class="line"><span v-for="(token,t) in line" :key="t" :class="token.kind">{{ token.text }}</span></span></code></pre>
                        <pre><code><span v-for="(line,n) in example.lines" :key="n" class="line" :class="{highlight: n===example.active && line.length, writing:n===example.active && typed!==null}"><span v-for="(token,t) in line" :key="t" :class="token.kind">{{ token.text }}</span></span></code></pre>
                    </div>
                    <p class="editor-foot">
                        Permissão <code>{{ example.scope }}</code
                        ><span>TypeScript</span>
                    </p>
                </div>

                <div class="result" :class="{ pointer }">
                    <div v-if="example.id === 'documents'" class="read">
                        <div class="result-top">
                            <h3>Documentos</h3>
                            <button
                                type="button"
                                class="replay focus-ring"
                                aria-label="Repetir animação do filtro"
                                title="Repetir animação do filtro"
                                @click="playDemo"
                            >
                                <RotateCcw :size="15" aria-hidden="true" />
                            </button>
                        </div>
                        <div
                            class="filters"
                            role="group"
                            aria-label="Filtrar o exemplo por tipo de documento"
                        >
                            <button
                                v-for="option in documentFilters"
                                :key="option.type"
                                class="focus-ring"
                                type="button"
                                :aria-pressed="filter === option.type"
                                :title="option.label"
                                @click="changeFilter(option.type, $event)"
                            >
                                {{
                                    option.type === 'all'
                                        ? option.label
                                        : option.type
                                }}<span
                                    v-if="option.type !== 'all'"
                                    class="sr-only"
                                >
                                    {{ option.label }}</span
                                >
                            </button>
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th scope="col">Documento</th>
                                        <th scope="col">
                                            <button
                                                type="button"
                                                class="unit focus-ring"
                                                :title="
                                                    kwanzas
                                                        ? 'Mostrar cêntimos'
                                                        : 'Mostrar kwanzas'
                                                "
                                                @click="toggleUnit"
                                            >
                                                {{
                                                    kwanzas
                                                        ? 'Total (AOA)'
                                                        : 'Total (cêntimos)'
                                                }}
                                                <ArrowLeftRight
                                                    :size="13"
                                                    aria-hidden="true"
                                                />
                                            </button>
                                        </th>
                                    </tr>
                                </thead>
                                <TransitionGroup
                                    tag="tbody"
                                    name="document-row"
                                    :css="pointer && !still"
                                >
                                    <tr
                                        v-for="doc in documents"
                                        :key="doc.number"
                                    >
                                        <td>
                                            <span
                                                ><FileText
                                                    :size="15"
                                                    :stroke-width="1.7"
                                                    aria-hidden="true"
                                                />{{ doc.type }}
                                                {{ doc.number }}</span
                                            >
                                        </td>
                                        <td>
                                            <span
                                                :key="String(kwanzas)"
                                                class="amount"
                                                >{{
                                                    kwanzas
                                                        ? formatMinor(doc.minor)
                                                        : doc.minor.toLocaleString(
                                                              'pt-PT',
                                                          )
                                                }}</span
                                            >
                                        </td>
                                    </tr>
                                </TransitionGroup>
                            </table>
                        </div>
                        <div class="count">
                            <p aria-live="polite" aria-atomic="true">
                                {{ documents.length }} de
                                {{ sample.length }} documentos<span
                                    class="sr-only"
                                    >,
                                    {{
                                        documentFilters.find(
                                            (option) => option.type === filter,
                                        )?.label
                                    }}, totais em
                                    {{ kwanzas ? 'kwanzas' : 'cêntimos' }}</span
                                >
                            </p>
                            <p>Dados fictícios</p>
                        </div>
                    </div>
                    <div v-else class="retry">
                        <p class="muted">Simulação local com dados fictícios</p>
                        <h3>
                            {{
                                example.id === 'issue'
                                    ? 'Factura do catálogo'
                                    : 'Cliente no CRM'
                            }}
                        </h3>
                        <dl>
                            <div>
                                <dt>Cliente</dt>
                                <dd>Mercearia Kilamba</dd>
                            </div>
                            <div v-if="example.id === 'issue'">
                                <dt>Quantidade</dt>
                                <dd>2 unidades</dd>
                            </div>
                            <div v-else>
                                <dt>País</dt>
                                <dd>Angola</dd>
                            </div>
                            <div>
                                <dt>Chave</dt>
                                <dd>
                                    <code>{{
                                        example.id === 'issue'
                                            ? 'pedido-loja-179'
                                            : 'crm-customer-123'
                                    }}</code>
                                </dd>
                            </div>
                        </dl>
                        <p role="status" class="outcome">
                            <Check :size="17" aria-hidden="true" />
                            {{ repeated ? '2 pedidos' : '1 pedido' }},
                            {{
                                example.id === 'issue'
                                    ? '1 factura'
                                    : '1 cliente'
                            }}
                        </p>
                        <button
                            class="retry-button focus-ring"
                            type="button"
                            @click="repeated = !repeated"
                        >
                            <RotateCcw :size="15" aria-hidden="true" />
                            {{
                                repeated
                                    ? 'Recomeçar exemplo'
                                    : 'Simular pedido repetido'
                            }}
                        </button>
                    </div>
                </div>

                <div class="caption">
                    <p>
                        <strong>{{ example.description }}</strong>
                        {{ example.note }}
                    </p>
                </div>
            </div>

            <div
                v-show="selected === 'sandbox'"
                id="sdk-panel-sandbox"
                class="panel sandbox"
                role="tabpanel"
                aria-labelledby="sdk-tab-sandbox"
            >
                <div class="editor">
                    <div class="editor-head">
                        <span
                            ><Terminal
                                :size="16"
                                aria-hidden="true"
                            />Terminal</span
                        >
                        <button
                            type="button"
                            class="focus-ring-inverted"
                            aria-label="Copiar comandos"
                            @click="copyText(demoCommand, 'sandbox')"
                        >
                            <component
                                :is="copyStatus === 'sandbox' ? Check : Copy"
                                :size="16"
                                aria-hidden="true"
                            />
                            <span>{{
                                copyStatus === 'sandbox' ? 'Copiado' : 'Copiar'
                            }}</span>
                        </button>
                    </div>
                    <pre
                        class="source focus-ring-inverted"
                        tabindex="0"
                        aria-label="Sessão de terminal da demonstração local"
                    ><code><span v-for="(line,index) in demoSession" :key="index" :class="line.kind"><span v-if="line.kind==='command'" aria-hidden="true">$ </span>{{line.text}}</span></code></pre>
                </div>
                <div class="result">
                    <p class="muted">Node.js 20 ou superior</p>
                    <h3>Sandbox local</h3>
                    <p>
                        Experimente a emissão e a exportação de um CSV com dados
                        fictícios. Só precisa do seu computador.
                    </p>
                    <p>
                        Os comandos simulam facturas, facturas-recibo e notas de
                        crédito. A demonstração não emite documentos reais nem
                        contacta a AGT.
                    </p>
                    <p>
                        Use um nome de ficheiro novo para evitar substituir
                        dados.
                    </p>
                </div>
                <div class="caption">
                    <p>
                        O exemplo testa repetições e conflitos de idempotência.
                        Não simula autenticação, limites de pedidos, cálculo
                        fiscal ou assinatura. Os dados são repostos em cada
                        execução.
                    </p>
                </div>
            </div>
        </div>
        <div class="access">
            <div>
                <h3>Instalar o SDK</h3>
                <div class="install">
                    <code>{{ installCommand }}</code>
                    <button
                        class="focus-ring"
                        type="button"
                        aria-label="Copiar o comando de instalação"
                        @click="copyText(installCommand, 'install')"
                    >
                        <component
                            :is="copyStatus === 'install' ? Check : Copy"
                            :size="16"
                            aria-hidden="true"
                        />
                    </button>
                </div>
            </div>
            <div>
                <h3>Ligar a empresa</h3>
                <p>
                    Crie a chave em
                    <strong>Definições → Integrações e API</strong> e guarde-a
                    apenas no servidor.
                    <template v-if="integrationPackages.length">
                        Acesso à API incluído:
                        <strong
                            v-for="(name, index) in integrationPackages"
                            :key="name"
                            >{{ name
                            }}{{
                                index < integrationPackages.length - 1
                                    ? ', '
                                    : ''
                            }}</strong
                        >.
                    </template>
                    <template v-else
                        >O acesso à API requer um pacote com integrações
                        externas.</template
                    >
                </p>
            </div>
        </div>
        <p class="fine">
            A emissão real requer activação no servidor e configuração fiscal
            válida. A resposta de emissão não confirma a aceitação pela AGT.
            Pagamentos autónomos, cancelamentos e webhooks ficam de fora.
            <template v-if="enquiryUrl">
                <a :href="enquiryUrl" class="focus-ring">Fale connosco</a> e
                confirme a activação antes de ligar dados reais.
            </template>
        </p>

        <p role="status" class="sr-only">{{ copyStatus ? 'Copiado.' : '' }}</p>
        <Dialog
            :open="!!manualCopy"
            :initial-focus="manualCode"
            class="fixed inset-0 z-[90]"
            @close="manualCopy = ''"
        >
            <div class="fixed inset-0 dialog-scrim" aria-hidden="true" />
            <div
                class="fixed inset-0 grid place-items-center overflow-y-auto p-4"
            >
                <DialogPanel class="manual dialog-panel">
                    <div>
                        <DialogTitle>Copiar manualmente</DialogTitle>
                        <button
                            type="button"
                            class="focus-ring"
                            aria-label="Fechar"
                            @click="manualCopy = ''"
                        >
                            <X :size="18" aria-hidden="true" />
                        </button>
                    </div>
                    <p>
                        A cópia automática está indisponível. Use a opção de
                        copiar do seu dispositivo.
                    </p>
                    <pre
                        ref="manualCode"
                        class="focus-ring"
                        tabindex="0"
                        @focus="selectCode"
                    ><code>{{manualCopy}}</code></pre>
                </DialogPanel>
            </div>
        </Dialog>
    </section>
</template>
<style scoped>
.eyeline {
    font-size: 0.875rem;
    color: var(--muted);
    font-weight: 500;
    margin-block-end: 1.125rem;
}
.intro,
.links,
.tabs,
.editor-head,
.editor-foot,
.result-top,
.count,
.install,
.caption {
    display: flex;
    align-items: center;
}
.intro {
    justify-content: space-between;
    align-items: flex-end;
    column-gap: 2rem;
    row-gap: 0.5rem;
    flex-wrap: wrap;
}
.intro p {
    margin-block-start: 1rem;
    font-size: 1.0625rem;
    line-height: 1.6;
    color: var(--paragraph);
    max-inline-size: 60ch;
    text-wrap: pretty;
}
.links {
    gap: 0.25rem 1.5rem;
    flex-wrap: wrap;
}
.links a,
.developer button,
.editor-head > span,
.result td span,
.outcome {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    line-height: 1.35;
}
.developer strong,
.developer a {
    color: var(--ui-ink);
    font-weight: 550;
}
.links a {
    min-block-size: 2.75rem;
    font-size: 0.9375rem;
}
.developer button {
    min-block-size: 2.5rem;
    justify-content: center;
    font-weight: 500;
    letter-spacing: -0.01em;
}
.workbench {
    margin-block-start: 2rem;
}
.tabs {
    gap: clamp(1.5rem, 3.8vw, 4rem);
    border-block-end: 1px solid var(--line);
}
.tabs button {
    min-block-size: 3.625rem;
    color: var(--muted);
    border-block-end: 2px solid transparent;
    margin-block-end: -1px;
    font-size: 0.9375rem;
}
.tabs button[aria-selected='true'] {
    border-color: currentColor;
    color: var(--ui-ink);
}
.panel {
    display: grid;
    grid-template-columns: minmax(0, 1.42fr) minmax(0, 1fr);
    margin-block-start: 1.5rem;
    align-items: stretch;
}
.editor {
    display: flex;
    flex-direction: column;
    min-inline-size: 0;
    border-radius: 0.875rem 0 0 0.875rem;
    color: #e7edf7;
    background: #131821;
    --separator: rgb(230 241 255/0.115);
    --dim: #a4aebe;
}
.editor-head {
    min-block-size: 3.5rem;
    padding: 0.375rem 1.25rem;
    gap: 1.25rem;
    border-block-end: 1px solid var(--separator);
    font-size: 0.8125rem;
}
.editor-head > span {
    font-family: var(--font-mono);
    gap: 0.625rem;
    margin-inline-end: auto;
}
.editor-head svg {
    color: var(--dim);
}
.editor-head button {
    font-size: 0.8125rem;
    color: #d4dbe8;
}
.editor-head [aria-expanded='true'] svg {
    transform: rotate(180deg);
}
.editor-foot {
    margin-block-start: auto;
    border-block-start: 1px solid var(--separator);
    padding: 0.875rem 1.5rem;
    font-size: 0.75rem;
    gap: 0.5rem;
    color: var(--dim);
}
.editor-foot code {
    color: #ebf0fb;
}
.editor-foot > span {
    margin-inline-start: auto;
}
.source {
    padding-block: 1.375rem;
    min-block-size: 0;
    font: 400 0.875rem/1.82 var(--font-mono);
    font-variant-ligatures: none;
    letter-spacing: -0.02em;
    counter-reset: source-line;
    overflow: auto;
    max-block-size: 29rem;
    scrollbar-color: #475265 transparent;
}
.source pre,
.source code {
    font: inherit;
}
.source[tabindex]:focus-visible {
    outline-offset: -3px;
}
.source pre {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.source .config {
    margin-block-end: 1lh;
}
.line {
    position: relative;
    display: block;
    padding-inline: 3.875rem 1.125rem;
    min-block-size: 1lh;
    counter-increment: source-line;
}
.line::before {
    content: counter(source-line);
    position: absolute;
    inset-inline-start: 1.125rem;
    text-align: end;
    inline-size: 1.25rem;
    text-indent: 0;
    color: #8b96a8;
    user-select: none;
    font-size: 0.8125rem;
}
.line.highlight {
    background-color: rgb(255 179 36/0.095);
    box-shadow: inset 2px 0 #f4ae29;
}
.line.highlight::before {
    color: #f7b739;
}
.line.writing::after {
    content: '';
    display: inline-block;
    height: 1.16em;
    width: 2px;
    vertical-align: -0.18em;
    background: #ffc75a;
}
.keyword {
    color: #d8b7ff;
}
.string {
    color: #a1e6cf;
}
.number {
    color: #ffc775;
}
.property {
    color: #9ed7ff;
}
.comment {
    color: #a4aebe;
}
.sandbox .source {
    padding-inline: 1.5rem;
    font-size: 0.8125rem;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    line-height: 1.7;
}
.sandbox .source code > span {
    display: block;
    min-block-size: 1lh;
}
.sandbox .command > span {
    color: #ffc775;
    user-select: none;
}
.sandbox .output {
    color: #b4bac6;
}
.result {
    display: flex;
    flex-direction: column;
    justify-content: center;
    padding: clamp(1.5rem, 3vw, 2.875rem);
    border: 1px solid var(--line);
    border-inline-start: none;
    border-radius: 0 0.875rem 0.875rem 0;
    min-inline-size: 0;
}
.read {
    display: flex;
    flex-direction: column;
    flex: 1;
}
.result-top,
.count {
    justify-content: space-between;
}
.result h3 {
    font-size: clamp(1.125rem, 1.6vw, 1.4375rem);
    font-weight: 580;
    letter-spacing: -0.035em;
}
.result .replay {
    min-inline-size: 2.75rem;
    margin: -0.375rem -0.75rem;
    color: var(--paragraph);
    border-radius: 0.5rem;
}
.filters {
    display: flex;
    gap: 0.25rem;
    margin-block: 1.25rem 1.5rem;
}
.filters button {
    font-size: 0.8125rem;
    padding-inline: 1rem;
    color: var(--paragraph);
    border-radius: 0.45rem;
    border: 1px solid transparent;
    min-inline-size: 2.75rem;
    min-block-size: 2.125rem;
}
.filters button[aria-pressed='true'] {
    color: var(--ui-ink);
    background: var(--ui-head);
    border-color: var(--line);
}
.table-wrap {
    min-block-size: 15.875rem;
}
.result table {
    text-align: start;
    font-variant-numeric: tabular-nums;
    inline-size: 100%;
}
.result th {
    font-size: 0.75rem;
    font-weight: 500;
    color: var(--muted);
    text-align: start;
    padding-block-end: 0.5rem;
}
.result .unit {
    font-size: inherit;
    gap: 0.375rem;
    min-block-size: 2.5rem;
    margin-block: -0.5rem;
}
.result .unit:hover {
    color: var(--ui-ink);
}
.result tr > :last-child {
    text-align: end;
}
.result td {
    border-block-start: 1px solid var(--line);
    font-size: 0.875rem;
    font-weight: 500;
    block-size: 2.6875rem;
}
.result td span {
    vertical-align: middle;
    gap: 0.625rem;
}
.result td svg {
    color: var(--muted);
}
.count {
    gap: 0.5rem;
    flex-wrap: wrap;
    margin-block-start: auto;
    padding-block-start: 1rem;
    border-block-start: 1px solid var(--line);
    color: var(--muted);
    font-size: 0.8125rem;
}
.result .muted {
    font-size: 0.8125rem;
    color: var(--muted);
    margin-block-end: 0.5rem;
}
.retry dl {
    margin-block: 1.5rem;
}
.retry dl div {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    justify-content: space-between;
    padding-block: 0.75rem;
    border-block-start: 1px solid var(--line);
    font-size: 0.875rem;
}
.retry dt {
    color: var(--muted);
}
.retry dd {
    font-weight: 500;
}
.retry code {
    font-size: 0.8125rem;
}
.outcome {
    display: flex;
    color: var(--ui-positive);
    font-weight: 550;
    font-size: 0.9375rem;
}
.retry .retry-button {
    margin-block-start: 1.25rem;
    border-radius: 0.5rem;
    background-color: var(--ui-ink);
    color: var(--surface-page);
    padding: 0.625rem 0.875rem;
    font-size: 0.875rem;
}
.sandbox .result p:not(.muted) {
    color: var(--paragraph);
    font-size: 0.9375rem;
    line-height: 1.6;
    margin-block-start: 1rem;
}
.caption {
    grid-column: 1/-1;
    margin-block-start: 1.125rem;
    color: var(--muted);
    font-size: 0.875rem;
    line-height: 1.65;
    text-wrap: pretty;
}
.access {
    margin-block-start: 2.25rem;
    display: grid;
    grid-template-columns: minmax(0, 0.84fr) minmax(0, 1.16fr);
    gap: clamp(1.5rem, 5vw, 4.5rem);
}
.access h3 {
    font-size: 1rem;
    font-weight: 580;
    letter-spacing: -0.02em;
    margin-block-end: 0.75rem;
}
.install {
    justify-content: space-between;
    gap: 0.5rem;
    border: 1px solid var(--line);
    padding: 0.125rem 0.125rem 0.125rem 0.875rem;
    border-radius: 0.5rem;
}
.install code {
    font-size: 0.8125rem;
    letter-spacing: -0.02em;
    overflow-wrap: anywhere;
}
.install button {
    border-radius: 0.375rem;
    min-inline-size: 2.75rem;
    color: var(--paragraph);
}
.access p {
    font-size: 0.9375rem;
    line-height: 1.65;
    color: var(--paragraph);
}
.fine {
    color: var(--muted);
    margin-block-start: 1.25rem;
    font-size: 0.8125rem;
    line-height: 1.65;
}
.fine a {
    text-decoration: underline;
    text-underline-offset: 0.2em;
}
.manual {
    max-inline-size: min(100%, 42rem);
    min-inline-size: 0;
    padding: 1.25rem;
    color: var(--ui-ink);
    background: var(--surface-page);
    border-radius: 0.875rem;
}
.manual > div {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-weight: 600;
}
.manual p {
    color: var(--ui-ink-2);
    font-size: 0.875rem;
}
.manual button {
    display: grid;
    place-items: center;
    min-block-size: 2.75rem;
    min-inline-size: 2.75rem;
}
.manual pre {
    margin-block-start: 1rem;
    padding: 1rem;
    border: 1px solid var(--ui-line);
    font-size: 0.8125rem;
    min-inline-size: 0;
    overflow: auto;
    user-select: all;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    max-block-size: 55dvh;
}
@media (hover: hover) {
    .links a:hover {
        text-decoration: underline;
        text-underline-offset: 0.2em;
    }
    .tabs button:hover {
        color: var(--ui-ink);
    }
    .editor-head button:hover {
        color: white;
        text-decoration: underline;
        text-underline-offset: 0.25em;
    }
    .replay:hover,
    .install button:hover,
    .filters button:hover {
        background: var(--ui-head);
    }
}
@media (pointer: coarse) {
    .developer button {
        min-block-size: 2.75rem;
    }
}
@media (prefers-reduced-motion: reduce) {
    .result .replay {
        display: none;
    }
}
@media (prefers-reduced-motion: no-preference) {
    .document-row-move {
        transition: transform 270ms cubic-bezier(0.16, 1, 0.3, 1);
    }
    .pointer .amount,
    .document-row-enter-active {
        transition:
            opacity 210ms cubic-bezier(0.16, 1, 0.3, 1),
            transform 260ms cubic-bezier(0.16, 1, 0.3, 1);
    }
    .document-row-enter-from {
        opacity: 0.2;
        transform: translateY(4px);
    }
    @starting-style {
        .pointer .amount {
            opacity: 0.2;
            transform: translateY(4px);
        }
    }
}
@media (width < 78rem) {
    .source .line {
        text-indent: -2ch;
        padding-inline-start: calc(3rem + 2ch);
    }
}
@media (width < 64rem) {
    .intro p {
        font-size: 1rem;
    }
    .workbench {
        margin-block-start: 1rem;
    }
    .result {
        padding: 1.25rem;
    }
    .source {
        font-size: 0.8125rem;
    }
    .filters button {
        padding-inline: 0.6875rem;
    }
    .result td {
        font-size: 0.8125rem;
    }
    .count {
        font-size: 0.75rem;
    }
    .editor-head {
        padding-inline: 1rem;
        gap: 0.75rem;
    }
    .line {
        padding-inline: 3rem 1rem;
    }
    .line::before {
        inset-inline-start: 0.625rem;
    }
}
@media (width < 53rem) {
    .panel,
    .access {
        grid-template-columns: minmax(0, 1fr);
    }
    .editor {
        border-radius: 0.75rem 0.75rem 0 0;
    }
    .result {
        border: 1px solid var(--line);
        border-block-start: none;
        border-radius: 0 0 0.75rem 0.75rem;
    }
    .table-wrap {
        min-block-size: 13.75rem;
    }
    .result td {
        block-size: 2.25rem;
    }
    .result .count {
        margin-block-start: 1rem;
    }
    .source {
        font-size: 0.8125rem;
        line-height: 1.7;
    }
    .tabs {
        justify-content: space-between;
        gap: 0.5rem;
    }
    .links a {
        font-size: 0.875rem;
    }
}
@media (width < 42rem) {
    .tabs {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0;
        border: 0;
    }
    .tabs button {
        font-size: 0.8125rem;
        min-block-size: 2.875rem;
        border-block-end: 1px solid var(--line);
        margin: 0;
    }
    .tabs button[aria-selected='true'] {
        box-shadow: inset 0 -1px;
    }
    .panel {
        margin-block-start: 1.25rem;
    }
    .source {
        font-size: clamp(0.75rem, 3.2vw, 0.8125rem);
        padding-block: 1rem;
    }
    .editor-head {
        padding-inline: 0.875rem;
        gap: 0.5rem;
        min-block-size: 3rem;
        padding-block: 0.125rem;
    }
    .editor-head > span {
        font-size: 0.75rem;
        gap: 0.375rem;
    }
    .editor-head button {
        font-size: 0.75rem;
        gap: 0.25rem;
    }
    .editor-head button:last-child {
        min-inline-size: 2.75rem;
        margin-inline-end: -0.625rem;
    }
    .editor-head button span {
        display: none;
    }
    .editor-foot {
        padding: 0.75rem 0.875rem;
        font-size: 0.6875rem;
    }
    .source .line {
        padding-inline: calc(2rem + 2ch) 0.75rem;
    }
    .line::before {
        inset-inline-start: 0;
        font-size: 0.6875rem;
    }
    .filters {
        margin-block: 0.75rem 1rem;
    }
    .filters button {
        min-block-size: 2.75rem;
    }
    .fine,
    .caption {
        font-size: 0.8125rem;
    }
    .access p {
        font-size: 0.875rem;
    }
}
@media (width < 24rem) {
    .result {
        padding: 1rem;
    }
    .links {
        column-gap: 0.875rem;
    }
    .editor-head > span svg,
    .editor-foot > span,
    .result td svg {
        display: none;
    }
    .install code {
        font-size: 0.75rem;
    }
    .filters {
        gap: 0.125rem;
    }
    .filters button {
        padding-inline: 0.625rem;
    }
}
</style>
