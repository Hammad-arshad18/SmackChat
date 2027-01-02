/**
 * The posts of #timesheets added up. Each is written by `AttendanceService::postTimesheet` when a day is filed,
 * always in the same words, so this reads them back: change both together. No AI reads them: a figure is either
 * in a post or it is not shown.
 */

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const LENGTH = '(?:\\d+h(?: \\d+m)?|\\d+m)';
const ENTRY = new RegExp(`^(.+?) checked out on \\w{3} (\\d{1,2}) (\\w{3})\\. In (\\d{1,2}:\\d{2} [AP]M) · out (\\d{1,2}:\\d{2} [AP]M)\\. Worked (${LENGTH}) with (${LENGTH}) of breaks\\.`, 's');
const OVERTIME = new RegExp(`(${LENGTH}) of that is overtime`);

const minutesOf = (length) => Number(length.match(/(\d+)h/)?.[1] || 0) * 60 + Number(length.match(/(\d+)m/)?.[1] || 0);

/** `8:52 AM` as `08:52`. */
function clockOf(time) {
    const [, hour, minute, half] = time.match(/^(\d+):(\d+) ([AP])M$/);

    return `${String((Number(hour) % 12) + (half === 'P' ? 12 : 0)).padStart(2, '0')}:${minute}`;
}

/** The post has no year: it is the one that puts the day before the post, which can be the year before. */
function dayOf(date, month, postedAt) {
    const posted = new Date(postedAt);
    const at = (year) => new Date(Date.UTC(year, MONTHS.indexOf(month), Number(date)));
    const year = posted.getUTCFullYear();
    // In the east a day has begun before it has in UTC.
    const day = at(year) - posted > 86400000 ? at(year - 1) : at(year);

    return day.toISOString().slice(0, 10);
}

/** What was out of the ordinary that day, in a few words. */
function remarkOf(text) {
    if (text.includes('They were on approved leave that day.')) return 'worked on a day of leave';
    if (text.includes('approved leave for the other half')) return 'had half a day of leave';
    const holiday = text.match(/marks this as a holiday: (.+)\.$/)?.[1];
    if (holiday) return `worked on a holiday, ${holiday}`;

    return text.includes('outside the working week') ? 'worked on a day off' : '';
}

/**
 * One post as figures, or null when it is not one of these. People can write in #timesheets too, so what it says
 * is not enough: only the server writes a post with a `system_type`, and nobody can edit one.
 */
export function readEntry(message) {
    const text = String(message?.text || '').trim();
    const found = message?.system_type === 'attendance' && !message.deleted ? text.match(ENTRY) : null;
    if (!found || !MONTHS.includes(found[3])) return null;
    const [, name, date, month, start, end, worked, breaks] = found;
    const overtime = text.match(OVERTIME)?.[1];

    return {
        id: message.id,
        person: message.user?.id ?? name,
        name: message.user?.name || name,
        day: dayOf(date, month, message.created_at),
        start: clockOf(start),
        end: clockOf(end),
        worked: minutesOf(worked),
        breaks: minutesOf(breaks),
        overtime: overtime ? minutesOf(overtime) : 0,
        outside: text.includes('Some of this shift sat outside'),
        remark: remarkOf(text),
    };
}

const sum = (rows, key) => rows.reduce((total, row) => total + row[key], 0);

/** The same thing on the same day is said once: on a holiday it is true of everyone who came. */
function remarksOf(entries) {
    const said = new Map();
    for (const { name, day, remark } of entries) {
        if (remark) said.set(`${day} ${remark}`, { day, remark, names: [...(said.get(`${day} ${remark}`)?.names || []), name] });
    }

    return [...said.values()].map(({ day, remark, names }) => ({ day, says: `${names.length > 2 ? `${names.length} people` : names.join(' and ')} ${remark}` }));
}

/** Everyone with what they worked between two days, both included. Without days it is all of the posts. */
export function addUpTimesheets(messages, { from = '', to = '' } = {}) {
    // A day that was posted twice counts once, as it was posted last.
    const days = new Map();
    for (const message of messages.toSorted((a, b) => a.id - b.id)) {
        const entry = readEntry(message);
        if (entry && (!from || entry.day >= from) && (!to || entry.day <= to)) days.set(`${entry.person} ${entry.day}`, entry);
    }
    const entries = [...days.values()].sort((a, b) => a.day.localeCompare(b.day) || a.name.localeCompare(b.name));
    const byPerson = new Map();
    for (const entry of entries) byPerson.set(entry.person, [...(byPerson.get(entry.person) || []), entry]);
    const people = [...byPerson.values()].map((rows) => ({
        person: rows[0].person,
        name: rows.at(-1).name,
        days: rows.length,
        start: rows.length === 1 ? rows[0].start : '',
        end: rows.length === 1 ? rows[0].end : '',
        worked: sum(rows, 'worked'),
        breaks: sum(rows, 'breaks'),
        overtime: sum(rows, 'overtime'),
    })).sort((a, b) => a.name.localeCompare(b.name));

    return {
        people,
        oneDay: new Set(entries.map((entry) => entry.day)).size === 1,
        total: { days: entries.length, worked: sum(entries, 'worked'), breaks: sum(entries, 'breaks'), overtime: sum(entries, 'overtime') },
        outside: entries.filter((entry) => entry.outside).length,
        remarks: remarksOf(entries),
    };
}
