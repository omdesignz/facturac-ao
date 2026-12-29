import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isTillUrl, nextRow } from '../resources/js/lib/keyboard.ts';

const row = (ariaCurrent = null) => ({ ariaCurrent });

test('only the till itself keeps the keyboard for its scanners', () => {
    assert.equal(isTillUrl('/ponto-de-venda'), true);
    assert.equal(isTillUrl('/ponto-de-venda/'), true);
    assert.equal(isTillUrl('/ponto-de-venda?caixa=1'), true);
    assert.equal(isTillUrl('/ponto-de-venda/turnos'), false);
    assert.equal(isTillUrl('/ponto-de-venda/turnos?page=2'), false);
    assert.equal(isTillUrl('/documentos'), false);
});

test('j and k walk from the focused row and stop at the ends', () => {
    const rows = [row(), row(), row()];

    assert.equal(nextRow(rows, rows[0], 1), rows[1]);
    assert.equal(nextRow(rows, rows[1], -1), rows[0]);
    assert.equal(nextRow(rows, rows[2], 1), null);
    assert.equal(nextRow(rows, rows[0], -1), null);
});

test('with nothing focused the walk starts from the open row', () => {
    const rows = [row(), row('true'), row()];

    assert.equal(nextRow(rows, null, 1), rows[2]);
    assert.equal(nextRow(rows, null, -1), rows[0]);
});

test('with nothing focused or open, j takes the first row and k the last', () => {
    const rows = [row(), row(), row()];

    assert.equal(nextRow(rows, null, 1), rows[0]);
    assert.equal(nextRow(rows, null, -1), rows[2]);
    assert.equal(nextRow([], null, 1), null);
});

test('row shortcuts skip the hidden responsive layout and disabled rows', async () => {
    const { navigableRows } = await import('../resources/js/lib/keyboard.ts');
    const active = { getClientRects: () => [{}], matches: () => false };
    const invisible = { getClientRects: () => [] };
    const disabled = { getClientRects: () => [{}], matches: () => true };
    const original = globalThis.document;

    try {
        globalThis.document = {
            querySelectorAll: () => [invisible, active, disabled],
        };
        assert.deepEqual(navigableRows(), [active]);
    } finally {
        if (original === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = original;
        }
    }
});

test('only visible menus or dialogs take over the keyboard', async () => {
    const { isPopupOpen, isDialogOpen } =
        await import('../resources/js/lib/keyboard.ts');
    const original = globalThis.document;

    try {
        const overlays = [
            { getClientRects: () => [], closest: () => false },
            { getClientRects: () => [{}], closest: () => true },
        ];
        globalThis.document = { querySelectorAll: () => overlays };
        assert.equal(isPopupOpen(), false);
        assert.equal(isDialogOpen(), false);
        overlays.push({ getClientRects: () => [{}], closest: () => null });
        assert.equal(isPopupOpen(), true);
        assert.equal(isDialogOpen(), true);
    } finally {
        if (original === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = original;
        }
    }
});
