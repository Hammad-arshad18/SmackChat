import assert from 'node:assert/strict';
import test from 'node:test';
import { WELCOME, welcomeDue } from './welcome.js';

test('everyone is welcomed once to a version', () => {
    assert.equal(welcomeDue({ welcome_seen: 0 }), true);
    assert.equal(welcomeDue({ welcome_seen: WELCOME - 1 }), true);
    assert.equal(welcomeDue({ welcome_seen: WELCOME }), false);
    assert.equal(welcomeDue({ welcome_seen: WELCOME + 1 }), false);
});

test('it does not stand before a call, or come from a server that does not know it', () => {
    assert.equal(welcomeDue({ welcome_seen: 0 }, { call: '12' }), false);
    assert.equal(welcomeDue({}), false);
    assert.equal(welcomeDue(null), false);
});
