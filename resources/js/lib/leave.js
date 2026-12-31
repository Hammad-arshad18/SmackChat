import { formatDay } from '../time.js';

/**
 * Words for leave, shared by the Leave page, settings, attendance and people. Two waits are told apart:
 * a request is "pending" until someone decided on it, and approved days are "waiting" until they have been.
 */
export const LEAVE_STATUS = {
    pending: { label: 'Pending', severity: 'warn' },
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

const daysBetween = (from, to) => Math.round((Date.parse(`${to}T12:00:00Z`) - Date.parse(`${from}T12:00:00Z`)) / 86400000);

/** Nothing more happens to it: it was declined, cancelled, or all of its days have been. */
export const isOver = (row, today) => ['rejected', 'cancelled'].includes(row.status) || row.end_date < today;

/** Where someone's own request is on its way from asked for to used. `today` is the company's date. */
export function leaveProgress(row, today, approver = '') {
    if (row.status === 'pending') return approver ? `${approver} has not decided yet` : 'Not decided yet';
    if (row.status !== 'approved') return row.decided_by ? `By ${row.decided_by}` : '';
    if (row.end_date < today) return 'Used';
    if (row.start_date > today) {
        const days = daysBetween(today, row.start_date);

        return days === 1 ? 'Starts tomorrow' : `Starts in ${days} days`;
    }

    return row.days > 1 ? `On leave now, ${row.taken_days} of ${row.days} days used` : 'On leave today';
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
