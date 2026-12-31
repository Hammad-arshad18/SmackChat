import assert from 'node:assert/strict';
import { test } from 'node:test';
import { SAMPLE_DAY, angleOf, arcPath, clockMinutes, clockText, dayOf, daySpans, dayState, minutesInZone, minutesOf, pointAt, spanText, workedBy, workedSpans } from './dayDial.js';

test('noon is at the top and midnight at the bottom', () => {
    assert.equal(angleOf(12 * 60), 0);
    assert.equal(angleOf(0), -180);
    assert.equal(angleOf(18 * 60), 90);
    assert.deepEqual(pointAt(12 * 60, 100, 200), { x: 200, y: 100 });
    assert.deepEqual(pointAt(18 * 60, 100, 200), { x: 300, y: 200 });
    assert.deepEqual(pointAt(0, 100, 200), { x: 200, y: 300 });
    assert.deepEqual(pointAt(6 * 60, 100, 200), { x: 100, y: 200 });
});

test('an arc goes clockwise and knows when it is the long way round', () => {
    assert.equal(arcPath(6 * 60, 18 * 60, 100, 200), 'M 100 200 A 100 100 0 0 1 300 200');
    assert.match(arcPath(6 * 60, 20 * 60, 100, 200), /A 100 100 0 1 1 /);
    assert.equal(arcPath(600, 600, 100, 200), '');
    assert.equal(arcPath(700, 600, 100, 200), '');
});

test('times and spans are written the short way', () => {
    assert.equal(clockText(9 * 60 + 5), '09:05');
    assert.equal(clockText(0), '00:00');
    assert.equal(clockText(1440 + 61.7), '01:01');
    assert.equal(spanText(45), '45m');
    assert.equal(spanText(120), '2h');
    assert.equal(spanText(208), '3h 28m');
    assert.equal(minutesOf(new Date(2026, 11, 31, 14, 32)), 14 * 60 + 32);
});

test('the break is not counted as work', () => {
    assert.equal(workedBy(8 * 60, SAMPLE_DAY), 0);
    assert.equal(workedBy(12 * 60 + 30, SAMPLE_DAY), 208);
    assert.equal(workedBy(13 * 60 + 30, SAMPLE_DAY), 238);
    assert.equal(workedBy(15 * 60, SAMPLE_DAY), 298);
    assert.equal(workedBy(23 * 60, SAMPLE_DAY), 7 * 60 + 2);
});

test('the dial says where the day is', () => {
    assert.deepEqual(dayState(8 * 60, SAMPLE_DAY), { key: 'before', text: 'Starts in 1h 2m' });
    assert.deepEqual(dayState(12 * 60 + 30, SAMPLE_DAY), { key: 'working', text: '3h 28m into the day' });
    assert.deepEqual(dayState(13 * 60 + 10, SAMPLE_DAY), { key: 'break', text: 'On a break' });
    assert.deepEqual(dayState(20 * 60, SAMPLE_DAY), { key: 'filed', text: 'Day filed, 7h 2m' });
});

test('the example adds up to what its last line says', () => {
    const last = SAMPLE_DAY.events.at(-1);

    assert.equal(last.at, SAMPLE_DAY.end);
    assert.match(last.text, new RegExp(spanText(workedBy(SAMPLE_DAY.end, SAMPLE_DAY))));
    assert.deepEqual([...SAMPLE_DAY.events].sort((a, b) => a.at - b.at), SAMPLE_DAY.events);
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

test('the arcs of a real day are its office hours and what was worked', () => {
    const day = dayOf({ start: 540, end: 1080, now: 700, punches: [{ type: 'check_in', at: 535 }] });

    assert.deepEqual(day.events, [{ at: 535 }]);
    assert.deepEqual(daySpans(day, 700), { planned: [[540, 1080]], done: [[535, 700]] });
    assert.deepEqual(daySpans(dayOf({ start: null, end: null, now: 700 }), 700), { planned: [], done: [] });
});

test('the arcs of the example leave the break out and stop at now', () => {
    assert.deepEqual(daySpans(SAMPLE_DAY, 12 * 60), {
        planned: [[542, 780], [840, 1024]],
        done: [[542, 720]],
    });
    assert.deepEqual(daySpans(SAMPLE_DAY, 8 * 60).done, []);
});
