import assert from 'node:assert/strict';
import test from 'node:test';
import { stillFollows } from './scroll.js';

test('scrolling up stops following, also close to the end', () => {
    assert.equal(stillFollows({ following: true, top: 67, before: 73, below: 6 }), false);
    // In a short conversation the top is less than 80 points from the end.
    assert.equal(stillFollows({ following: true, top: 13, before: 19, below: 60 }), false);
});

test('a message that makes the list longer does not stop it', () => {
    assert.equal(stillFollows({ following: true, top: 73, before: 73, below: 240 }), true);
    assert.equal(stillFollows({ following: true, top: 120, before: 73, below: 193 }), true);
});

test('only reaching the end starts it again', () => {
    assert.equal(stillFollows({ following: false, top: 40, before: 20, below: 33 }), false);
    assert.equal(stillFollows({ following: false, top: 72.5, before: 60, below: 0.5 }), true);
});
