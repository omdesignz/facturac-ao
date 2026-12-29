import { purchaseReference } from '@/lib/purchases';

export type Direction = 'EMITIDAS' | 'RECEBIDAS';
export type Scope = Direction | 'BOTH';
export interface ReviewedExpense {
    linesSaved?: boolean;
    id: string;
    created: boolean;
    supplier?: {
        id: string;
        name: string | null;
        created: boolean;
        recentCategory: string | null;
    };
}

export type ExpenseState =
    | {
          state: 'ready';
          token: string;
          expiresAt?: number;
          newSupplier: boolean;
          supplierLabel: string | null;
          recentCategory?: string | null;
      }
    | {
          state: 'imported';
          id: string;
          linesSaved?: boolean;
          supplierLabel?: string | null;
      }
    | { state: 'unavailable'; reason: string; supplierLabel?: string | null }
    | {
          state: 'conflict';
          id: string;
          reason: string;
          supplierLabel?: string | null;
      };

export interface HistoryState {
    revision: number;
    checked: string | null;
    changes: string[];
    token?: string;
}
export interface DetailLine {
    description: string | null;
    code: string | null;
    quantity: string | null;
    unit: string | null;
    price: string | null;
    net: number | null;
    reference: string | null;
    taxes: {
        type: string | null;
        code: string | null;
        rate: string | null;
        exemption: string | null;
        amount: number | null;
    }[];
}
export interface DetailResult {
    direction: Direction;
    row: DocumentRow;
}
export interface DocumentRow {
    listingToken?: string;
    history?: HistoryState;
    corrects?: string;
    buyer?: string | null;
    buyerName?: string | null;
    validation?: 'V' | 'P' | null;
    lines?: DetailLine[];
    expense?: ExpenseState;
    itemSuggestions?: { token: string; count: number };
    /** Canonical number from the approved purchase review. Never trusted on submit. */
    expenseKey?: string;
    number: string;
    date: string;
    supplier: string;
    supplierName?: string;
    type: string;
    currency: string;
    gross: number | null;
    net?: number | null;
    tax?: number | null;
    status?: string | null;
    summary?: boolean;
    payments?: string[];
    references?: string[];
    acceptance?: 'N' | 'V' | 'R' | null;
}
interface PageData {
    rows: DocumentRow[];
    total: number;
    more: boolean;
}
export interface InboxResult {
    page: number;
    start: string;
    end: string;
    local?: DocumentRow[] | null;
    lists: Partial<Record<Direction, PageData | { error: string }>>;
}
export interface Listing extends PageData {
    next: number;
    error?: string;
}
export function mergeListing(
    previous: Listing | undefined,
    part: PageData | { error: string },
    page: number,
): Listing {
    const first = { rows: [], total: 0, more: false, next: 0 };
    const current = page === 0 ? first : (previous ?? first);

    if ('error' in part) {
        return { ...current, error: part.error };
    }

    const rows = [...current.rows, ...part.rows];

    if (
        page !== current.next ||
        (page > 0 && current.total !== part.total) ||
        rows.length > part.total ||
        (part.more && part.rows.length !== 10) ||
        (!part.more && rows.length !== part.total)
    ) {
        return {
            ...current,
            more: false,
            error: 'A listagem mudou ou está incompleta. Volte a consultar o período.',
        };
    }

    const seen = new Set(current.rows.map(pageIdentity));

    if (part.rows.some((row) => seen.has(pageIdentity(row)))) {
        return {
            ...current,
            more: false,
            error: 'A AGT repetiu documentos entre páginas. Reduza o intervalo e consulte novamente.',
        };
    }

    return { rows, total: part.total, more: part.more, next: page + 1 };
}
function pageIdentity(row: DocumentRow) {
    return row.supplier + '|' + (row.expenseKey ?? row.number);
}
function identity(row: DocumentRow) {
    return row.supplier + '|' + row.number;
}
/** An AGT row and a pasted line may use different padding for the same number. */
export function purchaseIdentity(row: DocumentRow): string {
    if (row.expenseKey) {
        return pageIdentity(row);
    }

    const reference = purchaseReference(row).trim().toUpperCase();
    const parts = reference.match(
        /^([A-Z]{2})\s+([A-Z0-9._-]+)\s*\/\s*0*([1-9]\d*)$/,
    );

    return parts && parts[1] === row.type
        ? row.supplier + '|' + parts[1] + ' ' + parts[2] + '/' + parts[3]
        : identity(row);
}

function receiptKey(row: DocumentRow) {
    return JSON.stringify([
        row.number,
        row.type,
        row.date,
        row.gross,
        row.currency,
    ]);
}
function group(rows: DocumentRow[], keyOf = identity) {
    const groups = new Map<string, DocumentRow[]>();

    for (const row of rows) {
        const id = keyOf(row);
        const matches = groups.get(id) ?? [];
        matches.push(row);
        groups.set(id, matches);
    }

    return groups;
}
export function compare(
    list: Listing,
    local: DocumentRow[] | null,
    direction: Direction,
) {
    const keyOf = direction === 'RECEBIDAS' ? purchaseIdentity : identity;
    const fromAgt = group(list.rows, keyOf);
    const fromBooks = group(local ?? [], keyOf);
    const needsReview =
        direction === 'RECEBIDAS' && list.rows.some((row) => !row.supplier);
    const candidates = group(needsReview ? (local ?? []) : [], receiptKey);
    const complete =
        !list.more &&
        !list.error &&
        list.rows.length === list.total &&
        !list.rows.some((row) => !row.supplier);
    const keys = new Set([
        ...fromAgt.keys(),
        ...(complete ? [...fromBooks.keys()] : []),
    ]);

    return Array.from(keys)
        .map((key) => {
            const external = fromAgt.get(key) ?? [];
            const internal = fromBooks.get(key) ?? [];
            const agt = external[0];
            const book = internal[0];
            const row = agt ?? book;
            const differences: string[] = [];

            if (agt && book && !agt.summary) {
                if (agt.date !== book.date) {
                    differences.push('Data');
                }

                if (agt.type !== book.type) {
                    differences.push('Tipo');
                }

                if (agt.currency !== book.currency) {
                    differences.push('Moeda');
                }

                if (agt.gross !== book.gross) {
                    differences.push('Total');
                }

                if (book.tax !== undefined && agt.tax !== book.tax) {
                    differences.push(
                        direction === 'EMITIDAS' ? 'IVA' : 'Impostos',
                    );
                }

                if (book.net !== undefined && agt.net !== book.net) {
                    differences.push('Líquido');
                }

                if (book.status !== undefined && agt.status !== book.status) {
                    differences.push('Estado do documento');
                }
            }

            let label = 'Confere';
            const possible =
                needsReview &&
                external.length === 1 &&
                agt?.summary &&
                !agt.supplier &&
                agt.gross != null
                    ? candidates.get(receiptKey(agt))
                    : undefined;
            const candidate =
                possible?.length === 1 &&
                !fromAgt.has(keyOf(possible[0])) &&
                fromBooks.get(keyOf(possible[0]))?.length === 1
                    ? possible[0]
                    : undefined;

            if (external.some((record) => record.summary)) {
                label = candidate
                    ? 'Possível correspondência'
                    : 'Dados parciais';
            } else if (external.length > 1 || internal.length > 1) {
                label = 'Duplicado';
            } else if (local === null) {
                label = 'Por comparar';
            } else if (!agt) {
                label =
                    direction === 'EMITIDAS'
                        ? 'Só na Facturac'
                        : 'Só nas compras';
            } else if (!book) {
                label = 'Só na AGT';
            } else if (differences.length) {
                label = 'Divergência';
            }

            return {
                key,
                row,
                book,
                agt,
                label,
                differences,
                candidate,
                external,
                internal,
            };
        })
        .sort(
            (a, b) =>
                b.row.date.localeCompare(a.row.date) ||
                a.row.number.localeCompare(b.row.number),
        );
}

/** Spreadsheet paste stays on this device. The invoice key includes the supplier as numbers can repeat across sellers. */
export function purchases(
    text: string,
    start: string,
    end: string,
): DocumentRow[] {
    const lines = text.trim().split(/\r?\n/);

    if (!text.trim() || lines.length > 5000) {
        throw new Error('Cole entre 1 e 5 000 linhas, sem cabeçalho.');
    }

    return lines.map((line, i) => {
        const [supplier, number, date, total, currency = 'AOA', extra] = line
            .split(/[;\t]/)
            .map((field) => field.trim());
        const amount = total?.match(/^(\d{1,13})(?:[,.](\d{1,2}))?$/);

        if (
            extra !== undefined ||
            !/^[A-Z0-9]{1,15}$/.test(supplier ?? '') ||
            !number ||
            !/^([A-Z]{2}) .{1,53}\/[0-9]+$/.test(number) ||
            !date ||
            !/^\d{4}-\d{2}-\d{2}$/.test(date) ||
            date < start ||
            date > end ||
            !Number.isFinite(Date.parse(date)) ||
            new Date(date).toISOString().slice(0, 10) !== date ||
            !amount ||
            !/^[A-Z]{3}$/.test(currency)
        ) {
            throw new Error(
                'Linha ' +
                    (i + 1) +
                    ' inválida. Confira o NIF, o número, a data no período, o total e a moeda.',
            );
        }

        return {
            supplier,
            number,
            date,
            type: number.slice(0, 2),
            gross:
                Number(amount[1]) * 100 +
                Number((amount[2] ?? '').padEnd(2, '0')),
            currency,
        };
    });
}

export function correctionReasons(row?: DocumentRow) {
    if (!row) {
        return [];
    }

    const reasons = [];

    if (row.status === 'A') {
        reasons.push('Anulado');
    }

    if (row.status === 'C' || row.corrects) {
        reasons.push(row.corrects ? 'Corrige ' + row.corrects : 'Correcção');
    }

    if (row.type === 'NC') {
        reasons.push('Nota de crédito');
    }

    if (row.type === 'ND') {
        reasons.push('Nota de débito');
    }

    if (row.references?.length) {
        reasons.push(
            row.references.length === 1
                ? '1 nota associada'
                : row.references.length + ' notas associadas',
        );
    }

    if (row.history?.changes.length) {
        reasons.push('Alterações desde a última consulta guardada');
    }

    return reasons;
}
