import assert from 'node:assert/strict';
import test from 'node:test';
import { averageWorkdayMinutes, dateFromDay, dateFromTime, isoDate, shiftEnd, shiftTotals, timeFromDate } from './time.js';

test('average workday leaves out weekends, holidays, and an open shift', () => {
    const minutes = averageWorkdayMinutes([
        { status: 'completed', work_minutes: 540, non_working_day: false },
        { status: 'completed', work_minutes: 510, non_working_day: false },
        { status: 'completed', work_minutes: 90, non_working_day: true },
        { status: 'completed', work_minutes: 120, holiday_name: 'Founders day' },
        { status: 'open', work_minutes: 40, non_working_day: false },
    ]);

    assert.equal(minutes, 525);
});

test('average workday is zero when every finished shift is an off day', () => {
    assert.equal(averageWorkdayMinutes([
        { status: 'completed', counted_minutes: 200, non_working_day: true },
    ]), 0);
});

test('a day and a clock survive the trip through the date picker', () => {
    ['2026-01-01', '2026-03-29', '1986-12-09', '2028-02-29'].forEach((day) => assert.equal(isoDate(dateFromDay(day)), day));
    ['00:00', '09:05', '23:59'].forEach((clock) => assert.equal(timeFromDate(dateFromTime(clock)), clock));
});

test('a shift waiting for the attendance machine stops at its last punch', () => {
    const now = Date.parse('2026-12-23T17:00:00Z');
    const events = [
        { type: 'check_in', happened_at: '2026-12-23T09:00:00Z' },
        { type: 'break_in', happened_at: '2026-12-23T13:00:00Z' },
        { type: 'break_out', happened_at: '2026-12-23T14:00:00Z' },
    ];
    const worked = (day) => shiftTotals(day.events, shiftEnd(day, now)).workSeconds / 3600;

    assert.equal(worked({ events, hours_pending: true }), 4);
    assert.equal(worked({ events: events.slice(0, 1), hours_pending: true }), 0);
    assert.equal(worked({ events, hours_pending: false }), 7);
});
