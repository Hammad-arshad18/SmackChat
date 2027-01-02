import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clockMinutes, clockText, minutesInZone, minutesOf, workedSpans } from './clock.js';

test('a time is written with two digits, and a day starts again after midnight', () => {
    assert.equal(clockText(9 * 60 + 5), '09:05');
    assert.equal(clockText(1440 + 30), '00:30');
    assert.equal(clockText(-60), '23:00');
});

test('a moment is read by the clock of the company', () => {
    const moment = new Date('2026-12-31T05:30:00Z');

    assert.equal(minutesInZone(moment, 'Asia/Dubai'), 9 * 60 + 30);
    assert.equal(minutesInZone(moment, 'UTC'), 5 * 60 + 30);
    assert.equal(minutesInZone(new Date('2026-12-31T20:15:00Z'), 'Asia/Dubai'), 15);
    assert.equal(minutesInZone(moment, 'No/Such_Zone'), minutesOf(moment));
    assert.equal(clockMinutes('09:30'), 570);
    assert.equal(clockMinutes('18:00:00'), 1080);
    assert.equal(clockMinutes(''), null);
    assert.equal(clockMinutes(undefined), null);
});

test('the stretches worked come from the punches, and a break is not one', () => {
    const punches = [
        { type: 'check_in', at: 535 },
        { type: 'break_in', at: 780 },
        { type: 'break_out', at: 810 },
    ];

    assert.deepEqual(workedSpans(punches, 900), [[535, 780], [810, 900]]);
    assert.deepEqual(workedSpans([...punches, { type: 'check_out', at: 1020 }], 1200), [[535, 780], [810, 1020]]);
    assert.deepEqual(workedSpans([punches[1], punches[0]], 800), [[535, 780]]);
    assert.deepEqual(workedSpans([{ type: 'check_in', at: 535 }], 535), []);
    assert.deepEqual(workedSpans([{ type: 'check_out', at: 600 }], 700), []);
    assert.deepEqual(workedSpans([], 700), []);
});
