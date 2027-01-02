import assert from 'node:assert/strict';
import test from 'node:test';
import { amountTicks, dayTicks } from './ticks.js';

test('a day has a tick for every ten minutes, and each says what it was', () => {
    const ticks = dayTicks({ from: 540, to: 660 }, { worked: [[550, 580], [600, 615]], breaks: [[580, 600]], now: 615 });

    assert.equal(ticks.length, 12);
    assert.deepEqual(ticks.map((tick) => tick.kind), ['gone', 'work', 'work', 'work', 'rest', 'rest', 'work', 'work', 'ahead', 'ahead', 'ahead', 'ahead']);
    assert.deepEqual(ticks.filter((tick) => tick.hour).map((tick) => tick.at), [540, 600]);
    assert.deepEqual(ticks.filter((tick) => tick.now).map((tick) => tick.at), [610]);
});

test('a tick that is half break and half work counts as work', () => {
    assert.equal(dayTicks({ from: 0, to: 10 }, { worked: [[0, 5]], breaks: [[5, 10]] })[0].kind, 'work');
});

test('an amount fills its ticks from the left, the last one in part', () => {
    assert.deepEqual(amountTicks(2.5, 4), [1, 1, 0.5, 0]);
    assert.deepEqual(amountTicks(-1, 2), [0, 0]);
    assert.deepEqual(amountTicks(9, 2), [1, 1]);
});

test('a large whole is shared among fewer ticks, and nothing has none', () => {
    const ticks = amountTicks(30, 60, 12);

    assert.equal(ticks.length, 12);
    assert.equal(ticks.reduce((sum, tick) => sum + tick, 0), 6);
    assert.deepEqual(amountTicks(1, 0), []);
});
