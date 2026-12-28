/**
 * The words for each permission the owner can give someone. The keys, and what
 * each one opens, are in app/Support/Permissions.php; change both.
 */
export const PERMISSION_GROUPS = [
    {
        label: 'Attendance',
        items: [
            { key: 'attendance.view', label: 'See everyone\'s attendance', help: 'The whole team\'s days, hours, and who is in now.' },
            { key: 'attendance.export', label: 'Export attendance', help: 'Download the month as an Excel file.', needs: 'attendance.view' },
            { key: 'attendance.correct', label: 'Correct attendance', help: 'Fix check-in and check-out times, and settle days that need review. Includes their own days.', needs: 'attendance.view' },
            { key: 'attendance.setup', label: 'Match machine employees', help: 'Say who each machine employee is, and which office people work in.' },
            { key: 'timesheets.manage', label: 'Choose Timesheets readers', help: 'Decide who reads the private daily totals. They can add themselves.' },
            { key: 'leave.manage', label: 'Set up leave', help: 'Leave types and how many days each person gets. Not who approves, and not other people\'s requests.' },
            { key: 'schedule.manage', label: 'Change the schedule', help: 'Office hours, working days, and holidays.' },
        ],
    },
    {
        label: 'People',
        items: [
            { key: 'people.invite', label: 'Invite people', help: 'Invite new members and cancel those invites. Not admins.' },
            { key: 'people.remove', label: 'Remove people', help: 'Remove members who have no extra access.' },
        ],
    },
    {
        label: 'Employee records',
        items: [
            { key: 'employees.view', label: 'See employee details', help: 'Everyone\'s work, contact, ID, and emergency details. Not their documents.' },
            { key: 'employees.edit', label: 'Edit employee details', help: 'Change those details, and people\'s name, job title, and photo.', needs: 'employees.view' },
            { key: 'employees.documents', label: 'Handle employee documents', help: 'Open, upload, and delete contracts, passports, visas, and other files.', needs: 'employees.view' },
        ],
    },
    {
        label: 'Payroll',
        // Not part of being an admin: the owner gives these to admins as well.
        ownerGives: true,
        items: [
            { key: 'payroll.view', label: 'See payroll', help: 'What everyone earns, their payslips, and the payroll reports.' },
            { key: 'payroll.manage', label: 'Prepare payroll', help: 'Set salaries and bank details, prepare and submit a payroll, and mark it paid.', needs: 'payroll.view' },
            { key: 'payroll.approve', label: 'Approve payroll', help: 'Approve what someone else submitted, or send it back.', needs: 'payroll.view' },
            { key: 'payroll.export', label: 'Export payroll', help: 'Download the Excel files and the payment list, with bank account numbers.', needs: 'payroll.view' },
            { key: 'payroll.setup', label: 'Set up payroll', help: 'Pay items, taxes, pay schedules, and the rules for overtime and deductions.', needs: 'payroll.view' },
            { key: 'payroll.requests', label: 'Decide on advances and expenses', help: 'Approve or decline loans, advances, and expenses. Does not show salaries.' },
        ],
    },
    {
        label: 'Chat and workspace',
        items: [
            { key: 'chat.moderate', label: 'Moderate chat', help: 'Delete anyone\'s messages. In private channels they are in, remove people and choose who can send.' },
            { key: 'workspace.manage', label: 'Edit the workspace', help: 'The name, timezone, and company logo.' },
        ],
    },
];

/** What the owner can give someone with this role. */
export const groupsFor = (role) => (role === 'admin' ? PERMISSION_GROUPS.filter((group) => group.ownerGives) : PERMISSION_GROUPS);

/** The part of a list that means something for this role. */
export const permissionsFor = (role, permissions) => {
    const keys = groupsFor(role).flatMap((group) => group.items.map((item) => item.key));

    return role === 'owner' ? [] : (permissions || []).filter((key) => keys.includes(key));
};

const items = PERMISSION_GROUPS.flatMap((group) => group.items);

export const permissionLabel = (key) => items.find((item) => item.key === key)?.label || key;

/** Turning one on brings what it needs. Turning one off takes away what needs it. */
export function togglePermission(chosen, key, on) {
    const next = new Set(chosen);

    if (on) {
        next.add(key);
        const needs = items.find((item) => item.key === key)?.needs;
        if (needs) next.add(needs);
    } else {
        next.delete(key);
        items.filter((item) => item.needs === key).forEach((item) => next.delete(item.key));
    }

    return items.map((item) => item.key).filter((item) => next.has(item));
}
