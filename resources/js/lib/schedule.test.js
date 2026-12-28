import assert from 'node:assert/strict';
import test from 'node:test';
import { expectedMinutes, nextRamadan } from './schedule.js';

test('the next Ramadan, also while it is on', () => {
    const next = { starts_on: '2027-02-08', ends_on: '2027-03-08' };
    assert.deepEqual(nextRamadan('2026-12-28'), next);
    assert.deepEqual(nextRamadan('2027-02-08'), next);
    assert.deepEqual(nextRamadan('2027-03-08'), next);
    assert.equal(nextRamadan('2027-03-09').starts_on, '2028-01-28');
});

test('the expected day is the open hours without the break', () => {
    assert.equal(expectedMinutes({ work_start: '09:00', work_end: '15:30', break_allowance_minutes: 30 }), 360);
    assert.equal(expectedMinutes({ work_start: '09:00', work_end: '', break_allowance_minutes: 0 }), 0);
    assert.equal(expectedMinutes({ work_start: '15:00', work_end: '09:00', break_allowance_minutes: 0 }), 0);
});
