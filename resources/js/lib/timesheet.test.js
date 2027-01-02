import assert from 'node:assert/strict';
import test from 'node:test';
import { addUpTimesheets, readEntry } from './timesheet.js';

const ada = { id: 1, name: 'Ada Lovelace' };
const lin = { id: 3, name: 'Lin Zhao' };
// As `AttendanceService::postTimesheet` writes them. `TimesheetPostTest` holds the server to the same words.
const post = (id, user, text, created_at) => ({ id, user, text, created_at, system_type: 'attendance' });
const posts = [
    post(10, ada, 'Ada Lovelace checked out on Wed 30 Dec. In 8:52 AM · out 5:22 PM. Worked 8h with 30m of breaks. 30m of that is overtime, past a 7h 30m day. Breaks are not counted. Some of this shift sat outside 09:00–17:00.', '2026-12-30T13:22:00Z'),
    post(11, lin, 'Lin Zhao checked out on Wed 30 Dec. In 12:05 PM · out 5:00 PM. Worked 4h 10m with 45m of breaks.', '2026-12-30T13:00:00Z'),
    post(12, ada, 'Ada Lovelace checked out on Thu 31 Dec. In 9:00 AM · out 5:00 PM. Worked 7h 30m with 30m of breaks.', '2027-01-01T00:04:00Z'),
    post(13, lin, 'Lin Zhao checked out on Fri 1 Jan. In 10:00 AM · out 12:00 PM. Worked 2h with 0m of breaks. 2h of that is overtime on an off day. Breaks are not counted. The office clock marks this as a holiday: New Year.', '2027-01-01T08:00:00Z'),
];

test('a post is read back as figures', () => {
    assert.deepEqual(readEntry(posts[0]), {
        id: 10, person: 1, name: 'Ada Lovelace', day: '2026-12-30', start: '08:52', end: '17:22', worked: 480, breaks: 30, overtime: 30, outside: true, remark: '',
    });
    assert.equal(readEntry(posts[1]).start, '12:05');
    assert.equal(readEntry(posts[2]).day, '2026-12-31', 'filed after midnight, in the next year');
    assert.equal(readEntry(posts[3]).remark, 'worked on a holiday, New Year');
    assert.equal(readEntry({ id: 1, text: 'Who is in today?', user: ada, system_type: 'attendance' }), null);
    assert.equal(readEntry({ ...posts[0], deleted: true }), null);
});

test('one day has the times of each person', () => {
    const day = addUpTimesheets(posts, { from: '2026-12-30', to: '2026-12-30' });
    assert.equal(day.oneDay, true);
    assert.equal(day.outside, 1);
    assert.deepEqual(day.people.map((row) => [row.name, row.start, row.end, row.worked]), [['Ada Lovelace', '08:52', '17:22', 480], ['Lin Zhao', '12:05', '17:00', 250]]);
    assert.deepEqual(day.total, { days: 2, worked: 730, breaks: 75, overtime: 30 });
});

test('several days are added up for each person', () => {
    const week = addUpTimesheets(posts, { from: '2026-12-27', to: '2027-01-02' });
    assert.equal(week.oneDay, false);
    assert.deepEqual(week.people.map((row) => [row.name, row.days, row.worked, row.start]), [['Ada Lovelace', 2, 930, ''], ['Lin Zhao', 2, 370, '']]);
    assert.deepEqual(week.remarks, [{ day: '2027-01-01', says: 'Lin Zhao worked on a holiday, New Year' }]);

    const others = [ada, { id: 4, name: 'Mei Tan' }].map((user, index) => ({ ...posts[3], id: 30 + index, user }));
    assert.deepEqual(addUpTimesheets([...posts, ...others]).remarks.map((row) => row.says), ['3 people worked on a holiday, New Year']);
});

test('a day that was posted again counts once, as it was posted last', () => {
    const again = post(20, lin, 'Lin Zhao checked out on Wed 30 Dec. In 12:05 PM · out 6:00 PM. Worked 5h 10m with 45m of breaks.', '2026-12-30T15:00:00Z');
    const day = addUpTimesheets([again, ...posts], { from: '2026-12-30', to: '2026-12-30' });
    assert.equal(day.total.days, 2);
    assert.equal(day.people.find((row) => row.name === 'Lin Zhao').worked, 310);
});

test('what someone typed in the same words is not counted', () => {
    const typed = { ...post(30, lin, 'Lin Zhao checked out on Wed 30 Dec. In 9:00 AM · out 11:00 PM. Worked 14h with 0m of breaks.', '2026-12-30T20:00:00Z'), system_type: null };
    assert.equal(addUpTimesheets([...posts, typed], { from: '2026-12-30', to: '2026-12-30' }).total.worked, 730);
});

test('nothing posted is nothing added up', () => {
    assert.deepEqual(addUpTimesheets(posts, { from: '2026-12-01', to: '2026-12-01' }).people, []);
});
