import assert from 'node:assert/strict';
import test from 'node:test';
import { assetStatus, eventText, passStatus } from './assets.js';

const out = (expected_on) => ({ status: 'out', comes_back: true, expected_on });

test('a gate pass says how late it is', () => {
    assert.equal(passStatus(out('2026-12-07'), '2026-12-10').label, '3 days late');
    assert.equal(passStatus(out('2026-12-09'), '2026-12-10').label, '1 day late');
    assert.deepEqual(passStatus(out('2026-12-10'), '2026-12-10'), { label: 'Due today', severity: 'warn' });
    assert.equal(passStatus(out('2027-01-01'), '2026-12-31').label, 'Due tomorrow');
    assert.equal(passStatus(out(null), '2026-12-10').label, 'Out');
});

test('a closed gate pass is never late', () => {
    assert.equal(passStatus({ status: 'closed', comes_back: true, expected_on: '2020-01-01' }, '2026-12-10').label, 'Closed');
    assert.equal(passStatus({ status: 'cancelled', comes_back: true, expected_on: '2020-01-01' }, '2026-12-10').label, 'Cancelled');
});

test('an asset that is out says what for', () => {
    assert.equal(assetStatus({ status: 'out', out: { reason: 'repair' } }).label, 'Out for repair');
    assert.equal(assetStatus({ status: 'retired', retired_reason: 'lost' }).label, 'Lost');
    assert.equal(assetStatus({ status: 'stock' }).label, 'In stock');
});

test('the history reads as sentences', () => {
    assert.equal(eventText({ type: 'returned', person: 'Grace', place: 'Dubai' }), 'Returned by Grace to Dubai');
    assert.equal(eventText({ type: 'went_out', place: 'ABC Computers', detail: 'repair' }), 'Left for ABC Computers (repair)');
    assert.equal(eventText({ type: 'came_back', detail: 'not_fixed', place: 'Dubai' }), 'Back from repair, not fixed');
    assert.equal(eventText({ type: 'came_back', detail: 'back', place: null }), 'Back in the office');
});
