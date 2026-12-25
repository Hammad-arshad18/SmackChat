import assert from 'node:assert/strict';
import test from 'node:test';
import { averageWorkdayMinutes, dateFromDay, dateFromTime, isAttendanceOffDay, isoDate, timeFromDate } from './time.js';

test('average workday leaves out weekends, holidays, leave, and an open shift', () => {
    const minutes = averageWorkdayMinutes([
        { status: 'completed', work_minutes: 540, non_working_day: false },
        { status: 'completed', work_minutes: 510, non_working_day: false },
        { status: 'completed', work_minutes: 90, non_working_day: true },
        { status: 'completed', work_minutes: 120, holiday_name: 'Founders day' },
        { status: 'completed', work_minutes: 60, leave: { type: 'Annual', half: null } },
        { status: 'completed', work_minutes: 240, leave: { type: 'Annual', half: 'morning' } },
        { status: 'open', work_minutes: 40, non_working_day: false },
    ]);

    assert.equal(minutes, 525);
});

test('average workday is zero when every finished shift is an off day', () => {
    assert.equal(averageWorkdayMinutes([
        { status: 'completed', counted_minutes: 200, non_working_day: true },
    ]), 0);
});

test('only a full day of leave makes the whole day off', () => {
    assert.equal(isAttendanceOffDay({ leave: { type: 'Annual', half: null } }), true);
    assert.equal(isAttendanceOffDay({ leave: { type: 'Annual', half: 'morning' } }), false);
    assert.equal(isAttendanceOffDay({ leave: null }), false);
});

test('a day and a clock survive the trip through the date picker', () => {
    ['2026-01-01', '2026-03-29', '1986-12-09', '2028-02-29'].forEach((day) => assert.equal(isoDate(dateFromDay(day)), day));
    ['00:00', '09:05', '23:59'].forEach((clock) => assert.equal(timeFromDate(dateFromTime(clock)), clock));
});
