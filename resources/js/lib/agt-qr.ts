export type InvoiceIdentifier = { issuer: string; number: string };

const kiosk =
    'https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consultar-fe';

export function invoiceIdentifier(
    nif: string,
    document: string,
): InvoiceIdentifier | null {
    if (
        /[\u0000-\u001f\u007f]/.test(nif + document) ||
        /[^\x20-\x7e]/.test(nif + document)
    ) {
        return null;
    }

    const issuer = nif.trim().toUpperCase();
    const number = document.trim().toUpperCase().replace(/ +/g, ' ');

    if (
        !/^(?:\d{10}|\d{9}[A-Z]{2}\d{3})$/.test(issuer) ||
        ['0000000000', '9999999999'].includes(issuer) ||
        number.length > 60 ||
        !/^[A-Z]{2} [A-Z0-9._-]+\/(?!0+$)\d{1,30}$/.test(number)
    ) {
        return null;
    }

    return { issuer, number };
}

/** Build the official verification address from the exact identifiers on a reviewed row. */
export function agtVerificationUrl(
    issuer: string,
    number: string,
): string | null {
    const id = invoiceIdentifier(issuer, number);

    if (!id || id.issuer !== issuer || id.number !== number) {
        return null;
    }

    return (
        kiosk +
        '?emissor=' +
        encodeURIComponent(issuer) +
        '&document=' +
        encodeURIComponent(number)
    );
}

/** Treat QR data as untrusted text. Never follow, render or send the scanned URL. */
export function readAgtQr(data: string): InvoiceIdentifier | null {
    if (
        data.length > 512 ||
        !data.startsWith(kiosk + '?') ||
        /[#\\\u0000-\u001f]/.test(data)
    ) {
        return null;
    }

    const query = new URL(data).searchParams;

    if (
        Array.from(query.keys()).sort().join(',') !== 'document,emissor' ||
        query.getAll('document').length !== 1 ||
        query.getAll('emissor').length !== 1
    ) {
        return null;
    }

    return invoiceIdentifier(
        query.get('emissor') ?? '',
        query.get('document') ?? '',
    );
}
