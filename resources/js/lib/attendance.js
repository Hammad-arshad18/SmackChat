/** What a date of a month was, for the Attendance page. */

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
