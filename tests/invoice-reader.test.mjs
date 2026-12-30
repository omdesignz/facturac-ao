import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    extractLines,
    identityCheck,
    minorUnits,
    reviewedPosition,
} from '../resources/js/lib/invoice-lines.ts';

test('Portuguese tables keep the net amount, discount, quantities and grouping spaces separate', () => {
    const lines = extractLines(
        [
            'NIF 5000000000 · FT LOJA/3',
            'Descrição Qtd. Unidade Preço unit. IVA Total',
            'Café torrado 1,5 Kg 100,00 150,00',
            'Papel A4 2 500,00 1 000,00',
            'Transporte 1 H 25,00 14% 25,00',
            'Cabo de rede 10 M 1.250,00 12 500,00 Kz',
            'Total 13 675,00',
            'IVA 14% 1914,50',
            'NIF 5000000000 13 675,00',
        ].join('\n'),
    );
    assert.deepEqual(lines.map(reviewedPosition), [
        {
            name: 'Café torrado',
            type: 'product',
            unit: 'KG',
            quantity: '1.5',
            net_minor: 15000,
        },
        {
            name: 'Papel A4',
            type: 'product',
            unit: 'UN',
            quantity: '2',
            net_minor: 100000,
        },
        {
            name: 'Transporte',
            type: 'service',
            unit: 'H',
            quantity: '1',
            net_minor: 2500,
        },
        {
            name: 'Cabo de rede',
            type: 'product',
            unit: 'M',
            quantity: '10',
            net_minor: 1250000,
        },
    ]);
    const [discounted] = extractLines(
        'Código Artigo Qtd. Preço unit. Desc. Valor Impostos Total\nL33 Embalagem 2 UN 50,00 10,00 90,00 12,60 102,60',
    );
    assert.equal(discounted.name, 'Embalagem');
    assert.equal(discounted.net, '90,00');
});

test('photo text and multi-page tables do not turn totals, percentages or dates into purchases', () => {
    const lines = extractLines(
        '2 UN Caderno A5 120,00 240,00\nComissão mensal 1 UN 120,00 120,00\nSub Total 360,00\nIVA 14% 50,40\nPágina 1 2\nData 11/09/2026\nArtigo Qtd. Total\nÓleo 2 600,00',
    );
    assert.deepEqual(
        lines.map((row) => [row.name, row.quantity, row.net]),
        [
            ['Caderno A5', '2', '240,00'],
            ['Comissão mensal', '1', '120,00'],
            ['Óleo', '2', '600,00'],
        ],
    );
    assert.deepEqual(
        extractLines(
            'Factura FT A/1\nIVA 14 % 100,00\nTotal sem IVA 100,00\nTotal a pagar 114,00',
        ),
        [],
    );
    assert.deepEqual(extractLines('Produto 1 UN -10,00 12,00'), []);
});

test('money is parsed without rounding or inventing a missing or negative amount', () => {
    for (const [amount, expected] of [
        ['1.234,56', 123456],
        ['1,234.56', 123456],
        ['1 234,5', 123450],
        ['0,01', 1],
        ['10', 1000],
        ['9.125', 912500],
        ['150,123', null],
        ['7.00.9', null],
        ['90071992547409.92', null],
        ['', null],
        ['-7', null],
        ['0', null],
    ]) {
        assert.equal(minorUnits(amount), expected, amount);
    }

    const row = {
        name: 'Pão',
        quantity: '0,125',
        net: '100',
        unit: 'kg',
        type: 'product',
    };
    assert.equal(reviewedPosition(row).quantity, '0.125');

    for (const bad of [
        { name: '' },
        { quantity: '0' },
        { quantity: '0,0001' },
        { unit: '<img>' },
        { name: '\u202eab' },
        { type: 'fee' },
        { net: '9.28.12' },
    ]) {
        assert.equal(reviewedPosition({ ...row, ...bad }), null);
    }
});

test('identity warnings distinguish the supplier from the customer', () => {
    const target = { number: 'LOJA/3', type: 'FT', supplier: '5000000018' };
    assert.equal(
        identityCheck(
            'FT LOJA/0003\nNIF do emissor: 5000000018\nCliente NIF 5000000001',
            target,
        ),
        'matched',
    );
    assert.equal(identityCheck('FT LOJA/4', target), 'mismatch');
    assert.equal(
        identityCheck('NIF do fornecedor 5000000001', target),
        'mismatch',
    );
    assert.equal(identityCheck('Cliente NIF 5000000001', target), 'unverified');
    assert.equal(identityCheck('GF LOJA/3', target), 'mismatch');
});

test('operation, item code, rate discount and the three printed taxes remain separate in the fiscal table', () => {
    const lines = extractLines(
        [
            'Tipo Código Descrição Qtd. Preço unit. Desc. Valor Impostos Total',
            'IEC IVA I. Selo',
            'TB PAP-1 Papel A4 2 UN 50,00 10% 90,00 0,00 12,60 0,00 102,60',
            'SIF FIN-1 Operação bancária 1 UN 10,00 0,00 % 10,00 0,00 1,40 0,00 11,40',
            'SG ART-3 Apoio remoto 1 UN 2 500,00 0,00 2 500,00 0,00 350,00 0,00 2 850,00',
        ].join('\n'),
    );
    assert.deepEqual(
        lines.map(({ name, net, type }) => [name, net, type]),
        [
            ['Papel A4', '90,00', 'product'],
            ['Operação bancária', '10,00', 'service'],
            ['Apoio remoto', '2500,00', 'service'],
        ],
    );
});

test('gross columns are replaced by unit subtotals only when all printed amounts and the AGT net agree', () => {
    const table =
        'Descrição Qtd. Preço unit. IVA Total\nPapel A4 2 UN 50,00 14% 114,00\nTransporte 1,5 H 80,00 5% 126,00';
    assert.deepEqual(
        extractLines(table, 22000).map((line) => line.net),
        ['100,00', '120,00'],
    );

    for (const text of [
        table.replace('5%', '14%'),
        table.replace('5%', '—'),
        table.replace('126,00', '126,01'),
    ]) {
        assert.equal(extractLines(text, 22000)[0].net, '114,00');
    }

    assert.equal(extractLines(table, 24000)[0].net, '114,00');
    assert.equal(extractLines(table)[0].net, '114,00');
});
