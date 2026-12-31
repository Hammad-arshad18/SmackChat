import { formatDay } from '../time.js';

/** Words for leave, shared by the Leave page, settings, attendance and people. */
export const LEAVE_STATUS = {
    pending: { label: 'Waiting', severity: 'warn' },
    approved: { label: 'Approved', severity: 'success' },
    rejected: { label: 'Declined', severity: 'danger' },
    cancelled: { label: 'Cancelled', severity: 'secondary' },
};

/** The same for UiState, where a dot stands before the word. */
export const LEAVE_TONES = { pending: 'warn', approved: 'in', rejected: 'danger', cancelled: 'off' };

export const DAY_PARTS = [
    { label: 'Full day', value: null },
    { label: 'Morning', value: 'morning' },
    { label: 'Afternoon', value: 'afternoon' },
];

export const COUNTING = [
    { label: 'Working days', value: 'working' },
    { label: 'Calendar days', value: 'calendar' },
];

export const daysLabel = (days) => (days === 0.5 ? 'half a day' : `${days} ${days === 1 ? 'day' : 'days'}`);

export function leaveDates(start, end, half = null) {
    if (half) return `${formatDay(start)}, ${half}`;

    return start === end ? formatDay(start) : `${formatDay(start)} to ${formatDay(end)}`;
}

/** What someone has left of a type, from their balances. */
export function leftLabel(row) {
    if (row.remaining === null) return 'No limit';
    // A type with no days of its own, such as unpaid leave.
    if (!row.quota && !row.carried && row.remaining === 0) return 'No paid days';
    if (row.remaining < 0) return `Nothing left, ${daysLabel(-row.remaining)} over`;

    return `${row.remaining} of ${daysLabel(row.quota + row.carried)} left`;
}

/** "3 days paid, 1 day unpaid" */
export function payLabel(paid, unpaid) {
    return [paid ? `${daysLabel(paid)} paid` : '', unpaid ? `${daysLabel(unpaid)} unpaid` : ''].filter(Boolean).join(', ');
}

/** For someone who is away today, from the members list. */
export function awayLabel(away) {
    return away.half ? `${away.type}, ${away.half} off` : `${away.type} until ${formatDay(away.until)}`;
}
