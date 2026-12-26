import assert from 'node:assert/strict';
import test from 'node:test';
import { clampSpot } from './assistant.js';

test('the floating button is always inside the window', () => {
    assert.deepEqual(clampSpot(undefined, 800), { side: 'right', bottom: 116 });
    assert.deepEqual(clampSpot({ side: 'left', bottom: 700 }, 400), { side: 'left', bottom: 324 });
    assert.deepEqual(clampSpot({ side: 'top', bottom: -50 }, 800), { side: 'right', bottom: 16 });
    assert.deepEqual(clampSpot({ side: 'left', bottom: 'x' }, 60), { side: 'left', bottom: 16 });
});
