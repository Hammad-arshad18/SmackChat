/** Days ahead of today, counted from 0, for what is drawn along a line of days. Dates are `YYYY-MM-DD`. */
const at = (date) => Date.parse(`${date}T00:00:00Z`) / 86400000;

export const daysBetween = (from, to) => Math.round(at(to) - at(from));

/** The date some days after another. */
export function dayAfter(date, days) {
    return new Date((at(date) + days) * 86400000).toISOString().slice(0, 10);
}

/** Where a stretch of days stands in the next `span` days, in percent. Its last day is whole. What is outside is cut off, and null when nothing is left. */
export function placeAhead({ from, until }, today, span) {
    const first = Math.max(daysBetween(today, from), 0);
    const last = Math.min(daysBetween(today, until) + 1, span);
    if (last <= 0 || first >= span) return null;

    return { left: (first / span) * 100, width: ((last - first) / span) * 100 };
}

/** The Mondays of the next `span` days, to write under the line. */
export function mondaysAhead(today, span) {
    const days = [];
    const weekday = new Date(at(today) * 86400000).getUTCDay();

    for (let day = (8 - weekday) % 7; day < span; day += 7) days.push(day);

    return days;
}
