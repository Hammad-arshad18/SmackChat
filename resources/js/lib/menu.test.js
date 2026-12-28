import assert from 'node:assert/strict';
import test from 'node:test';
import { moved, orderOf, parts, toSave } from './menu.js';

const links = [{ key: 'today', front: true }, { key: 'leave', front: true }, { key: 'payroll' }, { key: 'people' }];

test('without an order of their own it is the usual one', () => {
    assert.deepEqual(orderOf(links, null), ['today', 'leave', 'more', 'payroll', 'people']);
    assert.deepEqual(orderOf(links, []), orderOf(links, null));
});

test('their own order decides what is shown and what is folded', () => {
    const { front, folded } = parts(links, ['people', 'today', 'more', 'payroll', 'leave']);
    assert.deepEqual([front.map((link) => link.key), folded.map((link) => link.key)], [['people', 'today'], ['payroll', 'leave']]);
});

test('a page that came since is where it usually is, and one that is gone is left out', () => {
    assert.deepEqual(orderOf(links, ['people', 'assets', 'more', 'today']), ['people', 'leave', 'more', 'today', 'payroll']);
});

test('a page that is not here now keeps its place', () => {
    assert.deepEqual(toSave(['people', 'today', 'more'], ['today', 'assets', 'more', 'people']), ['people', 'today', 'assets', 'more']);
    assert.deepEqual(toSave(['today', 'more'], ['assets', 'today', 'more']), ['assets', 'today', 'more']);
    assert.deepEqual(toSave(['today', 'more'], null), ['today', 'more']);
});

test('an entry moves within the list', () => {
    assert.deepEqual(moved(['a', 'b', 'c'], 0, 2), ['b', 'c', 'a']);
    assert.deepEqual(moved(['a', 'b', 'c'], 2, -1), ['c', 'a', 'b']);
});
