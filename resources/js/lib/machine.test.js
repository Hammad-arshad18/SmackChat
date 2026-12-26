import assert from 'node:assert/strict';
import test from 'node:test';
import { changeLabel, changeText, isOpen } from './machine.js';

test('a change is waiting until BioTime has answered', () => {
    for (const status of ['waiting', 'sent']) {
        assert.equal(isOpen({ status }), true);
        assert.equal(changeLabel({ type: 'block', status }).text, 'Waiting');
        assert.match(changeText({ type: 'block', status }), /block them/);
    }
    assert.equal(changeLabel({ type: 'block', status: 'done' }).text, 'Blocked in BioTime');
});

test('a failure says why, also one this version does not know', () => {
    assert.match(changeText({ type: 'block', status: 'failed', error: 'no_area' }), /Not Authorized/);
    assert.equal(changeText({ type: 'block', status: 'failed', error: 'something_new' }), 'BioTime could not make this change.');
    assert.equal(changeLabel({ type: 'create', status: 'failed' }).text, 'Not added');
});
