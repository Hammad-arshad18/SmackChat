import assert from 'node:assert/strict';
import test from 'node:test';
import { dayKind } from './attendance.js';

test('a date has the colour of what it was', () => {
    const work = { working: true, holiday: null };
    const done = { status: 'completed', short_minutes: 0 };

    assert.equal(dayKind({ day: work, row: done }), 'worked');
    assert.equal(dayKind({ day: work, row: { ...done, short_minutes: 60 } }), 'short');
    assert.equal(dayKind({ day: work, row: { status: 'open', short_minutes: 0 } }), 'live');
    assert.equal(dayKind({ day: work, row: { ...done, missing_checkout: true } }), 'unclear');
    assert.equal(dayKind({ day: work, absent: true }), 'absent');
    assert.equal(dayKind({ day: work }), 'empty');
    assert.equal(dayKind({ day: work, leave: { half: null } }), 'leave');
    // Half a day off, and the other half worked, missed, or still to come.
    assert.equal(dayKind({ day: work, leave: { half: 'morning' }, row: done }), 'worked');
    assert.equal(dayKind({ day: work, leave: { half: 'morning' }, absent: true }), 'absent');
    assert.equal(dayKind({ day: work, leave: { half: 'morning' } }), 'leave');
    // Someone came in although nobody had to.
    assert.equal(dayKind({ day: { working: false, holiday: null }, row: done }), 'off');
    assert.equal(dayKind({ day: { working: false, holiday: 'Eid' }, row: done }), 'holiday');
});
