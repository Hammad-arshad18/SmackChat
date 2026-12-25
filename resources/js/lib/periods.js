/** Spans of days to choose from, as `YYYY-MM-DD`. Weeks start on Monday, like the attendance calendar. */
export const PERIODS = [
    { label: 'This month', value: 'month' },
    { label: 'Last month', value: 'last-month' },
    { label: 'This week', value: 'week' },
    { label: 'Last week', value: 'last-week' },
    { label: 'Last 3 months', value: 'quarter' },
    { label: 'Choose dates', value: 'custom' },
];

/** In UTC, so a clock change never moves a date. */
const at = (year, month, day) => new Date(Date.UTC(year, month, day)).toISOString().slice(0, 10);

export function periodDates(period, today) {
    const [year, month, day] = today.split('-').map(Number);
    const monday = day - ((new Date(Date.UTC(year, month - 1, day)).getUTCDay() + 6) % 7);

    return {
        month: { from: at(year, month - 1, 1), to: at(year, month, 0) },
        'last-month': { from: at(year, month - 2, 1), to: at(year, month - 1, 0) },
        week: { from: at(year, month - 1, monday), to: at(year, month - 1, monday + 6) },
        'last-week': { from: at(year, month - 1, monday - 7), to: at(year, month - 1, monday - 1) },
        quarter: { from: at(year, month - 3, 1), to: at(year, month, 0) },
    }[period];
}

/** The name of a span, or `custom`. */
export function periodOf({ from, to }, today) {
    return PERIODS.find(({ value }) => {
        const dates = periodDates(value, today);

        return dates?.from === from && dates.to === to;
    })?.value || 'custom';
}

/** The first day that no longer belongs to the year from a date. */
export function yearAfter(date) {
    const [year, month, day] = date.split('-').map(Number);

    return at(year + 1, month - 1, day);
}
