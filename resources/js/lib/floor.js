/**
 * A day laid out as a line, for the people on the floor under each other. Minutes since midnight,
 * by the clock of the company; `lib/clock.js` has what turns a moment into them.
 */

/** From which hour to which the line runs: the office hours with an hour around them, and whoever was there before or after. */
export function axisOf({ start = 540, end = 1020 }, spans, now = null) {
    const first = Math.min(start, ...spans.map(([from]) => from));
    const last = Math.max(end, ...spans.map(([, to]) => to), now ?? 0);
    const from = Math.max(0, Math.floor(first / 60) * 60 - (first % 60 === 0 ? 60 : 0));
    const to = Math.min(1440, Math.ceil(last / 60) * 60 + (last % 60 === 0 ? 60 : 0));

    return { from, to: Math.max(to, from + 60) };
}

/** Where a minute is on the line, in percent. */
export function placeOn({ from, to }, minute) {
    return Math.min(Math.max(((minute - from) / (to - from)) * 100, 0), 100);
}

/** The left and the width of a stretch, in percent. */
export function stretchOn(axis, [from, to]) {
    const left = placeOn(axis, from);

    return { left, width: Math.max(placeOn(axis, to) - left, 0) };
}

/** The hours to write under a line: every one, every second or every third, so that they never touch. */
export function hoursOn({ from, to }, most = 9) {
    const count = (to - from) / 60;
    const step = [1, 2, 3, 4, 6].find((each) => count / each <= most) || 6;
    const hours = [];

    for (let hour = Math.ceil(from / 60); hour * 60 <= to; hour += 1) {
        if (hour % step === 0) hours.push(hour);
    }

    return hours;
}

/** The breaks of a day as stretches, the running one up to now. Punches are `{ type, at }` in their order. */
export function breakSpans(punches, now) {
    const spans = [];
    let from = null;

    punches.forEach(({ type, at }) => {
        if (type === 'break_in') from = at;
        else if (from !== null && ['break_out', 'check_out', 'check_in'].includes(type)) {
            spans.push([from, at]);
            from = null;
        }
    });
    if (from !== null) spans.push([from, Math.max(from, now)]);

    return spans;
}

/**
 * What happened in a day as `{ type, at }`: every punch when the day has them, else only when it began and
 * ended. `clock` turns a moment into minutes since midnight.
 */
export function punchesOf(row, clock) {
    if (!row?.check_in_at) return [];
    if (row.events?.length) return row.events.map((event) => ({ type: event.type, at: clock(event.happened_at) }));

    return [{ type: 'check_in', at: clock(row.check_in_at) }, ...(row.check_out_at ? [{ type: 'check_out', at: clock(row.check_out_at) }] : [])];
}

/** Where someone is today: `in` (also once they left), `leave`, or `out`. */
export function whereabouts({ row, leave }) {
    if (row?.check_in_at) return 'in';

    return leave ? 'leave' : 'out';
}
