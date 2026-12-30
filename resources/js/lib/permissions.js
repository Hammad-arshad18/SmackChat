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
            { key: 'people.remove', label: 'Remove people and reset access', help: 'Remove members, turn their access off and on, and send them a link for a new password. Not people with extra access.' },
        ],
    },
    {
        label: 'Employee records',
        items: [
            { key: 'employees.view', label: 'See employee details', help: 'Everyone\'s work, contact, ID, and emergency details. Not their documents.' },
            { key: 'employees.edit', label: 'Edit employee details', help: 'Change those details, and people\'s name, job title, and photo.', needs: 'employees.view' },
            { key: 'employees.documents', label: 'Handle employee documents', help: 'Open, upload, and delete contracts, passports, visas, and other files. What they upload waits for approval unless they also approve documents.', needs: 'employees.view' },
        ],
    },
    {
        label: 'Document approval',
        // Not part of being an admin: the owner names who approves.
        ownerGives: true,
        items: [
            { key: 'employees.approve', label: 'Approve employee documents', help: 'Open the documents people add, and approve or decline them. A declined one is deleted. What they add themselves needs no approval.' },
        ],
    },
    {
        label: 'Payroll',
        module: 'payroll',
        // Not part of being an admin: the owner gives these to admins as well.
        ownerGives: true,
        items: [
            { key: 'payroll.view', label: 'See payroll', help: 'What everyone earns, their payslips, and the payroll reports.' },
            { key: 'payroll.manage', label: 'Prepare payroll', help: 'Set salaries and bank details, prepare and submit a payroll, and mark it paid. A smaller deduction needs someone else\'s approval.', needs: 'payroll.view' },
            { key: 'payroll.approve', label: 'Approve payroll', help: 'Approve what someone else submitted, or send it back.', needs: 'payroll.view' },
            { key: 'payroll.export', label: 'Export payroll', help: 'Download the Excel files and the payment list, with bank account numbers.', needs: 'payroll.view' },
            { key: 'payroll.setup', label: 'Set up payroll', help: 'Pay items, taxes, pay schedules, and the rules for overtime and deductions.', needs: 'payroll.view' },
            { key: 'payroll.requests', label: 'Decide on advances and expenses', help: 'Approve or decline loans, advances, and expenses. Does not show salaries.' },
        ],
    },
    {
        label: 'Pay deductions',
        module: 'payroll',
        items: [
            { key: 'payroll.deductions', label: 'Approve smaller deductions', help: 'Decide when someone who prepares payroll wants to take less off a person\'s pay, or remove a deduction. Not their own request, and not their own pay. Does not show salaries.' },
        ],
    },
    {
        label: 'Assets',
        module: 'assets',
        items: [
            { key: 'assets.view', label: 'See assets', help: 'What the company owns, who has it, its history, and the gate passes. Enough for a security desk. No prices.' },
            { key: 'assets.manage', label: 'Add and edit assets', help: 'Details and photos, problems people report, and retiring or deleting.', needs: 'assets.view' },
            { key: 'assets.assign', label: 'Hand out and take back', help: 'Give an asset to someone, and take it back into stock.', needs: 'assets.view' },
            { key: 'assets.passes', label: 'Make gate passes', help: 'Let assets out, follow up, and receive them. Something sold or scrapped is retired by it.', needs: 'assets.view' },
            { key: 'assets.prices', label: 'See prices and invoices', help: 'What each asset and each repair cost. Needed to enter prices too.', needs: 'assets.view' },
            { key: 'assets.setup', label: 'Set up assets', help: 'Turn assets on or off, and choose the currency.' },
        ],
    },
    {
        label: 'Supplies',
        module: 'supplies',
        items: [
            { key: 'supplies.view', label: 'See all supplies requests', help: 'What everyone asked for, who approved it, and the amounts. Everyone sees their own without this.' },
            { key: 'supplies.pay', label: 'Release money for supplies', help: 'The cashier: enter the amount given for an approved request.', needs: 'supplies.view' },
            { key: 'supplies.issue', label: 'Issue supplies', help: 'The store: mark the items of an approved request as handed over.', needs: 'supplies.view' },
            { key: 'supplies.setup', label: 'Set up supplies requests', help: 'Turn them on or off, the numbering, and the usual items. Not who approves.' },
        ],
    },
    {
        label: 'HR management',
        module: 'hr',
        items: [
            { key: 'hr.dashboard', label: 'See the HR dashboard', help: 'Figures of the whole company, without names. Pay is in it only for people who see payroll.' },
            { key: 'hr.letters', label: 'Write HR letters', help: 'Issue or decline what people ask for, and write to anyone. Letters with pay also need access to payroll.', needs: 'employees.view' },
            { key: 'hr.offboarding', label: 'Manage people who leave', help: 'Reasons, dates, and the clearance checklist. Not taking away their access.', needs: 'employees.view' },
            { key: 'hr.setup', label: 'Set up HR management', help: 'Turn its parts on or off, reminder days, the checklist, and letter templates.' },
        ],
    },
    {
        label: 'Recruitment',
        module: 'recruitment',
        items: [
            { key: 'recruitment.view', label: 'See openings and candidates', help: 'Every job opening, candidate, CV, interview and what the interviewers thought. Not what was offered. A colleague who only interviews needs nothing: they see the candidates they talk to.' },
            { key: 'recruitment.manage', label: 'Recruit', help: 'Add openings and candidates, move them along, plan interviews, email candidates and let the AI read a CV. Hiring someone also takes “Invite people”.', needs: 'recruitment.view' },
            { key: 'recruitment.setup', label: 'Set up recruitment', help: 'Turn it on or off, how long candidates are kept, and whether they are emailed.' },
        ],
    },
    {
        label: 'Offer amounts',
        module: 'recruitment',
        // Not part of being an admin: what someone is offered is what they will earn.
        ownerGives: true,
        items: [
            { key: 'recruitment.offers', label: 'See and enter offer amounts', help: 'The salary in an offer to a candidate.', needs: 'recruitment.view' },
        ],
    },
    {
        label: 'Feed',
        module: 'feed',
        items: [
            { key: 'feed.post', label: 'Post on the feed', help: 'Only counts while the company lets chosen people post. Everyone can read, comment and react.' },
            { key: 'feed.moderate', label: 'Moderate the feed', help: 'Delete anyone\'s posts and comments, and pin a post to the top.' },
            { key: 'feed.setup', label: 'Set up the feed', help: 'Turn it on or off, who can post, and whether people comment and react.' },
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

/** Sets to start from, for the jobs most companies have. They fill in the switches; nothing is stored under their name. */
export const PRESETS = [
    { value: 'hr', label: 'HR', keys: ['attendance.view', 'attendance.export', 'attendance.correct', 'leave.manage', 'schedule.manage', 'people.invite', 'employees.view', 'employees.edit', 'employees.documents', 'employees.approve', 'hr.dashboard', 'hr.letters', 'hr.offboarding', 'hr.setup', 'recruitment.view', 'recruitment.manage', 'recruitment.setup', 'feed.post', 'feed.moderate'] },
    { value: 'accountant', label: 'Accountant', keys: ['attendance.view', 'attendance.export', 'payroll.view', 'payroll.manage', 'payroll.export', 'payroll.requests', 'assets.view', 'assets.prices', 'supplies.view', 'supplies.pay'] },
    { value: 'storekeeper', label: 'Storekeeper', keys: ['assets.view', 'assets.manage', 'assets.assign', 'assets.passes', 'supplies.view', 'supplies.issue'] },
    { value: 'security', label: 'Security desk', keys: ['assets.view'] },
];

/** The keys of the list in the order of the list, as the server keeps them. */
export const inOrder = (keys) => items.map((item) => item.key).filter((key) => keys.includes(key));

const ownerGives = PERMISSION_GROUPS.filter((group) => group.ownerGives).flatMap((group) => group.items.map((item) => item.key));

/** Whether someone may do it, by their role or because the owner gave it to them. */
export function holds(person, key) {
    if (person.role === 'owner') return true;
    if (person.role === 'admin' && !ownerGives.includes(key)) return true;

    return permissionsFor(person.role, person.permissions).includes(key);
}
