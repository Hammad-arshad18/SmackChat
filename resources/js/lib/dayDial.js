/**
 * The day as a dial of 24 hours, with noon at the top and midnight at the bottom, so that the
 * working day lies across the top like daylight. Everything here counts in minutes since midnight.
 */
export const DAY = 1440;

/** The day the sign-in page shows. It is an example and says so. */
export const SAMPLE_DAY = {
    company: 'Northwind Studio',
    start: 9 * 60 + 2,
    end: 17 * 60 + 4,
    breakStart: 13 * 60,
    breakEnd: 14 * 60,
    events: [
        { at: 9 * 60 + 2, icon: 'pi-sign-in', text: 'Ada checks in' },
        { at: 9 * 60 + 6, icon: 'pi-comments', text: 'Grace replies in #general' },
        { at: 13 * 60, icon: 'pi-pause', text: 'Break' },
        { at: 15 * 60 + 15, icon: 'pi-phone', text: 'Call with Lin' },
        { at: 17 * 60 + 4, icon: 'pi-check', text: 'Check out, 7h 2m filed to Timesheets' },
    ],
};

export function minutesOf(date) {
    return date.getHours() * 60 + date.getMinutes();
}

/** Minutes since midnight of a moment, by the clock of a time zone: the company's, so that the hours of the office and a punch are on one clock. */
export function minutesInZone(date, timeZone) {
    try {
        const parts = new Intl.DateTimeFormat('en-GB', {
            timeZone: timeZone || undefined,
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        }).formatToParts(date);
        const part = (type) => Number(parts.find((item) => item.type === type)?.value || 0);

        return part('hour') * 60 + part('minute');
    } catch {
        return minutesOf(date);
    }
}

/** '09:30' as minutes since midnight, or null when there is no such time. */
export function clockMinutes(text) {
    const match = /^(\d{1,2}):(\d{2})/.exec(text || '');

    return match ? Number(match[1]) * 60 + Number(match[2]) : null;
}

/**
 * The stretches someone worked, from their punches of the day (`type` and `at`, in minutes). Coming in
 * and coming back from a break start one, a break and going out end it. One that is still open runs
 * until `now`.
 */
export function workedSpans(punches, now) {
    const spans = [];
    let since = null;

    [...punches].sort((a, b) => a.at - b.at).forEach(({ type, at }) => {
        if (type === 'check_in' || type === 'break_out') {
            if (since === null) since = at;
        } else if (since !== null) {
            spans.push([since, at]);
            since = null;
        }
    });

    if (since !== null) spans.push([since, now]);

    return spans.filter(([from, to]) => to > from);
}

/** A real day for the dial: the hours of the office, and what its person did in them. */
export function dayOf({ start, end, punches = [], now }) {
    return {
        start,
        end,
        breakStart: null,
        breakEnd: null,
        events: punches.map(({ at }) => ({ at })),
        worked: workedSpans(punches, now),
    };
}

/** The arcs of a day: where work is planned, and where it was done by `now`. */
export function daySpans(day, now) {
    const whole = day.start != null && day.end != null;
    const planned = !whole ? [] : day.breakStart == null
        ? [[day.start, day.end]]
        : [[day.start, day.breakStart], [day.breakEnd, day.end]];
    const done = (day.worked || planned)
        .map(([from, to]) => [from, Math.min(to, now)])
        .filter(([from, to]) => to > from);

    return { planned, done };
}

/** 09:05 */
export function clockText(minutes) {
    const whole = ((Math.floor(minutes) % DAY) + DAY) % DAY;

    return `${String(Math.floor(whole / 60)).padStart(2, '0')}:${String(whole % 60).padStart(2, '0')}`;
}

/** 3h 28m, 45m, 2h */
export function spanText(minutes) {
    const whole = Math.max(0, Math.round(minutes));
    const hours = Math.floor(whole / 60);
    const rest = whole % 60;

    if (hours === 0) return `${rest}m`;

    return rest === 0 ? `${hours}h` : `${hours}h ${rest}m`;
}

/** Degrees, clockwise from the top. */
export function angleOf(minutes) {
    return (minutes / DAY) * 360 - 180;
}

export function pointAt(minutes, radius, center = 0) {
    const angle = (angleOf(minutes) * Math.PI) / 180;

    return {
        x: round(center + radius * Math.sin(angle)),
        y: round(center - radius * Math.cos(angle)),
    };
}

/** The `d` of an arc from one minute to a later one. Nothing when it has no length. */
export function arcPath(from, to, radius, center = 0) {
    if (!(to > from)) return '';

    const end = Math.min(to, from + DAY - 0.01);
    const a = pointAt(from, radius, center);
    const b = pointAt(end, radius, center);
    const large = end - from > DAY / 2 ? 1 : 0;

    return `M ${a.x} ${a.y} A ${radius} ${radius} 0 ${large} 1 ${b.x} ${b.y}`;
}

/** Minutes worked by `now`: the day so far, without the break. */
export function workedBy(now, day) {
    const until = Math.min(Math.max(now, day.start), day.end);
    const rest = Math.max(0, Math.min(until, day.breakEnd) - day.breakStart);

    return until - day.start - Math.max(0, rest);
}

/** What the middle of the dial says at `now`. */
export function dayState(now, day) {
    if (now < day.start) return { key: 'before', text: `Starts in ${spanText(day.start - now)}` };
    if (now >= day.end) return { key: 'filed', text: `Day filed, ${spanText(workedBy(day.end, day))}` };
    if (now >= day.breakStart && now < day.breakEnd) return { key: 'break', text: 'On a break' };

    return { key: 'working', text: `${spanText(workedBy(now, day))} into the day` };
}

function round(value) {
    return Math.round(value * 100) / 100;
}
