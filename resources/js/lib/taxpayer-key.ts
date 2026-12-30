export type KeyState = 'new' | 'proved' | 'confirmed' | 'connected';
export type KeyChallenge = { nonce: string; signing_input: string | null };
export type CompanyIdentity = { public_id: string; nif: string };
export type KeyProof = {
    public_key: string | null;
    proof: string;
    nonce: string;
    agt_signature?: string;
};

const rsa = { name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' };
const encoder = new TextEncoder();

export class KeyInputError extends Error {}

function base64(buffer: ArrayBuffer): string {
    return btoa(String.fromCharCode(...new Uint8Array(buffer)));
}

function segment(value: object): string {
    return btoa(JSON.stringify(value))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replace(/=+$/, '');
}

/** Web Crypto imports SPKI / PKCS#8. Wrap legacy PKCS#1 material with the RSA algorithm identifier. */
function wrapRsa(
    bytes: Uint8Array,
    privateKey: boolean,
): Uint8Array<ArrayBuffer> {
    function der(tag: number, content: number[]): number[] {
        const length = content.length;
        const octets =
            length < 128
                ? [length]
                : length < 256
                  ? [129, length]
                  : [130, length >> 8, length & 255];

        return [tag, ...octets, ...content];
    }

    const identifier = [48, 13, 6, 9, 42, 134, 72, 134, 247, 13, 1, 1, 1, 5, 0];
    const fields = privateKey
        ? [2, 1, 0, ...identifier, ...der(4, [...bytes])]
        : [...identifier, ...der(3, [0, ...bytes])];

    return new Uint8Array(der(48, fields));
}

async function importKey(
    value: string,
    privateKey: boolean,
    accepted?: (der: Uint8Array<ArrayBuffer>) => void,
): Promise<CryptoKey> {
    const kind = privateKey ? 'PRIVATE' : 'PUBLIC';
    const format = privateKey ? 'pkcs8' : 'spki';
    const load = async (der: Uint8Array<ArrayBuffer>) => {
        const key = await crypto.subtle.importKey(
            format,
            der,
            rsa,
            !privateKey,
            [privateKey ? 'sign' : 'verify'],
        );
        accepted?.(der);

        return key;
    };
    let bytes: Uint8Array<ArrayBuffer> | undefined;
    let wrapped: Uint8Array<ArrayBuffer> | undefined;

    try {
        const input = value.trim().replaceAll('\\n', '\n');
        const legacy = input.startsWith('-----BEGIN RSA ');
        const label = (legacy ? 'RSA ' : '') + kind + ' KEY';
        const clean = input
            .replace('-----BEGIN ' + label + '-----', '')
            .replace('-----END ' + label + '-----', '')
            .replace(/\s/g, '');

        if (!clean || clean.length > 10000) {
            throw new Error();
        }

        bytes = Uint8Array.from(atob(clean), (c) => c.charCodeAt(0));

        if (!legacy) {
            try {
                return await load(bytes);
            } catch {
                if (input.startsWith('-----')) {
                    throw new Error();
                }
            }
        }

        wrapped = wrapRsa(bytes, privateKey);

        return await load(wrapped);
    } catch {
        throw new KeyInputError(
            privateKey
                ? 'A chave privada é inválida. Copie a chave privada completa do Portal.'
                : 'A chave pública é inválida. Copie a chave pública completa do Portal.',
        );
    } finally {
        bytes?.fill(0);
        wrapped?.fill(0);
    }
}

export async function proveTaxpayerKey(
    company: CompanyIdentity,
    publicText: string | null,
    privateText: string,
    checkAgt: boolean,
    getChallenge: () => Promise<KeyChallenge>,
    options?: { derivePublic: boolean; onVerified: (key: CryptoKey) => void },
): Promise<KeyProof> {
    if (!globalThis.crypto?.subtle) {
        throw new KeyInputError(
            'Use uma ligação HTTPS e um navegador actualizado para verificar as chaves.',
        );
    }

    const provided =
        publicText === null ? null : await importKey(publicText, false);
    const privateKey = await importKey(privateText, true);
    const publicKey =
        provided ??
        (options?.derivePublic
            ? await deriveVerificationKey(privateText)
            : null);
    privateText = '';

    for (const key of [publicKey, privateKey]) {
        if (!key) {
            continue;
        }

        const bits = (key.algorithm as RsaHashedKeyAlgorithm).modulusLength;

        if (bits < 2048 || bits > 8192) {
            throw new KeyInputError(
                'Use as chaves RSA do Portal com 2 048 a 8 192 bits.',
            );
        }
    }

    const challenge = await getChallenge();

    if (!challenge || !/^[a-f0-9]{64}$/.test(challenge.nonce)) {
        throw new KeyInputError(
            'O pedido de verificação expirou. Actualize a página.',
        );
    }

    const message = encoder.encode(
        [
            'facturac.ao/agt/taxpayer-key/v1',
            company.public_id,
            company.nif,
            challenge.nonce,
        ].join(':'),
    );
    const proof = await crypto.subtle.sign(rsa, privateKey, message);

    if (
        publicKey &&
        !(await crypto.subtle.verify(rsa, publicKey, proof, message))
    ) {
        throw new KeyInputError(
            'As chaves não formam um par. Copie ambas da adesão da mesma empresa.',
        );
    }

    const result: KeyProof = {
        nonce: challenge.nonce,
        public_key: publicKey
            ? base64(await crypto.subtle.exportKey('spki', publicKey))
            : null,
        proof: base64(proof),
    };

    if (checkAgt) {
        const expected =
            segment({ alg: 'RS256', typ: 'JWT' }) +
            '.' +
            segment({ taxRegistrationNumber: company.nif });

        if (challenge.signing_input !== expected) {
            throw new KeyInputError(
                'O pedido da AGT não corresponde ao NIF indicado. Actualize a página.',
            );
        }

        result.agt_signature = base64(
            await crypto.subtle.sign(rsa, privateKey, encoder.encode(expected)),
        );
    }

    options?.onVerified(privateKey);

    return result;
}

/** Read only the public modulus and exponent of a PKCS#1 or PKCS#8 key accepted by Web Crypto. */
async function deriveVerificationKey(value: string): Promise<CryptoKey> {
    const bytes = Uint8Array.from(
        atob(
            value
                .replaceAll('\\n', '')
                .replace(
                    /-----(?:BEGIN|END) (?:RSA )?PRIVATE KEY-----|\s/g,
                    '',
                ),
        ),
        (c) => c.charCodeAt(0),
    );
    let offset = 0;
    function header(tag: number): number {
        if (bytes[offset++] !== tag) {
            throw new KeyInputError('Formato da chave inválido.');
        }

        let length = bytes[offset++];

        if (length >= 128) {
            const size = length - 128;

            if (size < 1 || size > 3) {
                throw new KeyInputError('Comprimento inválido.');
            }

            length = 0;

            for (let i = 0; i < size; i++) {
                length = length * 256 + bytes[offset++];
            }
        }

        if (!Number.isInteger(length) || offset + length > bytes.length) {
            throw new KeyInputError('Chave incompleta.');
        }

        return offset + length;
    }

    try {
        header(48);
        offset = header(2);

        if (bytes[offset] === 48) {
            offset = header(48);
            header(4);
            header(48);
            offset = header(2);
        }

        const start = offset;
        offset = header(2);
        offset = header(2);
        const length = offset - start;
        const publicDer = new Uint8Array([
            48,
            130,
            length >> 8,
            length & 255,
            ...bytes.subarray(start, offset),
        ]);

        return await crypto.subtle.importKey(
            'spki',
            wrapRsa(publicDer, false),
            rsa,
            true,
            ['verify'],
        );
    } finally {
        bytes.fill(0);
    }
}

// The caller encrypts this short-lived copy, then zeroes it in a finally block.
export async function keyForStorage(
    value: string,
): Promise<{ bytes: Uint8Array<ArrayBuffer>; fingerprint: string }> {
    let bytes = new Uint8Array(0);

    try {
        const key = await importKey(value, true, (der) => {
            bytes = der.slice();
        });
        const bits = (key.algorithm as RsaHashedKeyAlgorithm).modulusLength;

        if (bits < 2048 || bits > 8192) {
            throw new KeyInputError('Use a chave privada da adesão.');
        }

        const publicKey = await deriveVerificationKey(value);
        const proof = encoder.encode(
            'facturac.ao/agt/local-key/v1:' +
                base64(crypto.getRandomValues(new Uint8Array(32)).buffer),
        );

        if (
            !(await crypto.subtle.verify(
                rsa,
                publicKey,
                await crypto.subtle.sign(rsa, key, proof),
                proof,
            ))
        ) {
            throw new KeyInputError('A chave não corresponde à adesão.');
        }

        const spki = base64(await crypto.subtle.exportKey('spki', publicKey));
        const pem =
            '-----BEGIN PUBLIC KEY-----\n' +
            spki.match(/.{1,64}/g)!.join('\n') +
            '\n-----END PUBLIC KEY-----\n';
        const digest = await crypto.subtle.digest(
            'SHA-256',
            encoder.encode(pem),
        );
        const fingerprint = Array.from(new Uint8Array(digest), (n) =>
            n.toString(16).padStart(2, '0'),
        ).join('');

        return { bytes, fingerprint };
    } catch (error) {
        bytes.fill(0);

        throw error;
    }
}

export type DevicePurpose =
    'simulation' | 'series' | 'issue' | 'status' | 'inbox' | 'detail';
export interface DeviceReview {
    purpose: DevicePurpose;
    passkey?: { credential: string; fingerprint: string; rp: string };
    nonce: string;
    proof_input: string;
    signing_input: string | null;
    company: string;
    nif: string;
    direction?: string;
    issuer?: string;
    start?: string;
    end?: string;
    page?: number;
    number?: string;
    listing?: { documentNo?: string };
    listingDigest?: string;
    date?: string;
    year?: number;
    document_type?: string;
    document_label?: string;
    office?: string;
    office_name?: string;
    establishment?: string;
    country?: string;
    net?: number;
    payment?: { method: string; date: string } | null;
    reference?: string | null;
    reason?: string | null;
    settlements?: { number: string; amount: number }[];
    gross?: number;
    tax?: number;
    customer?: string;
    customer_nif?: string;
    request?: string;
    listing_input?: string;
    resume?: string | null;
    migration?: boolean;
    series?: string;
    revision?: number;
    draft?: string;
    checkout?: {
        id: string;
        total: number;
        register: string | null;
        tendered: number | null;
        payment: string | null;
        basis: string | null;
        lines: {
            name: string;
            quantity: number;
            scale: number;
            unit: string;
            gross: number;
        }[];
    };
}

export function verifySigningInput(review: DeviceReview): void {
    const invalid = () =>
        new KeyInputError(
            'Os dados a assinar não correspondem à operação apresentada.',
        );

    if (
        ![
            'issue',
            'simulation',
            'status',
            'series',
            'inbox',
            'detail',
        ].includes(review.purpose) ||
        !/^[a-f0-9]{64}$/.test(review.nonce) ||
        review.proof_input !==
            'facturac.ao/agt/' +
                review.purpose +
                '/v1:' +
                review.nonce +
                ':' +
                review.proof_input.slice(-64) ||
        !/^[a-f0-9]{64}$/.test(review.proof_input.slice(-64))
    ) {
        throw invalid();
    }

    if (review.purpose === 'simulation') {
        if (
            review.signing_input !== null ||
            review.listing_input !== undefined
        ) {
            throw invalid();
        }

        return;
    }

    const header = segment({ alg: 'RS256', typ: 'JWT' }) + '.';
    const taxpayer = { taxRegistrationNumber: review.nif };

    if (review.purpose === 'detail') {
        const original = review.listing?.documentNo ?? review.number;

        if (
            (original !== review.number &&
                (review.direction !== 'RECEBIDAS' ||
                    !/^[a-f0-9]{64}$/.test(review.listingDigest ?? '') ||
                    original !== review.number?.slice(3))) ||
            !/^(?:\d{10}|\d{9}[A-Z]{2}\d{3})$/.test(review.issuer ?? '') ||
            !/^[A-Z]{2} [A-Z0-9._-]+\/\d{1,30}$/.test(review.number ?? '') ||
            (review.number?.length ?? 0) > 60 ||
            review.direction !==
                (review.issuer === review.nif ? 'EMITIDAS' : 'RECEBIDAS') ||
            review.listing_input !== undefined ||
            review.signing_input !==
                header + segment({ documentNo: original, ...taxpayer })
        ) {
            throw invalid();
        }

        return;
    }

    if (review.purpose === 'inbox') {
        if (
            !['BOTH', 'EMITIDAS', 'RECEBIDAS'].includes(
                review.direction ?? '',
            ) ||
            !/^\d{4}-\d{2}-\d{2}$/.test(review.start ?? '') ||
            !/^\d{4}-\d{2}-\d{2}$/.test(review.end ?? '') ||
            review.page === undefined ||
            !Number.isInteger(review.page) ||
            review.page < 0 ||
            review.page > 9999 ||
            (review.direction === 'BOTH' && review.page !== 0) ||
            review.listing_input !== undefined ||
            review.signing_input !==
                header +
                    segment({
                        queryEndDate: review.end,
                        queryStartDate: review.start,
                        requestedPage: review.page,
                        ...taxpayer,
                    })
        ) {
            throw invalid();
        }

        return;
    }

    const code = review.document_type ?? 'FT';

    if (
        review.purpose !== 'status' &&
        !['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND'].includes(code)
    ) {
        throw invalid();
    }

    if (review.purpose === 'series') {
        if (
            !review.office ||
            !review.year ||
            review.signing_input !==
                header +
                    segment({
                        documentType: review.document_type ?? 'FT',
                        establishmentNumber: review.office,
                        seriesContingencyIndicator: 'N',
                        seriesYear: review.year,
                        ...taxpayer,
                    }) ||
            review.listing_input !== header + segment(taxpayer)
        ) {
            throw invalid();
        }
    } else if (review.purpose === 'status') {
        if (
            !review.request ||
            review.signing_input !==
                header + segment({ requestID: review.request, ...taxpayer })
        ) {
            throw invalid();
        }
    } else {
        if (
            !review.signing_input?.startsWith(header) ||
            !review.document_type ||
            !review.country ||
            !review.series ||
            !review.number?.startsWith(code + ' ' + review.series + '/') ||
            !/^[1-9][0-9]*$/.test(
                review.number.slice(code.length + review.series.length + 2),
            ) ||
            !review.gross
        ) {
            throw invalid();
        }

        const raw = review.signing_input.slice(header.length);

        if (!/^[A-Za-z0-9_-]+$/.test(raw)) {
            throw invalid();
        }

        const text = new TextDecoder('utf-8', { fatal: true }).decode(
            Uint8Array.from(
                atob(raw.replaceAll('-', '+').replaceAll('_', '/')),
                (c) => c.charCodeAt(0),
            ),
        );
        const fields = JSON.parse(text);

        if (
            fields.documentType !== code ||
            fields.customerCountry !== review.country ||
            Math.round(fields.documentTotals.netTotal * 100) !== review.net ||
            Object.keys(fields.documentTotals).sort().join(',') !==
                'grossTotal,netTotal,taxPayable' ||
            fields.documentNo !== review.number ||
            fields.documentDate !== review.date ||
            fields.taxRegistrationNumber !== review.nif ||
            fields.companyName !== review.customer ||
            fields.customerTaxID !== review.customer_nif ||
            Math.round(fields.documentTotals.grossTotal * 100) !==
                review.gross ||
            Math.round(fields.documentTotals.taxPayable * 100) !== review.tax ||
            Object.keys(fields).sort().join(',') !==
                'companyName,customerCountry,customerTaxID,documentDate,documentNo,documentTotals,documentType,taxRegistrationNumber'
        ) {
            throw invalid();
        }
    }
}

export async function signDeviceApproval(
    review: DeviceReview,
    source: string | CryptoKey,
) {
    verifySigningInput(review);
    const key =
        typeof source === 'string' ? await importKey(source, true) : source;

    if (
        key.extractable ||
        key.type !== 'private' ||
        (key.algorithm as RsaHashedKeyAlgorithm).modulusLength < 2048
    ) {
        throw new KeyInputError('Use a chave privada da adesão.');
    }

    const sign = async (message: string) =>
        base64(await crypto.subtle.sign(rsa, key, encoder.encode(message)));
    const proof = await sign(review.proof_input);

    if (review.purpose === 'simulation') {
        return { nonce: review.nonce, proof };
    }

    const signature = await sign(review.signing_input!);

    return {
        nonce: review.nonce,
        proof,
        signature,
        ...(review.purpose === 'series'
            ? { listing_signature: await sign(review.listing_input!) }
            : {}),
    };
}
