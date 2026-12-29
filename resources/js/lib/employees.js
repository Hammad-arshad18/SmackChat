import { isoDate } from '@/time';

const option = (value, label) => ({ value, label });

export const EMPLOYMENT_TYPES = [option('full_time', 'Full time'), option('part_time', 'Part time'), option('contract', 'Contract'), option('intern', 'Intern')];

export const DOCUMENT_CATEGORIES = [
    option('contract', 'Contract'),
    option('national_id', 'National ID'),
    option('passport', 'Passport'),
    option('visa', 'Visa'),
    option('certificate', 'Certificate'),
    option('medical', 'Medical'),
    option('resignation', 'Resignation letter'),
    option('termination', 'Termination letter'),
    option('visa_cancellation', 'Visa cancellation'),
    option('settlement', 'Final settlement'),
    option('other', 'Other'),
];

/**
 * The employee page, section by section. The keys, and what each accepts, are in
 * EmployeeController and EmployeeRecord. `account` fields belong to the person's
 * account rather than to this workspace's record. `layout` and `double` are for wide
 * screens: `half` shares its row, `pairs` puts each number above its own date.
 */
export const EMPLOYEE_SECTIONS = [
    {
        title: 'Work',
        fields: [
            { key: 'name', label: 'Display name', max: 80, account: true, required: true },
            { key: 'title', label: 'Job title', max: 80, account: true },
            { key: 'employee_number', label: 'Employee number', max: 40 },
            { key: 'department', label: 'Department', max: 80 },
            { key: 'employment_type', label: 'Employment type', type: 'select', options: EMPLOYMENT_TYPES },
            { key: 'manager_id', label: 'Manager', type: 'person' },
            { key: 'hired_on', label: 'Start date', type: 'date' },
            { key: 'probation_ends_on', label: 'Probation ends', type: 'date' },
            { key: 'contract_ends_on', label: 'Contract ends', type: 'date', expires: true },
        ],
    },
    {
        title: 'Personal',
        fields: [
            { key: 'legal_name', label: 'Full legal name', max: 160, double: true },
            { key: 'date_of_birth', label: 'Date of birth', type: 'date' },
            { key: 'gender', label: 'Gender', type: 'select', options: [option('female', 'Female'), option('male', 'Male'), option('other', 'Other')] },
            { key: 'marital_status', label: 'Marital status', type: 'select', options: [option('single', 'Single'), option('married', 'Married'), option('divorced', 'Divorced'), option('widowed', 'Widowed')] },
            { key: 'nationality', label: 'Nationality', max: 80 },
        ],
    },
    {
        title: 'Contact',
        layout: 'half',
        fields: [
            { key: 'phone', label: 'Phone', type: 'tel', max: 40 },
            { key: 'personal_email', label: 'Personal email', type: 'email', max: 190 },
            { key: 'address', label: 'Home address', type: 'long', max: 500 },
        ],
    },
    {
        title: 'Emergency contact',
        layout: 'half',
        fields: [
            { key: 'emergency_name', label: 'Name', max: 120 },
            { key: 'emergency_relation', label: 'Relationship', max: 60 },
            { key: 'emergency_phone', label: 'Phone', type: 'tel', max: 40 },
        ],
    },
    {
        title: 'ID and visa',
        layout: 'pairs',
        fields: [
            { key: 'national_id', label: 'National ID number', max: 60 },
            { key: 'national_id_expires_on', label: 'National ID expires', type: 'date', expires: true },
            { key: 'passport_number', label: 'Passport number', max: 60 },
            { key: 'passport_expires_on', label: 'Passport expires', type: 'date', expires: true },
            { key: 'visa_number', label: 'Visa or permit number', max: 60 },
            { key: 'visa_expires_on', label: 'Visa expires', type: 'date', expires: true },
        ],
    },
];

export const EMPLOYEE_FIELDS = EMPLOYEE_SECTIONS.flatMap((section) => section.fields);

export const labelOf = (options, value) => options.find((item) => item.value === value)?.label || '';

/** A date with no time, read as that day wherever the browser is. */
export function shortDay(date) {
    return date ? new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${date}T12:00:00`)) : '';
}

/** A field's value in words. `people` has the managers to choose from. */
export function shownValue(field, value, people = []) {
    if (field.type === 'date') return shortDay(value);
    if (field.type === 'person') return labelOf(people, value);

    return field.options ? labelOf(field.options, value) : value || '';
}

/** How close a date is: a warning from 60 days before, and an alarm once it has passed. */
export function expiryOf(date) {
    if (!date) return null;
    const days = Math.round((Date.parse(`${date}T00:00:00Z`) - Date.parse(`${isoDate()}T00:00:00Z`)) / 86400000);

    if (days < 0) return { label: 'Expired', severity: 'danger' };
    if (days === 0) return { label: 'Expires today', severity: 'danger' };
    if (days <= 60) return { label: days === 1 ? '1 day left' : `${days} days left`, severity: 'warn' };

    return null;
}
