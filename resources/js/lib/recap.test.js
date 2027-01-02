import assert from 'node:assert/strict';
import test from 'node:test';
import { recapAsked, recapDays, recapHas, recapMoments } from './recap.js';

test('a choice is turned into its days', () => {
    assert.deepEqual(recapDays('today', '2027-01-02'), { from: '2027-01-02', to: '2027-01-02' });
    assert.deepEqual(recapDays('yesterday', '2027-01-01'), { from: '2026-12-31', to: '2026-12-31' });
    assert.deepEqual(recapDays('week', '2027-01-02'), { from: '2026-12-27', to: '2027-01-02' });
    assert.deepEqual(recapDays('date', '2027-01-02', '2026-11-05'), { from: '2026-11-05', to: '2026-11-05' });
    assert.equal(recapDays('date', '2027-01-02'), null);
    assert.equal(recapDays('new', '2027-01-02'), null);
});

test('a period before which the conversation went quiet has nothing in it', () => {
    const quiet = (choice) => recapHas(choice, '2027-01-02', '2026-12-26');
    assert.deepEqual(['today', 'yesterday', 'week'].map(quiet), [false, false, false]);
    assert.equal(recapHas('week', '2027-01-02', '2026-12-27'), true);
    assert.equal(recapHas('yesterday', '2027-01-02', '2027-01-02'), true);
    assert.equal(recapHas('today', '2027-01-02', ''), true, 'nobody knows');
    assert.equal(recapHas('new', '2027-01-02', '2026-12-26'), true);
});

test('a day begins and ends by the clock of the device', () => {
    const { from, to } = recapMoments({ from: '2026-12-31', to: '2026-12-31' });
    assert.equal(new Date(from).getTime(), new Date(2026, 11, 31).getTime());
    assert.equal(new Date(to).getTime(), new Date(2027, 0, 1).getTime());
});

test('the period is heard in the words of a request', () => {
    assert.equal(recapAsked('Summarize yesterday'), 'yesterday');
    assert.equal(recapAsked('recap of the last 7 days'), 'week');
    assert.equal(recapAsked('summarize this week'), 'week');
    assert.equal(recapAsked('sum up today please'), 'today');
    assert.equal(recapAsked('summarize what I missed'), 'new');
    assert.equal(recapAsked("Summarize what's new"), 'new');
    assert.equal(recapAsked('catch me up'), 'new');
    assert.equal(recapAsked('Summarize the new pricing discussion'), null);
    assert.equal(recapAsked('Summarize this conversation'), null);
});
