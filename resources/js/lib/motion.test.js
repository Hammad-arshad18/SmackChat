import assert from 'node:assert/strict';
import { test } from 'node:test';
import { CURVE, TIME, enter, motionMode } from './motion.js';

test('something arrives from below by default and ends where it belongs', () => {
    const { initial, animate, transition } = enter();

    assert.deepEqual(initial, { opacity: 0, y: 8 });
    assert.deepEqual(animate, { opacity: 1, y: 0 });
    assert.deepEqual(transition, { duration: TIME.base, delay: 0, ease: CURVE.out });
});

test('it can come from any side, or only fade', () => {
    assert.deepEqual(enter({ from: 'above', distance: 20 }).initial, { opacity: 0, y: -20 });
    assert.deepEqual(enter({ from: 'left', distance: 8 }).initial, { opacity: 0, x: -8 });
    assert.deepEqual(enter({ from: 'right', distance: 8 }).initial, { opacity: 0, x: 8 });
    assert.deepEqual(enter({ from: 'place' }).initial, { opacity: 0 });
    assert.deepEqual(enter({ from: 'place' }).animate, { opacity: 1 });
});

test('the switch in Settings stops movement, otherwise the device decides', () => {
    assert.equal(motionMode(true), 'always');
    assert.equal(motionMode(false), 'user');
});
