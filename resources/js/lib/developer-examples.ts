export const connection = `import { Facturac } from '@vapsolucoes.ao/facturac';

const facturac = new Facturac({
  baseUrl: 'https://facturac.ao',
  token: process.env.FACTURAC_TOKEN!,
  workspacePublicId: process.env.FACTURAC_WORKSPACE_ID!,
  entityPublicId: process.env.FACTURAC_ENTITY_ID!,
  environment: 'production',
});`;

export const documentFilters = [
    { type: 'all', label: 'Todos' },
    { type: 'FT', label: 'Facturas' },
    { type: 'FR', label: 'Facturas-recibo' },
    { type: 'NC', label: 'Notas de crédito' },
] as const;

export type DocumentFilter = (typeof documentFilters)[number]['type'];

/** Use the same filter in the printed snippet and the full clipboard example. */
export function readDocumentsCode(
    type: DocumentFilter,
    kwanzas = true,
): string {
    return `${connection}

const docs = facturac.documents.iterate({
  per_page: 25,
  ${type === 'all' ? '// Todos os tipos' : `type: '${type}',`}
});

for await (const doc of docs) {
  console.log(
    doc.document_no, doc.currency_code,
    doc.gross_total_minor${kwanzas ? ' / 100' : ''},
  );
}`;
}

export interface DeveloperExample {
    id: 'documents' | 'customers' | 'issue';
    label: string;
    file: string;
    scope: string;
    description: string;
    code: string;
    note: string;
}

export const developerExamples: readonly DeveloperExample[] = [
    {
        id: 'documents',
        label: 'Ler documentos',
        file: 'reconciliar.ts',
        scope: 'documents:read',
        description:
            'Escolha o tipo de documento ou alterne entre kwanzas e cêntimos na coluna do total.',
        code: readDocumentsCode('FT'),
        note: 'O SDK percorre as páginas e devolve os valores em cêntimos. Confirme o estado antes de contabilizar um documento.',
    },
    {
        id: 'issue',
        label: 'Emitir factura',
        file: 'emitir.ts',
        scope: 'documents:issue',
        description:
            'Confirme o total e guarde a chave da operação. Veja o que acontece se repetir o mesmo pedido.',
        code: `${connection}

const result = await facturac.documents.issue(
  {
    document_type: 'FT',
    customer_public_id: process.env.FACTURAC_CUSTOMER_ID!,
    lines: [{
      catalogue_item_public_id: process.env.FACTURAC_ITEM_ID!,
      quantity: '2',
    }],
    expected_total_minor: process.env.FACTURAC_EXPECTED_TOTAL_MINOR!,
  },
  { idempotencyKey: process.env.FACTURAC_OPERATION_KEY! },
);
console.log(result.data.public_id, result.meta.operation_id);`,
        note: 'Para emitir uma factura, factura-recibo ou nota de crédito, precisa de uma série válida. Guarde os dados e a chave antes do primeiro pedido. Só repita o pedido sem alterações.',
    },
    {
        id: 'customers',
        label: 'Criar um cliente',
        file: 'crm.ts',
        scope: 'customers:create',
        description:
            'Crie o cliente a partir do seu CRM. Repita o pedido com a mesma chave e os mesmos dados para evitar duplicados.',
        code: `${connection}

const customer = await facturac.customers.create(
  {
    name: process.env.CUSTOMER_NAME!,
    tax_identification_number: process.env.CUSTOMER_NIF!,
    country_code: 'AO',
  },
  { idempotencyKey: 'crm-customer-123' },
);
console.log(customer.data);`,
        note: 'Use uma chave de idempotência diferente por operação e guarde-a junto dos dados no seu CRM. O SDK não repete pedidos sozinho.',
    },
];

export const sdkVersion = '0.3.0';
export const issuanceDemoCommand = `npm exec --yes --package=@vapsolucoes.ao/facturac@${sdkVersion} -- facturac-issue-demo --demo`;
export const exportDemoCommand = `npm exec --yes --package=@vapsolucoes.ao/facturac@${sdkVersion} -- facturac-export --demo ./facturac-demo.csv`;
export const demoCommand = `${issuanceDemoCommand}\n${exportDemoCommand}`;
export const installCommand = `npm install @vapsolucoes.ao/facturac@${sdkVersion}`;

/** Output from the published SDK's offline issuance and CSV export demos. */
export const demoSession = [
    { kind: 'command', text: issuanceDemoCommand },
    {
        kind: 'output',
        text: 'DEMO — synthetic data only. Issued FT, FR, NC. Replay and conflict checks passed. No real documents or AGT submissions.',
    },
    { kind: 'blank', text: '' },
    { kind: 'command', text: exportDemoCommand },
    { kind: 'output', text: 'DEMO — synthetic data. Exported 2 documents.' },
    { kind: 'blank', text: '' },
    { kind: 'command', text: 'cut -d, -f2,7,8 facturac-demo.csv' },
    { kind: 'output', text: 'document_no,gross_total_minor,issue_status' },
    { kind: 'output', text: '"FT DEMO/3",150000,"issued"' },
    { kind: 'output', text: '"",50000,"draft"' },
] as const;

export type CodeToken = {
    kind: 'keyword' | 'string' | 'plain' | 'property' | 'number' | 'comment';
    text: string;
};

const KEYWORDS = new Set([
    'import',
    'from',
    'const',
    'new',
    'for',
    'await',
    'of',
]);

/** Runs of the same kind become one token, so plain code stays plain text. */
function push(
    tokens: CodeToken[],
    kind: CodeToken['kind'],
    text: string,
): void {
    const previous = tokens.at(-1);

    if (previous?.kind === kind) {
        previous.text += text;
    } else {
        tokens.push({ kind, text });
    }
}

/**
 * Keep the printed code identical to the copyable source without loading a full highlighter.
 */
export function tokenize(source: string): CodeToken[] {
    const tokens: CodeToken[] = [];
    const pattern = /('[^']*'|`[^`]*`|\/\/[^\n]*|[A-Za-z_$][\w$]*|\d+)/g;
    let last = 0;

    for (const match of source.matchAll(pattern)) {
        const text = match[0];
        const at = match.index ?? 0;

        if (at > last) {
            push(tokens, 'plain', source.slice(last, at));
        }

        push(
            tokens,
            text.startsWith("'") || text.startsWith('`')
                ? 'string'
                : text.startsWith('//')
                  ? 'comment'
                  : KEYWORDS.has(text)
                    ? 'keyword'
                    : /^\d+$/.test(text)
                      ? 'number'
                      : source[at + text.length] === ':'
                        ? 'property'
                        : 'plain',
            text,
        );
        last = at + text.length;
    }

    if (last < source.length) {
        push(tokens, 'plain', source.slice(last));
    }

    return tokens;
}
