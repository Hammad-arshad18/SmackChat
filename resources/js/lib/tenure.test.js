import assert from 'node:assert/strict';
import { test } from 'node:test';
import { tenureOf } from './tenure.js';

test('how long someone has been here is counted in whole months', () => {
    assert.equal(tenureOf('2024-06-01', '2026-12-31'), '2 years 6 months');
    assert.equal(tenureOf('2025-12-31', '2026-12-31'), '1 year');
    assert.equal(tenureOf('2026-11-30', '2026-12-31'), '1 month');
    assert.equal(tenureOf('2026-12-15', '2026-12-31'), 'Less than a month');
});

test('a first day still to come, or none, says nothing', () => {
    assert.equal(tenureOf('2027-01-04', '2026-12-31'), '');
    assert.equal(tenureOf(null, '2026-12-31'), '');
});
