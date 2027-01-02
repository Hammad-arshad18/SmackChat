/** Moments of a day as minutes since midnight, and the stretches someone worked in them. */
const DAY = 1440;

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

/** 09:05 */
export function clockText(minutes) {
    const whole = ((Math.floor(minutes) % DAY) + DAY) % DAY;

    return `${String(Math.floor(whole / 60)).padStart(2, '0')}:${String(whole % 60).padStart(2, '0')}`;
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
