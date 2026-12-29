import type { DeviceReview } from './taxpayer-key';

export type DeviceAccount = { account: number; company: string };
export type StorageSettings = DeviceAccount & {
    credentials: string[];
    rp: string;
};
export type VerifiedStorage = StorageSettings & {
    fingerprint: string;
    nif: string;
};

type Header = {
    scope: string;
    credential: string;
    fingerprint: string;
    salt: Uint8Array<ArrayBuffer>;
    iv: Uint8Array<ArrayBuffer>;
};
export type SavedKey = Header & { device: CryptoKey; encrypted: ArrayBuffer };

const utf8 = new TextEncoder();
const random = (size: number) => crypto.getRandomValues(new Uint8Array(size));
const encode = (value: ArrayBuffer) =>
    btoa(String.fromCharCode(...new Uint8Array(value)))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replace(/=+$/, '');
const decode = (value: string) =>
    Uint8Array.from(
        atob(value.replaceAll('-', '+').replaceAll('_', '/')),
        (c) => c.charCodeAt(0),
    );
const unavailable =
    'Este dispositivo ou passkey não permite proteger a chave. Pode continuar a colar a chave privada.';
export class DeviceKeyError extends Error {}

export function deviceError(error: unknown): string {
    if (error instanceof DeviceKeyError) {
        return error.message;
    }

    if (
        error instanceof Error &&
        ['AbortError', 'NotAllowedError'].includes(error.name)
    ) {
        return 'A confirmação foi cancelada ou expirou. Pode tentar de novo ou colar a chave.';
    }

    return 'Não foi possível usar a chave neste dispositivo. Cole a chave da empresa ou volte a configurar o dispositivo.';
}

function scope(owner: DeviceAccount): string {
    if (
        !Number.isSafeInteger(owner.account) ||
        owner.account < 1 ||
        !owner.company
    ) {
        throw new DeviceKeyError(unavailable);
    }

    return JSON.stringify([
        'facturac.ao/agt/local/v1',
        location.origin,
        owner.account,
        owner.company,
    ]);
}

export async function platformAvailable(): Promise<boolean> {
    try {
        if (
            !window.isSecureContext ||
            window.top !== window ||
            !window.indexedDB ||
            !window.crypto?.subtle ||
            !navigator.credentials?.get ||
            !window.PublicKeyCredential
                ?.isUserVerifyingPlatformAuthenticatorAvailable
        ) {
            return false;
        }

        const capabilities =
            await PublicKeyCredential.getClientCapabilities?.();

        if (capabilities?.['extension:prf'] === false) {
            return false;
        }

        return await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
    } catch {
        return false;
    }
}

// Each action opens a short transaction. A successful request alone does not mean the transaction committed.
async function storage<T>(
    mode: IDBTransactionMode,
    run: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('facturac-agt-device', 1);
        request.onupgradeneeded = () =>
            request.result.createObjectStore('keys', { keyPath: 'scope' });
        request.onerror = () => reject(new DeviceKeyError(unavailable));
        request.onsuccess = () => {
            const db = request.result;

            try {
                const tx = db.transaction('keys', mode);
                const result = run(tx.objectStore('keys'));
                tx.oncomplete = () => resolve(result.result);
                tx.onabort = () => reject(new DeviceKeyError(unavailable));
            } catch {
                reject(new DeviceKeyError(unavailable));
            } finally {
                db.close();
            }
        };
    });
}

export async function savedKey(
    owner: DeviceAccount,
): Promise<SavedKey | undefined> {
    const id = scope(owner);
    const entry = await storage<SavedKey | undefined>('readonly', (s) =>
        s.get(id),
    );

    if (entry && entry.scope !== id) {
        throw new DeviceKeyError(unavailable);
    }

    return entry;
}

export async function forgetKey(owner: DeviceAccount): Promise<void> {
    await storage('readwrite', (s) => s.delete(scope(owner)));
}

export async function saveKey(
    owner: DeviceAccount,
    entry: SavedKey,
    confirmedFingerprint: string | null,
): Promise<void> {
    if (
        !confirmedFingerprint ||
        entry.scope !== scope(owner) ||
        entry.fingerprint !== confirmedFingerprint ||
        entry.device.extractable
    ) {
        throw new DeviceKeyError(
            'A chave não corresponde à empresa confirmada. Nada foi guardado.',
        );
    }

    await storage('readwrite', (s) => s.add(entry));
}

async function verifiedDevice(
    rp: string,
    ids: string[],
    salt: Uint8Array<ArrayBuffer>,
    challenge: Uint8Array<ArrayBuffer>,
    signal?: AbortSignal,
) {
    if (
        !window.isSecureContext ||
        window.top !== window ||
        rp !== location.hostname ||
        !ids.length ||
        salt.byteLength !== 32 ||
        !ids.every((id) => /^[a-zA-Z0-9_-]{1,1366}$/.test(id))
    ) {
        throw new DeviceKeyError(unavailable);
    }

    const auth = (await navigator.credentials.get({
        signal,
        publicKey: {
            rpId: rp,
            challenge,
            timeout: 60000,
            userVerification: 'required',
            allowCredentials: ids.map((id) => ({
                type: 'public-key',
                id: decode(id),
                transports: ['internal'],
            })),
            extensions: { prf: { eval: { first: salt } } },
        },
    })) as PublicKeyCredential | null;

    if (
        !auth ||
        auth.type !== 'public-key' ||
        auth.authenticatorAttachment !== 'platform' ||
        !ids.includes(auth.id) ||
        encode(auth.rawId) !== auth.id
    ) {
        throw new DeviceKeyError(unavailable);
    }

    const response = auth.response as AuthenticatorAssertionResponse;
    const client = JSON.parse(
        new TextDecoder().decode(response.clientDataJSON),
    );
    const data = new Uint8Array(response.authenticatorData);

    if (
        client.origin !== location.origin ||
        client.type !== 'webauthn.get' ||
        client.crossOrigin === true ||
        client.challenge !== encode(challenge.buffer) ||
        data.length < 37 ||
        (data[32] & 5) !== 5
    ) {
        throw new DeviceKeyError(unavailable);
    }

    // Explicit allowlist. Never serialize the credential or its PRF result into a request.
    const assertion = {
        clientDataJSON: encode(response.clientDataJSON),
        authenticatorData: encode(response.authenticatorData),
        signature: encode(response.signature),
        userHandle: response.userHandle?.byteLength
            ? encode(response.userHandle)
            : null,
    };
    const prf = auth.getClientExtensionResults().prf?.results?.first;

    if (!prf || prf.byteLength !== 32) {
        throw new DeviceKeyError(unavailable);
    }

    const secret = ArrayBuffer.isView(prf)
        ? new Uint8Array(prf.buffer, prf.byteOffset, prf.byteLength)
        : new Uint8Array(prf);

    return { id: auth.id, assertion, prf: secret };
}

function binding(header: Header): Uint8Array<ArrayBuffer> {
    return utf8.encode(
        JSON.stringify([header.scope, header.credential, header.fingerprint]),
    );
}

// A synced passkey is insufficient by itself. The browser profile also holds a non-exportable HKDF key.
async function protection(
    header: Header,
    device: CryptoKey,
    prf: Uint8Array<ArrayBuffer>,
) {
    if (
        device.extractable ||
        device.algorithm.name !== 'HKDF' ||
        header.iv.byteLength !== 12
    ) {
        throw new DeviceKeyError(unavailable);
    }

    const info = binding(header);
    const key = await crypto.subtle.deriveKey(
        { name: 'HKDF', hash: 'SHA-256', salt: prf, info },
        device,
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'unwrapKey'],
    );

    return {
        key,
        algorithm: {
            name: 'AES-GCM',
            iv: header.iv,
            additionalData: info,
            tagLength: 128,
        },
    };
}

export async function protectKey(
    owner: StorageSettings,
    read: () => Promise<{
        bytes: Uint8Array<ArrayBuffer>;
        fingerprint: string;
    }>,
    signal?: AbortSignal,
): Promise<SavedKey> {
    const salt = random(32);
    const verified = await verifiedDevice(
        owner.rp,
        owner.credentials,
        salt,
        random(32),
        signal,
    );
    const seed = random(32);

    try {
        signal?.throwIfAborted();
        const device = await crypto.subtle.importKey(
            'raw',
            seed,
            'HKDF',
            false,
            ['deriveKey'],
        );
        const material = await read();

        try {
            const header = {
                scope: scope(owner),
                credential: verified.id,
                fingerprint: material.fingerprint,
                salt,
                iv: random(12),
            };
            const { key, algorithm } = await protection(
                header,
                device,
                verified.prf,
            );
            const encrypted = await crypto.subtle.encrypt(
                algorithm,
                key,
                material.bytes,
            );

            return { ...header, device, encrypted };
        } finally {
            material.bytes.fill(0);
        }
    } finally {
        seed.fill(0);
        verified.prf.fill(0);
    }
}

export async function unlockForReview(
    owner: DeviceAccount,
    entry: SavedKey,
    review: DeviceReview,
    signal?: AbortSignal,
) {
    const option = review.passkey;

    if (
        !option ||
        entry.scope !== scope(owner) ||
        entry.credential !== option.credential ||
        entry.fingerprint !== option.fingerprint ||
        ![
            'simulation',
            'issue',
            'status',
            'series',
            'inbox',
            'detail',
        ].includes(review.purpose)
    ) {
        throw new DeviceKeyError(
            'A chave guardada não corresponde à autorização actual. Volte a configurar este dispositivo.',
        );
    }

    const challenge = new Uint8Array(
        await crypto.subtle.digest('SHA-256', utf8.encode(review.proof_input)),
    );
    const verified = await verifiedDevice(
        option.rp,
        [entry.credential],
        entry.salt,
        challenge,
        signal,
    );

    try {
        signal?.throwIfAborted();
        const current = await savedKey(owner);

        if (
            !current ||
            current.credential !== entry.credential ||
            encode(current.salt.buffer) !== encode(entry.salt.buffer)
        ) {
            throw new DeviceKeyError(unavailable);
        }

        const { key, algorithm } = await protection(
            entry,
            entry.device,
            verified.prf,
        );
        const signer = await crypto.subtle.unwrapKey(
            'pkcs8',
            entry.encrypted,
            key,
            algorithm,
            { name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' },
            false,
            ['sign'],
        );
        signal?.throwIfAborted();

        return { signer, assertion: verified.assertion };
    } finally {
        verified.prf.fill(0);
    }
}
