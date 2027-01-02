import assert from 'node:assert/strict';
import test from 'node:test';
import { pageAt, turned, zoomStep } from './zoom.js';

test('a step goes to the next size, also from a fitted one', () => {
    assert.equal(zoomStep(1, 1), 1.25);
    assert.equal(zoomStep(1, -1), 0.75);
    assert.equal(zoomStep(1.13, 1), 1.25);
    assert.equal(zoomStep(1.13, -1), 1);
    assert.equal(zoomStep(4, 1), 4);
    assert.equal(zoomStep(0.2, -1), 0.25);
});

test('the page one reads is the one at a third of the window', () => {
    const tops = [0, 1000, 2000];
    assert.equal(pageAt(tops, 0, 900), 1);
    assert.equal(pageAt(tops, 650, 900), 1);
    assert.equal(pageAt(tops, 750, 900), 2);
    assert.equal(pageAt(tops, 2100, 900), 3);
    assert.equal(pageAt([0], 0, 900), 1);
});

test('a quarter turn swaps the sides', () => {
    assert.deepEqual(turned(3, 2, 90), [2, 3]);
    assert.deepEqual(turned(3, 2, 180), [3, 2]);
});
