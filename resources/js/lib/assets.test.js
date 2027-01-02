import assert from 'node:assert/strict';
import test from 'node:test';
import { assetStatus, eventText, passStatus, problemEnd, problemsOf } from './assets.js';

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

const first = { ref: 'v1.a', number: 'GP-0001' };
const second = { ref: 'v1.b', number: 'GP-0002' };
/** The server sends the latest first. */
const history = (...events) => events.map((event, index) => ({ id: index + 1, on: `2026-12-0${index + 1}`, by: 'Lin', note: null, pass: null, ...event })).reverse();

test('a problem is followed from the report over its repairs to the end', () => {
    const [problem, ...others] = problemsOf(history(
        { type: 'added' },
        { type: 'problem', note: 'The screen is broken', by: 'Grace' },
        { type: 'went_out', detail: 'repair', place: 'ABC', pass: first },
        { type: 'came_back', detail: 'not_fixed', note: 'No spare part', pass: first },
        { type: 'went_out', detail: 'repair', place: 'XYZ', pass: second },
        { type: 'came_back', detail: 'fixed', note: 'New screen', pass: second },
    ));
    assert.equal(others.length, 0);
    assert.deepEqual([problem.problem, problem.by, problem.on], ['The screen is broken', 'Grace', '2026-12-02']);
    assert.deepEqual(problem.repairs.map((row) => [row.number, row.place, row.back, row.fixed]), [['GP-0001', 'ABC', '2026-12-04', false], ['GP-0002', 'XYZ', '2026-12-06', true]]);
    assert.deepEqual(problem.solved, { on: '2026-12-06', by: 'Lin', note: 'New screen', repair: true });
    assert.equal(problemEnd(problem).label, 'Solved');
});

test('a problem says where it stands', () => {
    const report = { type: 'problem', note: 'Loud' };
    const leaves = { type: 'went_out', detail: 'repair', place: 'ABC', pass: first };
    const ends = (...events) => problemsOf(history(...events)).map((item) => problemEnd(item).label);
    assert.deepEqual(ends(report), ['Open']);
    assert.deepEqual(ends(report, leaves), ['In repair']);
    assert.deepEqual(ends(report, leaves, { type: 'cancelled', pass: first }), ['Open']);
    assert.deepEqual(ends(report, { type: 'retired', detail: 'scrapped' }), ['Not solved']);
    assert.deepEqual(ends(report, { type: 'retired', detail: 'lost' }, { type: 'restored' }), ['Open']);
    assert.deepEqual(ends(report, { type: 'solved' }, { type: 'problem', note: 'Again' }), ['Open', 'Solved']);
    // Taken home is no repair.
    assert.deepEqual(problemsOf(history(report, { ...leaves, detail: 'home' }))[0].repairs, []);
    assert.deepEqual(problemsOf(history(leaves, { type: 'came_back', detail: 'not_fixed', note: 'No part', pass: first })).map((item) => item.problem), ['No part']);
    assert.deepEqual(problemsOf([]), []);
});
