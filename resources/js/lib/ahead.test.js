import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dayAfter } from './ahead.js';

test('days are counted over the end of a year', () => {
    assert.equal(dayAfter('2026-12-31', 1), '2027-01-01');
    assert.equal(dayAfter('2027-01-03', -6), '2026-12-28');
});
