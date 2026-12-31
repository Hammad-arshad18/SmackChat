import assert from 'node:assert/strict';
import test from 'node:test';
import { dayState, nextDate, officeClock, officeMoment } from './attendance.js';
import { punchesOf } from './floor.js';

test('the worst news about a day comes first', () => {
    assert.equal(dayState({ status: 'completed', needs_review: true, missing_checkout: true }).label, 'Needs review');
    assert.equal(dayState({ status: 'completed', missing_checkout: true }).label, 'No check-out');
    assert.equal(dayState({ status: 'completed', provisional: true }).label, 'Out');
    assert.deepEqual(dayState({ status: 'completed' }), { label: 'Complete', tone: 'in' });
    assert.equal(dayState({ status: 'nothing' }).label, 'Not started');
});

test('a clock at the office is the same moment wherever the browser is', () => {
    assert.equal(officeMoment('2026-12-10', '08:49', 'Asia/Dubai'), '2026-12-10T04:49:00.000Z');
    assert.equal(officeClock('2026-12-10T04:49:00Z', 'Asia/Dubai'), '08:49');
    // The night the clocks go forward.
    assert.equal(officeMoment('2026-03-29', '09:00', 'Europe/London'), '2026-03-29T08:00:00.000Z');
    assert.equal(nextDate('2026-12-31'), '2027-01-01');
});

test('a day without its punches has when it began and ended', () => {
    const clock = (iso) => Number(iso.slice(11, 13)) * 60;
    const row = { check_in_at: '2026-12-10T09:00', check_out_at: '2026-12-10T17:00' };

    assert.deepEqual(punchesOf(row, clock), [{ type: 'check_in', at: 540 }, { type: 'check_out', at: 1020 }]);
    assert.deepEqual(punchesOf({ ...row, events: [{ type: 'check_in', happened_at: '2026-12-10T10:00' }] }, clock), [{ type: 'check_in', at: 600 }]);
    assert.deepEqual(punchesOf(null, clock), []);
});
