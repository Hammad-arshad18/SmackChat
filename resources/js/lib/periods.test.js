import assert from 'node:assert/strict';
import test from 'node:test';
import { periodDates, periodOf, yearAfter } from './periods.js';

test('spans follow the calendar, over the end of a year too', () => {
    assert.deepEqual(periodDates('month', '2028-02-10'), { from: '2028-02-01', to: '2028-02-29' });
    assert.deepEqual(periodDates('last-month', '2027-01-15'), { from: '2026-12-01', to: '2026-12-31' });
    assert.deepEqual(periodDates('quarter', '2027-01-15'), { from: '2026-11-01', to: '2027-01-31' });
    // A Sunday belongs to the week that began on Monday.
    assert.deepEqual(periodDates('week', '2026-12-27'), { from: '2026-12-21', to: '2026-12-27' });
    assert.deepEqual(periodDates('last-week', '2027-01-01'), { from: '2026-12-21', to: '2026-12-27' });
});

test('a year ends the day before the same date', () => {
    assert.equal(yearAfter('2026-01-01'), '2027-01-01');
    assert.equal(yearAfter('2028-02-29'), '2029-03-01');
});

test('a span is known by its dates', () => {
    assert.equal(periodOf({ from: '2026-12-01', to: '2026-12-31' }, '2026-12-25'), 'month');
    assert.equal(periodOf({ from: '2026-12-02', to: '2026-12-31' }, '2026-12-25'), 'custom');
});
