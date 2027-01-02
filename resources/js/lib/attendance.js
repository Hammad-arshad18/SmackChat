/** What the pages of attendance say about a day, and the clock of the office. */

/** Where a day stands, worst news first. `tone` is for UiState. */
export function dayState(row) {
    if (row.needs_review) return { label: 'Needs review', tone: 'warn' };
    if (row.missing_checkout) return { label: 'No check-out', tone: 'danger' };
    if (row.status === 'completed' && row.provisional) return { label: 'Out', tone: 'off' };
    if (row.status === 'completed') return row.short_minutes ? { label: 'Short day', tone: 'warn' } : { label: 'Complete', tone: 'in' };
    if (row.status === 'on_break') return { label: 'On break', tone: 'warn' };
    if (row.status === 'open') return { label: 'Open', tone: 'in' };

    return { label: 'Not started', tone: 'off' };
}

/**
 * What a date of the month is, for its colour. `day` is the office's: `{ working, holiday }`. `row` is what was
 * recorded, `leave` an approved leave, `absent` a working day that went by without either.
 * A date that was worked is about the hours, unless nobody had to work: then it stays what it is.
 */
export function dayKind({ row = null, leave = null, day = null, absent = false }) {
    if (day?.holiday) return 'holiday';
    if (day && !day.working) return 'off';
    if (leave && !leave.half) return 'leave';
    if (['open', 'on_break'].includes(row?.status)) return 'live';
    if (row?.missing_checkout) return 'unclear';
    if (row?.short_minutes) return 'short';
    if (row) return 'worked';

    return absent ? 'absent' : leave ? 'leave' : 'empty';
}

/** What the colours of a month mean, in the order of its legend. Everything else has none. */
export const DAY_KINDS = {
    short: 'Less than a full day',
    absent: 'No hours',
    leave: 'Leave',
    holiday: 'Holiday',
    off: 'Day off',
};

const PUNCHES = {
    check_in: 'Checked in',
    break_in: 'Break started',
    break_out: 'Back to work',
    check_out: 'Checked out',
};

export const punchLabel = (type) => PUNCHES[type] || type;

/** The office's wall clock (`HH:mm`), whatever zone this browser is in. */
export function officeClock(value, timeZone) {
    return value
        ? new Intl.DateTimeFormat('en-GB', { timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(value))
        : '';
}

/** That wall clock on that date as an exact moment. Asked twice, so a clock change that day is right too. */
export function officeMoment(date, clock, timeZone) {
    const wanted = Date.parse(`${date}T${clock}:00Z`);
    let guess = wanted;
    for (let pass = 0; pass < 2; pass += 1) {
        const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', {
            timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
        }).formatToParts(new Date(guess)).map((part) => [part.type, part.value]));
        guess += wanted - Date.parse(`${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}:00Z`);
    }

    return new Date(guess).toISOString();
}

export const nextDate = (date) => new Date(Date.parse(`${date}T12:00:00Z`) + 86400000).toISOString().slice(0, 10);
