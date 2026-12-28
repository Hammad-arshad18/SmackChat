import assert from 'node:assert/strict';
import test from 'node:test';
import { blankItem, filledItems, itemsLine, linesOf, stampTime, withItem } from './supplies.js';

test('a request is told in one line', () => {
    const items = [{ name: 'Coffee', quantity: 5 }, { name: 'Sugar', quantity: null }, { name: 'Tea', quantity: 2 }, { name: 'Soap', quantity: 1 }];
    assert.equal(itemsLine(items), 'Coffee × 5, Sugar, Tea × 2 and 1 more');
    assert.equal(itemsLine(items.slice(0, 1)), 'Coffee × 5');
});

test('a usual item fills the first empty line', () => {
    const rows = withItem([blankItem(), { ...blankItem(), name: 'Tea' }], 'Coffee');
    assert.deepEqual(rows.map((row) => row.name), ['Coffee', 'Tea']);
    assert.deepEqual(withItem(rows, 'Sugar').map((row) => row.name), ['Coffee', 'Tea', 'Sugar']);
});

test('empty lines are left out, and one without a name is not', () => {
    assert.deepEqual(filledItems([blankItem(), { ...blankItem(), name: ' Coffee ', remarks: ' ' }, { ...blankItem(), quantity: 3 }]), [
        { name: 'Coffee', quantity: null, urgency: null, remarks: null },
        { name: '', quantity: 3, urgency: null, remarks: null },
    ]);
});

test('the time of a signature is the clock of the company', () => {
    assert.equal(stampTime('2026-12-28T21:05:00+00:00', 'Asia/Dubai'), '29 December 2026, 01:05');
});

test('a typed list has each item once', () => {
    assert.deepEqual(linesOf(' Coffee \n\ncoffee\nTea'), ['Coffee', 'Tea']);
});
