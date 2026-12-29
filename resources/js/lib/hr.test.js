import assert from 'node:assert/strict';
import test from 'node:test';
import { daysFrom, daysLeft, hrTabs, letterFile, lostIn, marksOf, stepsOf } from './hr.js';

const tabs = (features, permissions) => hrTabs((feature) => features.includes(feature), (permission) => permissions.includes(permission)).map((tab) => tab.value);

test('a tab shows when its part is on and the person may see it', () => {
    const all = ['dashboard', 'reminders', 'letters', 'offboarding', 'gratuity'];
    assert.deepEqual(tabs(all, []), ['letters']);
    assert.deepEqual(tabs(all, ['employees.view']), ['expiries', 'letters', 'leaving']);
    assert.deepEqual(tabs(['gratuity'], ['employees.view', 'hr.dashboard']), []);
    assert.deepEqual(tabs([], ['hr.dashboard', 'employees.view', 'payroll.view']), []);
});

test('the days to remind on are read from what was typed', () => {
    assert.deepEqual(daysFrom('30, 90 60,30'), [90, 60, 30]);
    assert.equal(daysFrom('90, soon'), null);
    assert.equal(daysFrom('0'), null);
    assert.equal(daysFrom('400'), null);
    assert.equal(daysFrom('  '), null);
});

test('how soon something expires is said in words', () => {
    assert.equal(daysLeft(-3).label, 'Expired 3 days ago');
    assert.equal(daysLeft(0).severity, 'danger');
    assert.equal(daysLeft(30).severity, 'warn');
    assert.equal(daysLeft(31).severity, 'secondary');
});

test('a letter number makes a safe file name', () => {
    assert.equal(letterFile('NW/HR/7'), 'NW-HR-7.pdf');
    assert.equal(letterFile(null), 'letter.pdf');
});

test('a department shows a mark for each person', () => {
    assert.deepEqual(marksOf({ count: 4, here: 2, away: 1 }), ['here', 'here', 'away', '']);
    assert.deepEqual(marksOf({ count: 2, here: null, away: 0 }), ['known', 'known']);
    assert.deepEqual(marksOf({ count: 1, here: 1, away: 1 }), ['here']);
    // One of many who came in is still seen.
    assert.deepEqual(marksOf({ count: 30, here: 1, away: 0 }, 10), ['here', '', '']);
});

test('the headcount steps up and down, and is level when nothing changed', () => {
    assert.equal(stepsOf([5, 5]).path, 'M0 20.00H60.00V20.00H120.00');
    assert.equal(stepsOf([5, 7]).path, 'M0 34.00H60.00V6.00H120.00');
});

test('figures and places that an AI dropped are named', () => {
    const before = 'Dear {name}, you earn AED 5,100.00 since 3 February 2020. Passport N12.';
    assert.deepEqual(lostIn(before, 'Dear {name}, you earn AED 5,100.00 since 3 February 2020. Passport N12.'), []);
    assert.deepEqual(lostIn(before, 'Dear Wade, you earn AED 5,000.00 since 3 February 2020.'), ['{name}', '5,100.00', 'N12']);
});
