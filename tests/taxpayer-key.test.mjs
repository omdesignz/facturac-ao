import assert from 'node:assert/strict';
import { generateKeyPairSync, verify } from 'node:crypto';
import { test } from 'node:test';
import {
    proveTaxpayerKey,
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
