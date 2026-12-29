import assert from 'node:assert/strict';
import { createHash, generateKeyPairSync, verify } from 'node:crypto';
import { test } from 'node:test';
import {
    protectKey,
    unlockForReview,
    saveKey,
    forgetKey,
    savedKey,
} from '../resources/js/lib/device-key-store.ts';
import {
    proveTaxpayerKey,
    keyForStorage,
    signDeviceApproval,
} from '../resources/js/lib/taxpayer-key.ts';

const company = { public_id: 'company-test', nif: '5000000099' };
const nonce = 'b'.repeat(64);
const input = [
    { alg: 'RS256', typ: 'JWT' },
    { taxRegistrationNumber: company.nif },
]
    .map((json) => Buffer.from(JSON.stringify(json)).toString('base64url'))
    .join('.');
const pair = generateKeyPairSync('rsa', { modulusLength: 2048 });
const publicText = pair.publicKey.export({ type: 'spki', format: 'pem' });
const privateText = pair.privateKey.export({ type: 'pkcs8', format: 'pem' });
const getChallenge = async () => ({ nonce, signing_input: null });

test('a repeat check needs only the private key and sends no new key material', async () => {
    const result = await proveTaxpayerKey(
        company,
        null,
        privateText,
        false,
        getChallenge,
    );
    assert.equal(result.public_key, null);
    assert.deepEqual(Object.keys(result).sort(), [
        'nonce',
        'proof',
        'public_key',
    ]);
    const input =
        'facturac.ao/agt/taxpayer-key/v1:company-test:5000000099:' + nonce;
    assert.ok(
        verify(
            'sha256',
            Buffer.from(input),
            publicText,
            Buffer.from(result.proof, 'base64'),
        ),
    );
});

test('only the public SPKI and signatures over the bound proof and exact listing payload leave the device', async () => {
    const result = await proveTaxpayerKey(
        company,
        publicText,
        privateText,
        true,
        async () => ({ nonce, signing_input: input }),
    );
    assert.deepEqual(Object.keys(result).sort(), [
        'agt_signature',
        'nonce',
        'proof',
        'public_key',
    ]);
    assert.equal(
        result.public_key,
        pair.publicKey
            .export({ type: 'spki', format: 'der' })
            .toString('base64'),
    );
    assert.equal(result.nonce, nonce);
    const message =
        'facturac.ao/agt/taxpayer-key/v1:company-test:5000000099:' + nonce;
    assert.ok(
        verify(
            'sha256',
            Buffer.from(message),
            publicText,
            Buffer.from(result.proof, 'base64'),
        ),
    );
    assert.ok(
        verify(
            'sha256',
            Buffer.from(input),
            publicText,
            Buffer.from(result.agt_signature, 'base64'),
        ),
    );
    assert.ok(!JSON.stringify(result).includes(privateText.split('\n')[3]));
});

test('portal paste accepts PEM with collapsed newlines, bare base64 and RSA PKCS#1, without signing an AGT query in local mode', async () => {
    for (const [pub, priv] of [
        [publicText.replaceAll('\n', ''), privateText.replaceAll('\n', '')],
        [
            pair.publicKey.export({ type: 'pkcs1', format: 'pem' }),
            pair.privateKey.export({ type: 'pkcs1', format: 'pem' }),
        ],
        [
            pair.publicKey
                .export({ type: 'spki', format: 'der' })
                .toString('base64'),
            pair.privateKey
                .export({ type: 'pkcs8', format: 'der' })
                .toString('base64'),
        ],
    ]) {
        const result = await proveTaxpayerKey(
            company,
            pub,
            priv,
            false,
            getChallenge,
        );
        assert.equal(result.agt_signature, undefined);
        assert.equal(
            result.public_key,
            pair.publicKey
                .export({ type: 'spki', format: 'der' })
                .toString('base64'),
        );
    }
});

test('rejects reversed fields, mismatches, small keys, foreign NIFs and untrusted signing input', async () => {
    const other = generateKeyPairSync('rsa', { modulusLength: 2048 });
    const small = generateKeyPairSync('rsa', { modulusLength: 1024 });
    await assert.rejects(
        proveTaxpayerKey(company, privateText, publicText, false, getChallenge),
        /pública/,
    );
    await assert.rejects(
        proveTaxpayerKey(company, publicText, 'bad', false, getChallenge),
        /privada/,
    );
    await assert.rejects(
        proveTaxpayerKey(
            company,
            publicText,
            other.privateKey.export({ type: 'pkcs8', format: 'pem' }),
            false,
            getChallenge,
        ),
        /não formam/,
    );
    await assert.rejects(
        proveTaxpayerKey(
            company,
            small.publicKey.export({ type: 'spki', format: 'pem' }),
            small.privateKey.export({ type: 'pkcs8', format: 'pem' }),
            false,
            getChallenge,
        ),
        /2 048/,
    );
    await assert.rejects(
        proveTaxpayerKey(
            { ...company, nif: '5000000011' },
            publicText,
            privateText,
            true,
            async () => ({ nonce, signing_input: input }),
        ),
        /NIF/,
    );
    await assert.rejects(
        proveTaxpayerKey(company, publicText, privateText, true, async () => ({
            nonce,
            signing_input: 'other-operation',
        })),
        /NIF/,
    );
});

test('one paste derives the matching public key, then reuses a non-exportable session key for an explicit series request', async () => {
    for (const type of ['pkcs8', 'pkcs1']) {
        let handle;
        const proof = await proveTaxpayerKey(
            company,
            null,
            pair.privateKey.export({ type, format: 'pem' }),
            true,
            async () => ({ nonce, signing_input: input }),
            {
                derivePublic: true,
                onVerified: (key) => {
                    handle = key;
                },
            },
        );
        assert.equal(handle.extractable, false);
        assert.equal(
            proof.public_key,
            pair.publicKey
                .export({ type: 'spki', format: 'der' })
                .toString('base64'),
        );
        const fields = {
            documentType: 'FT',
            establishmentNumber: 'SEDE',
            seriesContingencyIndicator: 'N',
            seriesYear: 2027,
            taxRegistrationNumber: company.nif,
        };
        const review = {
            purpose: 'series',
            year: 2027,
            office: 'SEDE',
            nif: company.nif,
            nonce,
            proof_input:
                'facturac.ao/agt/series/v1:' + nonce + ':' + 'a'.repeat(64),
            listing_input: input,
            signing_input:
                input.split('.')[0] +
                '.' +
                Buffer.from(JSON.stringify(fields)).toString('base64url'),
        };
        const signed = await signDeviceApproval(review, handle);
        assert.deepEqual(Object.keys(signed).sort(), [
            'listing_signature',
            'nonce',
            'proof',
            'signature',
        ]);
        assert.ok(
            verify(
                'sha256',
                Buffer.from(review.signing_input),
                publicText,
                Buffer.from(signed.signature, 'base64'),
            ),
        );
        await assert.rejects(
            signDeviceApproval({ ...review, year: 2026 }, handle),
        );
    }
});
test('a rehearsal produces no AGT signature and an invoice or status cannot be substituted', async () => {
    const review = {
        purpose: 'simulation',
        nonce,
        proof_input:
            'facturac.ao/agt/simulation/v1:' + nonce + ':' + 'a'.repeat(64),
        signing_input: null,
    };
    const signed = await signDeviceApproval(review, privateText);
    assert.deepEqual(Object.keys(signed).sort(), ['nonce', 'proof']);
    assert.ok(
        verify(
            'sha256',
            Buffer.from(review.proof_input),
            publicText,
            Buffer.from(signed.proof, 'base64'),
        ),
    );
    await assert.rejects(
        signDeviceApproval({ ...review, signing_input: input }, privateText),
    );
    const payload = {
        companyName: 'Fábrica',
        customerCountry: 'AO',
        customerTaxID: '5411111111',
        documentDate: '2027-01-01',
        documentNo: 'FT FT27TEST/1',
        documentTotals: { grossTotal: 114, netTotal: 100, taxPayable: 14 },
        documentType: 'FT',
        taxRegistrationNumber: company.nif,
    };
    const invoice = {
        purpose: 'issue',
        nif: company.nif,
        nonce,
        proof_input: 'facturac.ao/agt/issue/v1:' + nonce + ':' + 'b'.repeat(64),
        country: 'AO',
        net: 10000,
        document_type: 'FT',
        gross: 11400,
        tax: 1400,
        series: 'FT27TEST',
        number: payload.documentNo,
        date: payload.documentDate,
        customer: payload.companyName,
        customer_nif: payload.customerTaxID,
        signing_input:
            input.split('.')[0] +
            '.' +
            Buffer.from(JSON.stringify(payload)).toString('base64url'),
    };

    for (const code of ['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND', 'FA']) {
        const series = code + '27TEST';
        const number = code + ' ' + series + '/1';
        const fields = { ...payload, documentNo: number, documentType: code };
        const review = {
            ...invoice,
            series,
            number,
            document_type: code,
            country: 'AO',
            net: 10000,
            signing_input:
                input.split('.')[0] +
                '.' +
                Buffer.from(JSON.stringify(fields)).toString('base64url'),
        };

        if (code === 'FA') {
            await assert.rejects(signDeviceApproval(review, privateText));
            continue;
        }

        const signed = await signDeviceApproval(review, privateText);
        assert.ok(
            verify(
                'sha256',
                Buffer.from(review.signing_input),
                publicText,
                Buffer.from(signed.signature, 'base64'),
            ),
        );

        for (const changed of [
            { document_type: code === 'FR' ? 'TV' : 'FR' },
            { country: 'PT' },
            { net: 9900 },
            { series: 'OTHER' },
        ]) {
            await assert.rejects(
                signDeviceApproval({ ...review, ...changed }, privateText),
            );
        }
    }

    const result = await signDeviceApproval(invoice, privateText);
    assert.ok(
        verify(
            'sha256',
            Buffer.from(invoice.signing_input),
            publicText,
            Buffer.from(result.signature, 'base64'),
        ),
    );

    for (const changed of [
        { series: 'OTHER' },
        { gross: 11600 },
        { country: undefined },
        { net: undefined },
        { document_type: undefined },
        { number: 'FT FT27TEST/2' },
        { customer: 'outro' },
        { nif: '5411111114' },
        { proof_input: review.proof_input },
    ]) {
        await assert.rejects(
            signDeviceApproval({ ...invoice, ...changed }, privateText),
        );
    }

    const status = {
        purpose: 'status',
        nif: company.nif,
        nonce,
        proof_input:
            'facturac.ao/agt/status/v1:' + nonce + ':' + 'd'.repeat(64),
        request: '12345',
        signing_input:
            input.split('.')[0] +
            '.' +
            Buffer.from(
                JSON.stringify({
                    requestID: '12345',
                    taxRegistrationNumber: company.nif,
                }),
            ).toString('base64url'),
    };
    assert.ok((await signDeviceApproval(status, privateText)).signature);
    await assert.rejects(
        signDeviceApproval({ ...status, request: '12346' }, privateText),
    );
});

function virtualDevice(t) {
    const owner = {
        account: 5,
        company: 'company-test',
        rp: 'facturac.test',
        credentials: ['dGVzdA'],
    };
    const origin = 'https://facturac.test';
    const rows = new Map();
    const browser = { isSecureContext: true };
    browser.top = browser;
    const state = { mode: 'verified', prompts: 0, owner };
    const get = async ({ publicKey }) => {
        state.prompts++;
        assert.equal(publicKey.userVerification, 'required');
        assert.equal(publicKey.rpId, owner.rp);
        assert.equal(publicKey.extensions.prf.eval.first.length, 32);
        assert.deepEqual(publicKey.allowCredentials[0].transports, [
            'internal',
        ]);

        if (state.mode === 'cancel') {
            throw new DOMException('cancel', 'NotAllowedError');
        }

        const data = new Uint8Array(37);
        data[32] = state.mode === 'presence' ? 1 : 5;
        const prf = new Uint8Array(32).fill(
            state.mode === 'other secret' ? 2 : 1,
        );

        return {
            id: owner.credentials[0],
            rawId: new TextEncoder().encode('test').buffer,
            type: 'public-key',
            authenticatorAttachment:
                state.mode === 'roaming' ? 'cross-platform' : 'platform',
            response: {
                authenticatorData: data.buffer,
                clientDataJSON: new TextEncoder().encode(
                    JSON.stringify({
                        type: 'webauthn.get',
                        origin,
                        challenge: Buffer.from(publicKey.challenge).toString(
                            'base64url',
                        ),
                    }),
                ).buffer,
                signature: new Uint8Array([5, 6]).buffer,
                userHandle: null,
            },
            getClientExtensionResults: () =>
                state.mode === 'no PRF'
                    ? {}
                    : {
                          prf: {
                              results: {
                                  first:
                                      state.mode === 'view' ? prf : prf.buffer,
                              },
                          },
                      },
        };
    };
    const db = {
        close() {},
        transaction() {
            const tx = {
                objectStore: () => ({
                    add(entry) {
                        assert.equal(rows.has(entry.scope), false);
                        rows.set(entry.scope, structuredClone(entry));

                        return { result: entry.scope };
                    },
                    get(id) {
                        return { result: structuredClone(rows.get(id)) };
                    },
                    delete(id) {
                        rows.delete(id);

                        return { result: undefined };
                    },
                }),
            };
            queueMicrotask(() => tx.oncomplete());

            return tx;
        },
    };
    const fixtures = {
        window: browser,
        location: { origin, hostname: owner.rp },
        navigator: { credentials: { get } },
        indexedDB: {
            open() {
                const request = { result: db };
                queueMicrotask(() => request.onsuccess());

                return request;
            },
        },
    };

    for (const [key, value] of Object.entries(fixtures)) {
        const old = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, { value, configurable: true });
        t.after(() => {
            if (old) {
                Object.defineProperty(globalThis, key, old);
            } else {
                delete globalThis[key];
            }
        });
    }

    return state;
}

const keyHash = createHash('sha256').update(publicText).digest('hex');
const deviceReview = {
    purpose: 'simulation',
    nonce,
    proof_input:
        'facturac.ao/agt/simulation/v1:' + nonce + ':' + 'a'.repeat(64),
    signing_input: null,
    passkey: {
        rp: 'facturac.test',
        credential: 'dGVzdA',
        fingerprint: keyHash,
    },
};

test('a saved key survives a structured clone, requires verification on each use and never sends the PRF result', async (t) => {
    const state = virtualDevice(t);
    const { owner } = state;

    for (const type of ['pkcs8', 'pkcs1']) {
        state.mode = type === 'pkcs8' ? 'view' : 'verified';
        const material = await keyForStorage(
            pair.privateKey.export({ format: 'pem', type }),
        );
        const entry = await protectKey(owner, async () => material);
        assert.ok(material.bytes.every((v) => v === 0));
        assert.equal(entry.fingerprint, keyHash);
        assert.deepEqual(Object.keys(entry).sort(), [
            'credential',
            'device',
            'encrypted',
            'fingerprint',
            'iv',
            'salt',
            'scope',
        ]);
        assert.equal(entry.device.extractable, false);
        await assert.rejects(crypto.subtle.exportKey('raw', entry.device));
        await assert.rejects(saveKey(owner, entry, '0'.repeat(64)));
        assert.equal(await savedKey(owner), undefined);
        await saveKey(owner, entry, keyHash);
        const retrieved = await savedKey(owner);
        assert.equal(await savedKey({ ...owner, account: 9 }), undefined);
        assert.equal(await savedKey({ ...owner, company: 'other' }), undefined);
        const before = state.prompts;

        for (let index = 0; index < 2; index++) {
            const { signer, assertion } = await unlockForReview(
                owner,
                retrieved,
                deviceReview,
            );
            assert.equal(signer.extractable, false);
            assert.deepEqual(signer.usages, ['sign']);
            assert.deepEqual(Object.keys(assertion).sort(), [
                'authenticatorData',
                'clientDataJSON',
                'signature',
                'userHandle',
            ]);
            const client = JSON.parse(
                Buffer.from(assertion.clientDataJSON, 'base64url'),
            );
            assert.equal(
                client.challenge,
                createHash('sha256')
                    .update(deviceReview.proof_input)
                    .digest('base64url'),
            );
            const signed = await signDeviceApproval(deviceReview, signer);
            assert.ok(
                verify(
                    'sha256',
                    Buffer.from(deviceReview.proof_input),
                    publicText,
                    Buffer.from(signed.proof, 'base64'),
                ),
            );
        }

        assert.equal(state.prompts, before + 2);
        await forgetKey(owner);
        assert.equal(await savedKey(owner), undefined);
        await assert.rejects(unlockForReview(owner, retrieved, deviceReview));
    }
});

test('unsupported PRF, cancellation, wrong account, key rotation and altered ciphertext fail closed', async (t) => {
    const state = virtualDevice(t);
    const { owner } = state;
    const seal = () => protectKey(owner, () => keyForStorage(privateText));

    for (const mode of ['cancel', 'presence', 'no PRF', 'roaming']) {
        state.mode = mode;
        await assert.rejects(seal());
        assert.equal(await savedKey(owner), undefined);
    }

    state.mode = 'verified';
    const entry = await seal();
    await saveKey(owner, entry, keyHash);
    const initial = state.prompts;
    await assert.rejects(
        unlockForReview({ ...owner, account: 2 }, entry, deviceReview),
    );
    await assert.rejects(
        unlockForReview(owner, entry, {
            ...deviceReview,
            passkey: { ...deviceReview.passkey, fingerprint: '0'.repeat(64) },
        }),
    );
    assert.equal(state.prompts, initial);

    for (const mode of [
        'cancel',
        'presence',
        'no PRF',
        'roaming',
        'other secret',
    ]) {
        state.mode = mode;
        await assert.rejects(unlockForReview(owner, entry, deviceReview));
    }

    state.mode = 'verified';
    const changed = structuredClone(entry);
    new Uint8Array(changed.encrypted)[2] ^= 1;
    await assert.rejects(unlockForReview(owner, changed, deviceReview));
    const other = await seal();
    await assert.rejects(
        unlockForReview(
            owner,
            { ...entry, device: other.device },
            deviceReview,
        ),
    );
});

test('an additional FT review unlocks the saved key only after device approval and signs the reviewed year and listing', async (t) => {
    const state = virtualDevice(t);
    const { owner } = state;
    const entry = await protectKey(owner, () => keyForStorage(privateText));
    await saveKey(owner, entry, keyHash);
    const fields = {
        documentType: 'FT',
        establishmentNumber: 'SEDE',
        seriesContingencyIndicator: 'N',
        seriesYear: 2026,
        taxRegistrationNumber: company.nif,
    };
    const review = {
        ...deviceReview,
        purpose: 'series',
        year: 2026,
        office: 'SEDE',
        nif: company.nif,
        proof_input:
            'facturac.ao/agt/series/v1:' + nonce + ':' + 'a'.repeat(64),
        listing_input: input,
        signing_input:
            input.split('.')[0] +
            '.' +
            Buffer.from(JSON.stringify(fields)).toString('base64url'),
    };
    state.mode = 'cancel';
    await assert.rejects(unlockForReview(owner, entry, review));
    state.mode = 'verified';
    const { signer, assertion } = await unlockForReview(owner, entry, review);
    const signed = await signDeviceApproval(review, signer);
    assert.equal(
        JSON.parse(Buffer.from(assertion.clientDataJSON, 'base64url'))
            .challenge,
        createHash('sha256').update(review.proof_input).digest('base64url'),
    );

    for (const [message, signature] of [
        [review.proof_input, signed.proof],
        [review.signing_input, signed.signature],
        [input, signed.listing_signature],
    ]) {
        assert.ok(
            verify(
                'sha256',
                Buffer.from(message),
                publicText,
                Buffer.from(signature, 'base64'),
            ),
        );
    }

    await assert.rejects(signDeviceApproval({ ...review, year: 2027 }, signer));

    for (const code of ['FR', 'TV', 'GF', 'RG', 'NC', 'ND', 'FA']) {
        const updated = { ...review, document_type: code };
        await assert.rejects(signDeviceApproval(updated, signer));
        updated.signing_input =
            input.split('.')[0] +
            '.' +
            Buffer.from(
                JSON.stringify({ ...fields, documentType: code }),
            ).toString('base64url');

        if (code === 'FA') {
            await assert.rejects(signDeviceApproval(updated, signer));
        } else {
            const signedType = await signDeviceApproval(updated, signer);
            assert.ok(
                verify(
                    'sha256',
                    Buffer.from(updated.signing_input),
                    publicText,
                    Buffer.from(signedType.signature, 'base64'),
                ),
            );
        }
    }
});

test('inbox signs only a reviewed AGT list page and never an invoice or acceptance', async () => {
    const fields = {
        queryEndDate: '2026-12-28',
        queryStartDate: '2026-12-01',
        requestedPage: 0,
        taxRegistrationNumber: company.nif,
    };
    const encode = (data) =>
        input.split('.')[0] +
        '.' +
        Buffer.from(JSON.stringify(data)).toString('base64url');
    const review = {
        purpose: 'inbox',
        nonce,
        nif: company.nif,
        proof_input: 'facturac.ao/agt/inbox/v1:' + nonce + ':' + 'a'.repeat(64),
        signing_input: encode(fields),
        start: fields.queryStartDate,
        end: fields.queryEndDate,
        direction: 'BOTH',
        page: 0,
    };
    const result = await signDeviceApproval(review, privateText);
    assert.ok(
        verify(
            'sha256',
            Buffer.from(review.signing_input),
            publicText,
            Buffer.from(result.signature, 'base64'),
        ),
    );
    assert.deepEqual(Object.keys(result).sort(), [
        'nonce',
        'proof',
        'signature',
    ]);

    for (const change of [
        { nif: '5000000000' },
        { page: 1 },
        { start: '2026-12-02' },
        { end: '2026-12-20' },
        { direction: 'ACCEPT' },
        { signing_input: encode({ ...fields, customerAcceptance: 'V' }) },
        { signing_input: input },
        { purpose: 'issue' },
    ]) {
        await assert.rejects(
            signDeviceApproval({ ...review, ...change }, privateText),
        );
    }
});

test('only the exact reviewed lookup can be signed as an AGT detail request', async () => {
    const fields = {
        documentNo: 'FT DEMO/3',
        taxRegistrationNumber: company.nif,
    };
    const encode = (data) =>
        input.split('.')[0] +
        '.' +
        Buffer.from(JSON.stringify(data)).toString('base64url');
    const review = {
        purpose: 'detail',
        issuer: '5000000018',
        direction: 'RECEBIDAS',
        nif: company.nif,
        number: fields.documentNo,
        nonce,
        proof_input:
            'facturac.ao/agt/detail/v1:' + nonce + ':' + 'c'.repeat(64),
        signing_input: encode(fields),
    };
    const signed = await signDeviceApproval(review, privateText);
    assert.ok(
        verify(
            'sha256',
            Buffer.from(review.signing_input),
            publicText,
            Buffer.from(signed.signature, 'base64'),
        ),
    );

    const listed = {
        ...review,
        listingDigest: 'a'.repeat(64),
        listing: { documentNo: 'DEMO/3' },
        signing_input: encode({ ...fields, documentNo: 'DEMO/3' }),
    };
    const exact = await signDeviceApproval(listed, privateText);
    assert.ok(
        verify(
            'sha256',
            Buffer.from(listed.signing_input),
            publicText,
            Buffer.from(exact.signature, 'base64'),
        ),
    );

    for (const change of [
        { listingDigest: undefined },
        { listing: undefined },
        {
            listing: { documentNo: 'DEMO/4' },
            signing_input: encode({ ...fields, documentNo: 'DEMO/4' }),
        },
        {
            listing: { documentNo: 'DEMO/03' },
            signing_input: encode({ ...fields, documentNo: 'DEMO/03' }),
        },
        { signing_input: review.signing_input },
    ]) {
        await assert.rejects(
            signDeviceApproval({ ...listed, ...change }, privateText),
        );
    }

    for (const change of [
        { number: 'FT DEMO/4' },
        { direction: 'EMITIDAS' },
        { issuer: company.nif },
        { signing_input: encode({ ...fields, action: 'C' }) },
        { listing_input: input },
        { purpose: 'issue' },
        { purpose: 'inbox' },
    ]) {
        await assert.rejects(
            signDeviceApproval({ ...review, ...change }, privateText),
        );
    }
});
