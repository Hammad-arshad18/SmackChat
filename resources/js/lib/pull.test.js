import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isSideways, pullOf } from './pull.js';

test('a pull follows the finger, holds back, and never goes past its end', () => {
    assert.equal(pullOf(0, 80), 0);
    assert.ok(pullOf(10, 80) > 5 && pullOf(10, 80) < 10);
    assert.ok(pullOf(200, 80) > pullOf(100, 80));
    assert.ok(pullOf(5000, 80) < 80);
    assert.equal(pullOf(-40, 80), -pullOf(40, 80));
    assert.equal(pullOf(40, 0), 0);
});

test('a scroll is not a swipe', () => {
    assert.equal(isSideways(30, 5), true);
    assert.equal(isSideways(-30, 5), true);
    assert.equal(isSideways(30, 25), false);
    assert.equal(isSideways(6, 0), false);
});
