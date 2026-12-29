import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    billingDate,
    canPayOnline,
    paymentPhone,
    planHighlights,
} from '../resources/js/lib/billing.ts';
import {
    costsMoreThanMonthly,
    formatMinor,
    formatMinorWhole,
    formatPrice,
    formatSalesPeriod,
    formatSaving,
    initialPeriod,
    minorToDecimal,
    minorToInputText,
    monthlyDocumentLabel,
    monthlyEquivalentMinor,
    packUnitPrice,
    parseAmount,
    periodOptions,
    priceChipLabel,
    savingPercentage,
    slugFromName,
    splitPastedFeatures,
} from '../resources/js/lib/packages.ts';

const nbsp = ' ';

test('payment numbers accept local or prefixed mobiles and reject ambiguous input', () => {
    assert.equal(paymentPhone('+244 923 456 789'), '923456789');
    assert.equal(paymentPhone(' 923\u00a0456 789 '), '923456789');

    for (const phone of [
        '',
        '823456789',
        '90000000',
        '9000000000',
        '244923456789',
        '+244+244923456789',
        '923-456-789',
        ' 9a3456789 ',
    ]) {
        assert.equal(paymentPhone(phone), null);
    }
});

test('the hosted payment limit is checked against the list price in AOA before the discount', () => {
    const gateway = { available: true, maximum_amount_minor: 950000 };
    const plan = { amount_minor: 950000, currency_code: 'AOA' };
    assert.equal(canPayOnline(gateway, plan), true);
    assert.equal(canPayOnline({ ...gateway, available: false }, plan), false);
    assert.equal(
        canPayOnline(gateway, { ...plan, amount_minor: 950001 }),
        false,
    );
    assert.equal(canPayOnline(gateway, { ...plan, amount_minor: 0 }), false);
    assert.equal(
        canPayOnline(gateway, { ...plan, currency_code: 'USD' }),
        false,
    );
});

test('plan comparisons group only a fully included earlier feature list', () => {
    assert.deepEqual(
        planHighlights(
            ['Facturas', 'Relatórios', 'Compras'],
            ['Compras', 'Facturas'],
        ),
        {
            inherited: ['Compras', 'Facturas'],
            highlights: ['Relatórios'],
        },
    );
    assert.deepEqual(planHighlights(['Compras'], ['Compras', 'Facturas']), {
        inherited: [],
        highlights: ['Compras'],
    });
    assert.deepEqual(planHighlights(['Stock']), {
        inherited: [],
        highlights: ['Stock'],
    });
});

test('billing uses the Luanda calendar across month and year boundaries', () => {
    assert.equal(
        billingDate('2026-12-31T23:01:00Z'),
        billingDate('2027-01-01T04:30:00+01:00'),
    );
    assert.notEqual(
        billingDate('2026-12-31T22:59:00Z'),
        billingDate('2026-12-31T23:00:00Z'),
    );
    assert.equal(billingDate(null), '—');
});

test('unit rates are for display only and never present a rounded or unavailable rate as exact', () => {
    assert.equal(packUnitPrice(150000, 50), '30 Kz');
    assert.equal(packUnitPrice(32500, 3), '≈ 108,33 Kz');
    assert.equal(packUnitPrice(100, 999), '< 0,01 Kz');
    assert.equal(packUnitPrice(200, 0), '—');
});

test('comparison dates use Luanda calendar labels and show a single day once', () => {
    assert.equal(
        formatSalesPeriod({ from: '2026-11-28', to: '2026-11-30' }),
        '28/11/2026 – 30/11/2026',
    );
    assert.equal(
        formatSalesPeriod({ from: '2026-12-01', to: '2026-12-01' }),
        '01/12/2026',
    );
});

test('monthly allowances distinguish one document, a capped plan and an unlimited plan', () => {
    assert.equal(monthlyDocumentLabel(1), '1 documento fiscal por mês');
    assert.equal(monthlyDocumentLabel(500), '500 documentos fiscais por mês');
    assert.equal(monthlyDocumentLabel(null), 'Documentos fiscais ilimitados');
});

test('the monthly equivalent rounds down, like the server', () => {
    assert.equal(monthlyEquivalentMinor(3_500_000, 3), 1_166_666);
    assert.equal(monthlyEquivalentMinor(1_250_000, 1), 1_250_000);
    assert.equal(monthlyEquivalentMinor(10, 12), 0);
    assert.equal(monthlyEquivalentMinor(1_000, 0), 0);
});

// Each case mirrors SubscriptionPackage::savingPercentage(): the saving is
// measured against the monthly price times the months, in whole percent,
// rounded down, and null when nothing is saved.
const savingCases = [
    // [amountMinor, months, monthlyMinor, expected]
    [1_250_000, 1, 1_250_000, null],
    [3_500_000, 3, 1_250_000, 6],
    [3_487_500, 3, 1_250_000, 7],
    [3_750_000, 3, 1_250_000, null],
    [3_800_000, 3, 1_250_000, null],
    [14_000_000, 12, 1_250_000, 6],
    [12_750_000, 12, 1_250_000, 15],
    [7_000_000, 6, 1_250_000, 6],
    // Rounds down: 14.9999% is 14.
    [1_276_500, 1, 1_500_000, 14],
    // A saving under 1% is null on the server.
    [14_900_000, 1, 15_000_000, null],
    [29_850_000, 2, 15_000_000, null],
    [1_195_000, 12, 100_000, null],
    // No monthly price to compare with.
    [3_500_000, 3, null, null],
    [3_500_000, 3, 0, null],
];

test('the saving matches the server rule', () => {
    for (const [amount, months, monthly, expected] of savingCases) {
        assert.equal(
            savingPercentage(amount, months, monthly),
            expected,
            `${amount} for ${months} months against ${monthly}`,
        );
    }
});

test('a saving is never negative; a dearer period is flagged separately', () => {
    assert.equal(savingPercentage(5_000_000, 3, 1_250_000), null);
    assert.equal(costsMoreThanMonthly(5_000_000, 3, 1_250_000), true);
    assert.equal(costsMoreThanMonthly(3_750_000, 3, 1_250_000), false);
    assert.equal(costsMoreThanMonthly(3_000_000, 3, 1_250_000), false);
    assert.equal(costsMoreThanMonthly(3_000_000, 3, null), false);
});

test('a price is read the way it is typed in Portuguese', () => {
    const cases = [
        ['12500', 1_250_000, '12500.00'],
        ['12 500', 1_250_000, '12500.00'],
        [`12${nbsp}500`, 1_250_000, '12500.00'],
        ['12.500', 1_250_000, '12500.00'],
        ['12.500,50', 1_250_050, '12500.50'],
        ['12500,5', 1_250_050, '12500.50'],
        ['12500,05', 1_250_005, '12500.05'],
        ['12500.5', 1_250_050, '12500.50'],
        ['12500.50', 1_250_050, '12500.50'],
        ['1.234.567', 123_456_700, '1234567.00'],
        ['0,99', 99, '0.99'],
        ['0', 0, '0.00'],
        ['007', 700, '7.00'],
        ['9999999999,99', 999_999_999_999, '9999999999.99'],
    ];

    for (const [text, minor, decimal] of cases) {
        assert.deepEqual(parseAmount(text), { minor, decimal }, text);
    }
});

test('anything that is not a price is refused', () => {
    for (const text of [
        '',
        '   ',
        'abc',
        '12a',
        '-5',
        '+5',
        '12,345',
        '12,5,0',
        '12,5.0',
        '1.2.3',
        '1234.5678',
        '.5',
        ',5',
        '12 5',
        '10000000000',
        '9999999999,991',
    ]) {
        // «12 5» is «125» once spaces go, so it is the only one that parses.
        if (text === '12 5') {
            assert.deepEqual(parseAmount(text), {
                minor: 12_500,
                decimal: '125.00',
            });
            continue;
        }

        assert.equal(parseAmount(text), null, JSON.stringify(text));
    }
});

test('minor units go back to the decimal string the server accepts', () => {
    assert.equal(minorToDecimal(1_250_000), '12500.00');
    assert.equal(minorToDecimal(5), '0.05');
    assert.equal(minorToDecimal(1_250_050), '12500.50');
});

test('a price is grouped in threes and shows cêntimos only when present', () => {
    assert.equal(formatMinor(1_250_000), `12${nbsp}500`);
    assert.equal(formatMinor(1_250_050), `12${nbsp}500,50`);
    assert.equal(formatMinor(99), '0,99');
    assert.equal(formatMinor(0), '0');
    assert.equal(
        formatMinor(100_000_000_000),
        `1${nbsp}000${nbsp}000${nbsp}000`,
    );
    assert.equal(formatPrice(1_250_000, 'Kz'), `12${nbsp}500${nbsp}Kz`);
    assert.equal(formatSaving(7), '−7%');
});

test('a monthly equivalent is written in whole kwanzas, rounded like the pages', () => {
    assert.equal(formatMinorWhole(1_166_666), `11${nbsp}667`);
    assert.equal(formatMinorWhole(1_166_649), `11${nbsp}666`);
    assert.equal(formatMinorWhole(1_250_000), `12${nbsp}500`);
    assert.equal(formatMinorWhole(49), '0');
});

test('a price goes back into its field in the form it is typed', () => {
    assert.equal(minorToInputText(1_250_000), '12500');
    assert.equal(minorToInputText(1_250_050), '12500,50');
    assert.equal(minorToInputText(5), '0,05');
    assert.deepEqual(parseAmount(minorToInputText(1_250_050)), {
        minor: 1_250_050,
        decimal: '12500.50',
    });
});

test('a chip names the period, the price and the saving', () => {
    const base = { currency: 'Kz', monthlyAmountMinor: 1_250_000 };

    assert.equal(
        priceChipLabel({
            ...base,
            intervalLabel: 'Mensal',
            amountMinor: 1_250_000,
            months: 1,
        }),
        `Mensal 12${nbsp}500${nbsp}Kz`,
    );
    assert.equal(
        priceChipLabel({
            ...base,
            intervalLabel: 'Trimestral',
            amountMinor: 3_487_500,
            months: 3,
        }),
        `Trimestral 34${nbsp}875${nbsp}Kz · −7%`,
    );
    assert.equal(
        priceChipLabel({
            ...base,
            intervalLabel: 'Anual',
            amountMinor: 20_000_000,
            months: 12,
        }),
        `Anual 200${nbsp}000${nbsp}Kz`,
    );
    assert.equal(
        priceChipLabel({
            intervalLabel: 'Anual',
            amountMinor: 20_000_000,
            months: 12,
            currency: 'Kz',
            monthlyAmountMinor: null,
        }),
        `Anual 200${nbsp}000${nbsp}Kz`,
    );
});

test('a code is suggested from the name', () => {
    assert.equal(slugFromName('Profissional'), 'profissional');
    assert.equal(slugFromName('  Pequena Empresa  '), 'pequena-empresa');
    assert.equal(slugFromName('Ação & Gestão (PME)'), 'acao-gestao-pme');
    assert.equal(slugFromName('Básico — 2026'), 'basico-2026');
    assert.equal(slugFromName('---'), '');
    assert.equal(slugFromName(''), '');

    const long = slugFromName('a'.repeat(47) + ' bcd');

    assert.equal(long.length <= 48, true);
    assert.equal(long.endsWith('-'), false);
    assert.match(slugFromName('Já está'), /^[a-z0-9]+(?:-[a-z0-9]+)*$/);
});

test('pasted text becomes one feature per line', () => {
    assert.deepEqual(splitPastedFeatures('Facturas ilimitadas'), [
        'Facturas ilimitadas',
    ]);
    assert.deepEqual(
        splitPastedFeatures(
            'Facturas ilimitadas\nSAF-T mensal\r\n\r\n  Suporte  ',
        ),
        ['Facturas ilimitadas', 'SAF-T mensal', 'Suporte'],
    );
    assert.deepEqual(
        splitPastedFeatures('- Um\n• Dois\n* Três\n1. Quatro\n2) Cinco'),
        ['Um', 'Dois', 'Três', 'Quatro', 'Cinco'],
    );
    // A hyphen inside a line, or a number that is part of the text, stays.
    assert.deepEqual(splitPastedFeatures('10 utilizadores\nPós-venda'), [
        '10 utilizadores',
        'Pós-venda',
    ]);
    assert.deepEqual(splitPastedFeatures('\n \n'), []);
});

const row = (interval, interval_label, months, saving_percentage) => ({
    interval,
    interval_label,
    months,
    saving_percentage,
});

test('only the periods that exist are offered, shortest first, with the best saving', () => {
    const options = periodOptions([
        row('annual', 'Anual', 12, 15),
        row('monthly', 'Mensal', 1, null),
        row('annual', 'Anual', 12, 20),
        row('quarterly', 'Trimestral', 3, 7),
        row('quarterly', 'Trimestral', 3, null),
        row('monthly', 'Mensal', 1, null),
    ]);

    assert.deepEqual(options, [
        { value: 'monthly', label: 'Mensal', months: 1, saving: null },
        { value: 'quarterly', label: 'Trimestral', months: 3, saving: 7 },
        { value: 'annual', label: 'Anual', months: 12, saving: 20 },
    ]);
    assert.deepEqual(periodOptions([]), []);
});

test('the switch starts on what is paid today, else monthly, else the first', () => {
    const all = periodOptions([
        row('monthly', 'Mensal', 1, null),
        row('annual', 'Anual', 12, 10),
    ]);
    const noMonthly = periodOptions([
        row('semiannual', 'Semestral', 6, 5),
        row('annual', 'Anual', 12, 10),
    ]);

    assert.equal(initialPeriod(all, 'annual'), 'annual');
    assert.equal(initialPeriod(all, null), 'monthly');
    assert.equal(initialPeriod(all, 'quarterly'), 'monthly');
    assert.equal(initialPeriod(noMonthly, 'monthly'), 'semiannual');
    assert.equal(initialPeriod(noMonthly, null), 'semiannual');
    assert.equal(initialPeriod([], 'monthly'), null);
});
