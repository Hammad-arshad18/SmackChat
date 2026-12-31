import assert from 'node:assert/strict';
import { test } from 'node:test';
import { CURVE, TIME, enter, motionMode, staggerDelay } from './motion.js';

test('something arrives from below by default and ends where it belongs', () => {
    const { initial, animate, transition } = enter();

    assert.deepEqual(initial, { opacity: 0, y: 12 });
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

test('a long list does not wait longer than the limit', () => {
    assert.equal(staggerDelay(0), 0);
    assert.equal(staggerDelay(2), 0.1);
    assert.equal(staggerDelay(200), 0.4);
    assert.equal(staggerDelay(3, { start: 0.2, step: 0.1, most: 1 }), 0.5);
    assert.equal(staggerDelay(-4), 0);
});

test('the switch in Settings stops movement, otherwise the device decides', () => {
    assert.equal(motionMode(true), 'always');
    assert.equal(motionMode(false), 'user');
});
