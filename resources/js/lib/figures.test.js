import assert from 'node:assert/strict';
import { test } from 'node:test';
import { shareOf } from './figures.js';

test('a share is between nothing and all of it', () => {
    assert.equal(shareOf(5, 20), 0.25);
    assert.equal(shareOf(30, 20), 1);
    assert.equal(shareOf(-2, 20), 0);
    assert.equal(shareOf(3, 0), 0);
    assert.equal(shareOf(3, null), 0);
});
