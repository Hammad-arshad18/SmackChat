import assert from 'node:assert/strict';
import test from 'node:test';
import { isOver, leaveProgress } from './leave.js';

const row = (with_) => ({ status: 'approved', start_date: '2027-03-04', end_date: '2027-03-09', days: 4, taken_days: 0, ...with_ });

test('a request is followed from asked for to used', () => {
    assert.equal(leaveProgress(row({ status: 'pending' }), '2027-03-01', 'Ada'), 'Ada has not decided yet');
    assert.equal(leaveProgress(row({ status: 'pending' }), '2027-03-01'), 'Not decided yet');
    assert.equal(leaveProgress(row(), '2027-03-01'), 'Starts in 3 days');
    assert.equal(leaveProgress(row(), '2027-03-03'), 'Starts tomorrow');
    assert.equal(leaveProgress(row({ taken_days: 2 }), '2027-03-05'), 'On leave now, 2 of 4 days used');
    assert.equal(leaveProgress(row({ end_date: '2027-03-04', days: 1, taken_days: 1 }), '2027-03-04'), 'On leave today');
    assert.equal(leaveProgress(row(), '2027-03-10'), 'Used');
    assert.equal(leaveProgress(row({ status: 'rejected', decided_by: 'Ada' }), '2027-03-01'), 'By Ada');
});

test('the start is counted in dates, across a year and a clock change', () => {
    assert.equal(leaveProgress(row({ start_date: '2027-01-04', end_date: '2027-01-08' }), '2026-12-31'), 'Starts in 4 days');
    assert.equal(leaveProgress(row({ start_date: '2027-03-29', end_date: '2027-03-30' }), '2027-03-27'), 'Starts in 2 days');
});

test('what is over is what nothing more happens to', () => {
    assert.equal(isOver(row(), '2027-03-09'), false);
    assert.equal(isOver(row(), '2027-03-10'), true);
    assert.equal(isOver(row({ status: 'cancelled' }), '2027-03-01'), true);
    assert.equal(isOver(row({ status: 'pending' }), '2027-03-01'), false);
});
