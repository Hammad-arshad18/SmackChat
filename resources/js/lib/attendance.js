/** What the pages of attendance say about a day, and the clock of the office. */

/** Where a day stands, worst news first. `tone` is for UiState. */
export function dayState(row) {
    if (row.needs_review) return { label: 'Needs review', tone: 'warn' };
    if (row.missing_checkout) return { label: 'No check-out', tone: 'danger' };
    if (row.status === 'completed') return row.provisional ? { label: 'Out', tone: 'off' } : { label: 'Complete', tone: 'in' };
    if (row.status === 'on_break') return { label: 'On break', tone: 'warn' };
    if (row.status === 'open') return { label: 'Open', tone: 'in' };

    return { label: 'Not started', tone: 'off' };
}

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
