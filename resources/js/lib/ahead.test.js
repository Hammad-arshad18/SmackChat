import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dayAfter, daysBetween, mondaysAhead, placeAhead } from './ahead.js';

test('days are counted over the end of a year', () => {
    assert.equal(daysBetween('2026-12-31', '2027-01-04'), 4);
    assert.equal(dayAfter('2026-12-31', 1), '2027-01-01');
});

test('a stretch has its place in the days ahead, with its last day whole', () => {
    assert.deepEqual(placeAhead({ from: '2027-01-01', until: '2027-01-02' }, '2027-01-01', 20), { left: 0, width: 10 });
    assert.deepEqual(placeAhead({ from: '2026-12-20', until: '2027-01-01' }, '2027-01-01', 20), { left: 0, width: 5 });
    assert.deepEqual(placeAhead({ from: '2027-01-20', until: '2027-02-10' }, '2027-01-01', 20), { left: 95, width: 5 });
    assert.equal(placeAhead({ from: '2027-03-01', until: '2027-03-02' }, '2027-01-01', 20), null);
    assert.equal(placeAhead({ from: '2026-12-01', until: '2026-12-31' }, '2027-01-01', 20), null);
});

test('the Mondays under it', () => {
    // A Thursday, a Monday and a Sunday.
    assert.deepEqual(mondaysAhead('2026-12-31', 15), [4, 11]);
    assert.deepEqual(mondaysAhead('2027-01-04', 10), [0, 7]);
    assert.deepEqual(mondaysAhead('2027-01-03', 5), [1]);
});
