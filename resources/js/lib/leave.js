import { formatDay } from '../time.js';

/** Words for leave, shared by the Leave page, settings, attendance and people. */
export const LEAVE_STATUS = {
    pending: { label: 'Waiting', severity: 'warn' },
    approved: { label: 'Approved', severity: 'success' },
    rejected: { label: 'Declined', severity: 'danger' },
    cancelled: { label: 'Cancelled', severity: 'secondary' },
};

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

/** "3 days paid, 1 day unpaid" */
export function payLabel(paid, unpaid) {
    return [paid ? `${daysLabel(paid)} paid` : '', unpaid ? `${daysLabel(unpaid)} unpaid` : ''].filter(Boolean).join(', ');
}

/** For someone who is away today, from the members list. */
export function awayLabel(away) {
    return away.half ? `${away.type}, ${away.half} off` : `${away.type} until ${formatDay(away.until)}`;
}
