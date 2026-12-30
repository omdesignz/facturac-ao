export interface ReviewLine {
    name: string;
    quantity: string;
    unit: string;
    type: 'product' | 'service';
    net: string;
}

export interface CapturedPosition {
    name: string;
    quantity: string;
    unit: string;
    type: ReviewLine['type'];
    net_minor: number;
}

export interface ReviewedCapture {
    source: 'pdf' | 'photo';
    confirmed: true;
    lines: CapturedPosition[];
}

export type CaptureState = ReviewedCapture | 'pending' | null;
export interface InvoiceIdentity {
    supplier: string;
    number: string;
    type: string;
}

export const maxCaptureLines = 100;

export function blankLine(): ReviewLine {
    return { name: '', quantity: '1', unit: 'UN', type: 'product', net: '' };
}

/** Normalize decimal notation without rounding money or fractional quantities. */
function decimal(value: string, places: 2 | 3): string | null {
    const raw = value.trim().replace(/[\u00a0\u202f]/g, ' ');

    if (!raw || raw.length > 30 || /[^0-9., ]/.test(raw)) {
        return null;
    }

    const separator = Math.max(raw.lastIndexOf(','), raw.lastIndexOf('.'));
    const grouped = places === 2 && /^\d{1,3}(?:[.]\d{3})+$/.test(raw);
    const split = separator >= 0 && !grouped;
    const whole = split ? raw.slice(0, separator) : raw;
    const part = split ? raw.slice(separator + 1) : '';

    if (
        !/^(?:\d+|\d{1,3}([ ,.])\d{3}(?:\1\d{3})*)$/.test(whole) ||
        (split && (whole.includes(raw[separator]) || !/^\d+$/.test(part))) ||
        part.length > places
    ) {
        return null;
    }

    const units = whole.replace(/[,. ]/g, '').replace(/^0+(?=\d)/, '');
    const fraction = part.replace(/0+$/, '');

    return fraction ? units + '.' + fraction : units;
}

export function minorUnits(value: string): number | null {
    const amount = decimal(value, 2);

    if (!amount) {
        return null;
    }

    const [whole, cents = ''] = amount.split('.');
    const minor = Number(whole + cents.padEnd(2, '0'));

    return Number.isSafeInteger(minor) && minor > 0 ? minor : null;
}

export function reviewedPosition(row: ReviewLine): CapturedPosition | null {
    const name = row.name.trim().replace(/ +/g, ' ');
    const unit = row.unit.trim().toUpperCase();
    const quantity = decimal(row.quantity, 3);
    const net = minorUnits(row.net);

    if (
        !name ||
        [...name].length > 255 ||
        /\p{C}/u.test(name) ||
        !/^[\p{L}\p{N}][\p{L}\p{N} ./_-]{0,19}$/u.test(unit) ||
        !quantity ||
        Number(quantity) <= 0 ||
        Number(quantity) > 100_000_000 ||
        !net ||
        !['product', 'service'].includes(row.type)
    ) {
        return null;
    }

    return { name, unit, quantity, type: row.type, net_minor: net };
}

function folded(value: string): string {
    return value.normalize('NFD').replace(/\p{M}/gu, '').toUpperCase();
}

function reference(value: string, type: string): string {
    return folded(value)
        .replace(new RegExp('^' + type + '\\s+', 'i'), '')
        .replace(/\s/g, '')
        .replace(/\/0+(?=\d)/g, '/');
}

/** Match labelled supplier IDs only. A customer's NIF can also be printed on the page. */
export function identityCheck(
    text: string,
    expected: InvoiceIdentity,
): 'mismatch' | 'matched' | 'unverified' {
    const upper = folded(text);
    const target = reference(expected.number, expected.type);
    const documents = [
        ...upper.matchAll(
            /\b(FT|FR|GF|FG|TV)\s+([A-Z0-9][A-Z0-9._-]{0,49}\s*\/\s*\d{1,16})\b/g,
        ),
    ];
    const suppliers = [
        ...upper.matchAll(
            /(?:NIF\s+(?:DO\s+)?(?:EMISSOR|FORNECEDOR)|(?:EMISSOR|FORNECEDOR)\s*[-:·]?\s*NIF)\s*[:.-]?\s*(\d{10}|\d{9}[A-Z]{2}\d{3})\b/g,
        ),
    ];

    if (
        documents.some(
            ([, type, id]) =>
                type !== expected.type || reference(id, type) !== target,
        ) ||
        suppliers.some(([, nif]) => nif !== expected.supplier.toUpperCase())
    ) {
        return 'mismatch';
    }

    return documents.length && upper.includes(expected.supplier.toUpperCase())
        ? 'matched'
        : 'unverified';
}

const unitPattern =
    /^(UN|UND|UNID|UNIDADES?|UNI|PC|PCS|PÇ|PÇS|KG|KGS|G|GR|MG|T|L|LT|LTS|ML|CL|M|MT|M2|M²|M3|M³|CM|MM|H|HR|HRS|HORAS?|DIAS?|MES|CX|PCT|PAR|PACK|SV|SERV)\.?$/i;
const servicePattern =
    /\b(?:SERVICO|MANUTENCAO|COMISSAO|TRANSPORTE|CONSULTORIA|ASSISTENCIA|ALUGUER|HONORARIOS|SUBSCRICAO|TAXA|MENSALIDADE|INSTALACAO)\b/;
const skip =
    /^(?:SUB\s*TOTAL|TOTAL|PAGAR|A PAGAR|LIQUIDO|DESCONTO|ISENTO|RETENCAO|RESUMO|IVA|IEC|IMPOSTO|TAXA DE IVA|VALOR (?:A PAGAR|LIQUIDO|DO IVA|TOTAL|TRIBUTAVEL)|BASE (?:TRIBUTAVEL|DE INCIDENCIA)|INCIDENCIA|TROCO|NIF|DOCUMENTO|DATA|PAGAMENTO|FACTURA|FATURA|PAGINA|ORIGINAL|DUPLICADO|MOEDA|IBAN|BANCO|CLIENTE|EMISSOR|CONTACTO|TELEFONE|MORADA|REFERENCIA|PROCESSADO|ATCUD|OBSERVACOES|FT|FR|GF|TV|FG)\b/;

/** Only propose printed positions. Never manufacture a balancing line from the invoice total. */
export function extractLines(text: string): ReviewLine[] {
    const rows: ReviewLine[] = [];
    let table = false;
    let hasCode = false;
    let hasPrice = false;
    let valueBeforeTaxes = false;
    let discount = false;

    for (const raw of text.split(/\r?\n/)) {
        const line = raw
            .trim()
            .replace(/[|¦]/g, ' ')
            .replace(/[\u00a0\u202f]/g, ' ');

        if (!line || line.length > 1000) {
            continue;
        }

        const upper = folded(line);

        if (
            /\b(?:QTD|QTDE|QUANT|QUANTIDADE|QTY)\b/.test(upper) &&
            /\b(?:DESCRICAO|ARTIGO|DESIGNACAO|PRODUTO|PRECO|TOTAL|VALOR|DESCRIPTION|PRICE)\b/.test(
                upper,
            )
        ) {
            table = true;
            hasCode = /\b(?:COD|CODIGO|REF|SKU|REFERENCIA)\b/.test(upper);
            hasPrice = /\b(?:P[. ]?UNIT|PRECO|UNITARIO|PRICE)\b/.test(upper);
            valueBeforeTaxes =
                /\b(?:VALOR|LIQUIDO|S\/IVA)\b.*\b(?:IMPOSTOS?|IVA|TOTAL)\b/.test(
                    upper,
                );
            discount = /\b(?:DESC|DESCONTO)\b/.test(upper);
            continue;
        }

        if (
            skip.test(upper) ||
            /(?:^|\s)[−-]\s*\d/.test(upper) ||
            /(?:\d+\s*\/\s*\d+){1}\s*\/\s*\d+/.test(line)
        ) {
            continue;
        }

        // A wide gap or a tab separates cells. Preserve a narrow grouping space in an amount.
        const cells = line
            .replace(/\b(?:AOA|KZ|USD|EUR)\b/gi, ' ')
            .replace(/(\d)\s*%/g, '$1%')
            .replace(
                /(?<![\p{L}\d.,])(\d{1,3}) (?=\d{3}(?: \d{3})*[,.]\d{2}\b)/gu,
                '$1~',
            )
            .replace(/(\d)(UN|KG|ML|L|CX)\b/gi, '$1 $2')
            .trim()
            .split(/\s+/)
            .map((x) => x.replaceAll('~', ' '));
        const grouped = cells.findIndex((part) =>
            /^\d{1,3} \d{3}[.,]/.test(part),
        );

        if (
            grouped > 0 &&
            !unitPattern.test(cells[grouped - 1]) &&
            !cells
                .slice(0, grouped)
                .some((part) => /^\d+[.,]?\d*$/.test(part)) &&
            cells.slice(grouped + 1).filter((part) => /^\d[\d., ]*$/.test(part))
                .length === Number(hasPrice)
        ) {
            cells.splice(grouped, 1, ...cells[grouped].split(' '));
        }

        const values = cells
            .map((token, i) => ({ token, i }))
            .filter(({ token }) => /^\d[\d., ]*$/.test(token));

        if (values.length < 2) {
            continue;
        }

        const last = values.at(-1)!;

        if (
            !minorUnits(last.token) ||
            (!table && !/[.,]\d{2}$/.test(last.token))
        ) {
            continue;
        }

        // Prefer a quantity explicitly paired with its unit, including quantity-first receipts.
        let qty = values.find(
            ({ i }) => i !== last.i && unitPattern.test(cells[i + 1] ?? ''),
        );

        if (!qty) {
            const trailing = values.filter(
                ({ i }) =>
                    i < last.i &&
                    cells
                        .slice(i + 1, last.i)
                        .every(
                            (part) =>
                                /^[0-9., %]+$/.test(part) ||
                                unitPattern.test(part) ||
                                /^[-–—]$/.test(part),
                        ),
            );
            qty =
                trailing[0] ??
                (values[0].i === 0 && !hasCode ? values[0] : undefined);
        }

        if (!qty || qty.i === last.i || !decimal(qty.token, 3)) {
            continue;
        }

        const beforeUnit = unitPattern.test(cells[qty.i - 1] ?? '');
        const afterUnit = unitPattern.test(cells[qty.i + 1] ?? '');
        const unit = beforeUnit
            ? cells[qty.i - 1]
            : afterUnit
              ? cells[qty.i + 1]
              : 'UN';
        const prices = values.filter(({ i }) => i > qty.i);
        const description =
            qty.i === 0
                ? cells.slice(afterUnit ? 2 : 1, prices[0].i)
                : cells.slice(0, qty.i - Number(beforeUnit));

        if (hasCode && description.length > 1) {
            description.shift();
        }

        const name = description.join(' ').trim();

        if (
            !/\p{L}/u.test(name) ||
            skip.test(folded(name)) ||
            name.length > 255 ||
            (!table && !beforeUnit && !afterUnit && prices.length < 2)
        ) {
            continue;
        }

        const netCell =
            valueBeforeTaxes && prices.length > (hasPrice ? 2 : 1)
                ? prices[
                      Number(hasPrice) + Number(discount && prices.length > 3)
                  ]
                : last;
        const amount = minorUnits(netCell.token);

        if (!amount) {
            continue;
        }

        rows.push({
            name,
            unit: unit.replace(/\.$/, '').toUpperCase(),
            quantity: decimal(qty.token, 3)!.replace('.', ','),
            net:
                Math.trunc(amount / 100) +
                ',' +
                String(amount % 100).padStart(2, '0'),
            type: servicePattern.test(folded(name)) ? 'service' : 'product',
        });

        if (rows.length > maxCaptureLines) {
            break;
        }
    }

    return rows;
}
