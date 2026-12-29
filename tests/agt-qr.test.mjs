import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    agtVerificationUrl,
    invoiceIdentifier,
    readAgtQr,
} from '../resources/js/lib/agt-qr.ts';

const kiosk =
    'https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consultar-fe';
const valid = kiosk + '?emissor=5000000018&document=FT%20TESTE%2F0001';

test('AGT issuer and number remain local identifiers including BI formats and series punctuation', () => {
    assert.deepEqual(readAgtQr(valid), {
        issuer: '5000000018',
        number: 'FT TESTE/0001',
    });
    assert.deepEqual(
        readAgtQr(
            kiosk + '?document=FR%20FT88_002-S.1/100&emissor=000000001LA123',
        ),
        { issuer: '000000001LA123', number: 'FR FT88_002-S.1/100' },
    );
    assert.deepEqual(
        invoiceIdentifier(' 000000001la123 ', ' ft   serie/009 '),
        { issuer: '000000001LA123', number: 'FT SERIE/009' },
    );
});

test('rejects non-AGT codes, ambiguous query data, userinfo, control characters and false NIFs', () => {
    for (const data of [
        'https://other.invalid/',
        'http://example.test?qr=' + valid,
        valid.replace('https:', 'http:'),
        valid.replace('.gov.ao/', '.gov.ao.example.test/'),
        valid.replace('.gov.ao/', '.gov.ao@elsewhere.test/'),
        valid.replace('https://', 'https://a@'),
        valid.replace('consultar-fe', 'consulta'),
        valid.replace('consultar-fe', 'x/../consultar-fe'),
        valid + '&document=FT%20OTHER/4',
        valid + '&emissor=5000000018',
        valid + '#malicious',
        valid + '&extra=bad',
        valid.replace('5000000018', '9999999999'),
        valid.replace('5000000018', '0000000000'),
        valid.replace('5000000018', 'unknown'),
        valid.replace('FT%20', '%0AFT%20'),
        valid.replace('0001', '0'),
        valid.replace('TESTE', '%3Cimage%3E'),
        valid.replace('0001', '4.5'),
        valid.replace('FT%20', ''),
        valid.replace('TESTE', 'X'.repeat(60)),
        valid.replace('document', 'Document'),
    ]) {
        assert.equal(readAgtQr(data), null, data);
    }
});

test('verification uses only the official kiosk and the exact issuer and full document number', () => {
    assert.equal(agtVerificationUrl('5000000018', 'FT TESTE/0001'), valid);

    for (const [issuer, number] of [
        ['5000000018', 'GF GFDEMO/008'],
        ['000000001LA123', 'FR FT88_002-S.1/100'],
    ]) {
        const url = agtVerificationUrl(issuer, number);
        assert.equal(
            url,
            kiosk +
                '?emissor=' +
                issuer +
                '&document=' +
                number.replace(' ', '%20').replace('/', '%2F'),
        );
        assert.deepEqual(readAgtQr(url), { issuer, number });
    }

    for (const [issuer, number] of [
        ['5000000018', 'GFDEMO/8'],
        ['5000000018', 'gf GFDEMO/8'],
        ['5000000018', 'GF  GFDEMO/8'],
        ['5000000018', 'GF GFDEMO/8&emissor=5000000019'],
        ['5000000018', 'GF GFDEMO/8#link'],
        ['5000000018', 'GF GFDEMO/8\n'],
        ['5000000018', valid],
        ['5000000018', 'https://other.invalid'],
        ['5000000018&document=other', 'GF GFDEMO/8'],
        ['9999999999', 'GF GFDEMO/8'],
    ]) {
        assert.equal(agtVerificationUrl(issuer, number), null);
    }
});
