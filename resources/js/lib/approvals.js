import { categoryLabel } from './documents.js';
import { daysLabel, leaveDates } from './leave.js';
import { labelOf, LOAN_KINDS, payMoney } from './payroll.js';
import { itemsLine } from './supplies.js';

/** Words for the Approvals page. The kinds are in app/Services/Approvals.php. */
export const KINDS = [
    { value: 'leave', label: 'Leave', icon: 'pi pi-calendar-minus' },
    { value: 'loan', label: 'Advances and loans', icon: 'pi pi-money-bill' },
    { value: 'expense', label: 'Expenses', icon: 'pi pi-receipt' },
    { value: 'deduction', label: 'Pay deductions', icon: 'pi pi-minus-circle' },
    { value: 'payroll', label: 'Payroll', icon: 'pi pi-wallet' },
    { value: 'supplies', label: 'Supplies', icon: 'pi pi-shopping-bag' },
    { value: 'letter', label: 'HR letters', icon: 'pi pi-file-edit' },
    { value: 'document', label: 'Employee documents', icon: 'pi pi-id-card' },
];
export const kindOf = (value) => KINDS.find((kind) => kind.value === value);

/** Approved supplies wait for money or for the store. That is a step to do, not a decision. */
export const isStep = (item) => item.kind === 'supplies' && !item.data.can.decide;

/** One line of the list: who, what, and the figure to decide on. */
export function approvalLine({ kind, data }) {
    switch (kind) {
        case 'leave': return { who: data.user.name, person: data.user, what: `${data.type} · ${leaveDates(data.start_date, data.end_date, data.half)}`, figure: data.days === undefined ? '' : daysLabel(data.days), warning: data.over_days ? `${daysLabel(data.over_days)} more than their quota` : '' };
        case 'loan': return { who: data.user.name, person: data.user, what: [labelOf(LOAN_KINDS, data.kind), data.installments > 1 ? `${data.installments} installments` : 'back in one go'].join(' · '), figure: payMoney(data.amount, data.currency) };
        case 'expense': return { who: data.user.name, person: data.user, what: [data.category, data.description].filter(Boolean).join(' · '), figure: payMoney(data.amount, data.currency) };
        case 'deduction': return { who: data.user.name, person: data.user, what: [data.removes ? `Remove ${data.label}` : data.label, data.payroll, data.asked_by ? `asked by ${data.asked_by}` : ''].filter(Boolean).join(' · '), figure: payMoney((data.removes ? data.was : data.amount) ?? 0, data.currency), warning: data.was === null ? 'The deduction is not there any more' : data.removes ? '' : `instead of ${payMoney(data.was, data.currency)}` };
        case 'payroll': return { who: data.name, person: null, what: [`${data.people} ${data.people === 1 ? 'person' : 'people'}`, data.submitted_by ? `submitted by ${data.submitted_by}` : ''].filter(Boolean).join(' · '), figure: data.totals ? payMoney(data.totals.net, data.currency) : '' };
        case 'letter': return { who: data.user.name, person: data.user, what: [data.name, data.addressed_to ? `for ${data.addressed_to}` : '', data.purpose].filter(Boolean).join(' · '), figure: '' };
        case 'document': return { who: data.user.name, person: data.user, what: [categoryLabel(data.category), data.name, data.uploaded_by && data.uploaded_by !== data.user.name ? `added by ${data.uploaded_by}` : ''].filter(Boolean).join(' · '), figure: '' };
        default: return { who: data.requested_by, person: null, what: `${itemsLine(data.items)} · ${data.number}`, figure: '' };
    }
}

/** How a decided one ended. */
export function outcomeOf({ kind, data }) {
    const approved = kind === 'supplies' ? data.decision?.approved : kind === 'payroll' || !['rejected', 'declined', 'cancelled'].includes(data.status);
    if (data.status === 'cancelled') return { label: 'Cancelled since', severity: 'secondary' };

    return approved ? { label: 'Approved', severity: 'success' } : { label: 'Declined', severity: 'danger' };
}

/** The kinds that are in the list, with how many. */
export const kindsIn = (items) => KINDS.map((kind) => ({ ...kind, count: items.filter((item) => item.kind === kind.value).length })).filter((kind) => kind.count);
