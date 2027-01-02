import assert from 'node:assert/strict';
import { test } from 'node:test';
import { axisOf, breakSpans, hoursOn, placeOn, stretchOn, whereabouts } from './floor.js';

const office = { start: 540, end: 1020 };

test('the line runs an hour around the office hours, and further for whoever is there', () => {
    assert.deepEqual(axisOf(office, []), { from: 480, to: 1080 });
    assert.deepEqual(axisOf(office, [[415, 700]]), { from: 360, to: 1080 });
    assert.deepEqual(axisOf(office, [[540, 1100]]), { from: 480, to: 1140 });
    assert.deepEqual(axisOf(office, [], 1439), { from: 480, to: 1440 });
});

test('a night never leaves the day', () => {
    assert.deepEqual(axisOf({ start: 0, end: 1440 }, []), { from: 0, to: 1440 });
});

test('a moment and a stretch have their place on it', () => {
    const axis = { from: 480, to: 1080 };

    assert.equal(placeOn(axis, 480), 0);
    assert.equal(placeOn(axis, 780), 50);
    assert.equal(placeOn(axis, 2000), 100);
    assert.deepEqual(stretchOn(axis, [540, 780]), { left: 10, width: 40 });
});

test('the hours under it leave each other room', () => {
    assert.deepEqual(hoursOn({ from: 480, to: 720 }), [8, 9, 10, 11, 12]);
    assert.deepEqual(hoursOn({ from: 480, to: 1080 }, 6), [8, 10, 12, 14, 16, 18]);
});

test('a break runs until work goes on, and one that is running until now', () => {
    const day = [{ type: 'check_in', at: 540 }, { type: 'break_in', at: 720 }, { type: 'break_out', at: 750 }, { type: 'break_in', at: 900 }];

    assert.deepEqual(breakSpans(day, 910), [[720, 750], [900, 910]]);
    assert.deepEqual(breakSpans(day.slice(0, 2), 700), [[720, 720]]);
    assert.deepEqual(breakSpans([...day, { type: 'check_out', at: 930 }], 1000), [[720, 750], [900, 930]]);
    assert.deepEqual(breakSpans([], 600), []);
});

test('someone with half a day of leave who came in is in', () => {
    assert.equal(whereabouts({ row: { check_in_at: 'x' }, leave: { half: 'morning' } }), 'in');
    assert.equal(whereabouts({ row: { check_in_at: null }, leave: { type: 'Sick' } }), 'leave');
    assert.equal(whereabouts({}), 'out');
});
