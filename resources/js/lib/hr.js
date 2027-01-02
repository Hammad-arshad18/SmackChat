/** Words and small rules of HR management. The keys of the parts are in app/Models/HrSetting.php; change both. */
export const HR_FEATURES = [
    { value: 'dashboard', label: 'HR dashboard', icon: 'pi pi-chart-bar', help: 'Headcount, who came and left, attendance, and what needs attention, on one page.' },
    { value: 'reminders', label: 'Expiry reminders', icon: 'pi pi-bell', help: 'Tells you before a visa, ID, passport, contract or probation runs out.' },
    { value: 'letters', label: 'HR letters', icon: 'pi pi-file-edit', help: 'Certificates and other letters filled in from employee details. People can ask for theirs.' },
    { value: 'offboarding', label: 'Offboarding and former employees', icon: 'pi pi-sign-out', help: 'Last day, visa cancellation and a clearance checklist, and the files of people who left.' },
    { value: 'gratuity', label: 'Gratuity estimate', icon: 'pi pi-calculator', help: 'What end-of-service pay comes to if someone leaves on a date you choose. Needs Payroll.' },
];

/** The HR page. What someone may see decides the tabs; letters are for everyone. */
export const HR_TABS = [
    { value: 'overview', label: 'Overview', feature: 'dashboard', needs: 'hr.dashboard' },
    { value: 'expiries', label: 'Expiries', feature: 'reminders', needs: 'employees.view' },
    { value: 'letters', label: 'Letters', feature: 'letters' },
    { value: 'leaving', label: 'Leaving', feature: 'offboarding', needs: 'employees.view' },
    { value: 'gratuity', label: 'Gratuity', feature: 'gratuity', needs: 'payroll.view' },
];

/** @param has {(feature: string) => boolean} @param can {(permission: string) => boolean} */
export const hrTabs = (has, can) => HR_TABS.filter((tab) => has(tab.feature) && (!tab.needs || can(tab.needs)));

export const REASONS = [
    { value: 'resigned', label: 'Resigned' },
    { value: 'terminated', label: 'Terminated' },
    { value: 'contract_ended', label: 'Contract ended' },
    { value: 'retired', label: 'Retired' },
    { value: 'other', label: 'Other' },
];

/** What can stand in a letter template. The keys are in app/Services/Hr/LetterText.php; change both. */
export const PLACES = [
    { value: 'name', label: 'Full name' },
    { value: 'job_title', label: 'Job title' },
    { value: 'department', label: 'Department' },
    { value: 'employee_number', label: 'Employee number' },
    { value: 'nationality', label: 'Nationality' },
    { value: 'passport_number', label: 'Passport number' },
    { value: 'national_id', label: 'National ID number' },
    { value: 'start_date', label: 'Start date' },
    { value: 'probation_end', label: 'Probation ends' },
    { value: 'contract_end', label: 'Contract ends' },
    { value: 'last_day', label: 'Last working day' },
    { value: 'basic_pay', label: 'Basic pay' },
    { value: 'total_pay', label: 'Pay with fixed allowances' },
    { value: 'company', label: 'Company name' },
    { value: 'today', label: 'Today’s date' },
    { value: 'addressed_to', label: 'Who it is addressed to' },
];

/** What an AI can do with a text. The keys, and what the company's own AI is told, are in app/Services/Hr/LetterWriter.php. */
export const LETTER_ACTIONS = [
    { value: 'improve', label: 'Improve', task: 'Make the text clearer and better to read. Keep what it says.' },
    { value: 'formal', label: 'More formal', task: 'Make the text more formal. Keep what it says.' },
    { value: 'warm', label: 'Warmer', task: 'Make the text warmer and kinder, still right for a company letter. Keep what it says.' },
    { value: 'shorter', label: 'Shorter', task: 'Make the text shorter. Keep every fact.' },
    { value: 'spelling', label: 'Fix spelling', task: 'Correct spelling and grammar only. Change nothing else.' },
];

/** Figures, dates and places that were in the text and are not in what an AI made of it. A small model drops them without a word. */
export function lostIn(before, after) {
    const facts = (text) => [...new Set(text.match(/\{[a-z_]+\}|[\p{L}\p{N}]*\p{N}[\p{L}\p{N}]*(?:[.,/-]\p{N}+)*/gu) || [])];

    return facts(before).filter((fact) => !after.includes(fact));
}

/** What the AI is asked, without the marks for who it is about: people read and write words. */
export const promptWords = (text) => String(text || '').replaceAll('{name}', 'the employee').replaceAll('{addressed_to}', 'whoever it is for');
export const promptKeys = (text) => String(text || '').replaceAll('the employee', '{name}').replaceAll('whoever it is for', '{addressed_to}');

/** How a letter is printed. The keys are in app/Models/HrSetting.php. */
export const LOOKS = [
    { value: 'modern', label: 'Modern', help: 'A strip in your colour' },
    { value: 'classic', label: 'Classic', help: 'Serif, centred between lines' },
    { value: 'plain', label: 'Plain', help: 'Nothing around it, for paper that has your head already' },
];

export const LETTER_STATUS = {
    pending: { label: 'Waiting', severity: 'warn' },
    issued: { label: 'Issued', severity: 'success' },
    declined: { label: 'Declined', severity: 'danger' },
    cancelled: { label: 'Cancelled', severity: 'secondary' },
};

/** The same as the dot of a UiState. */
export const LETTER_TONES = { pending: 'warn', issued: 'in', declined: 'danger', cancelled: 'off' };

/** How far away a date is, with a colour for how soon someone has to act. */
export function daysLeft(days) {
    if (days < 0) return { label: days === -1 ? 'Expired yesterday' : `Expired ${-days} days ago`, severity: 'danger' };
    if (days === 0) return { label: 'Today', severity: 'danger' };

    return { label: days === 1 ? 'Tomorrow' : `${days} days left`, severity: days <= 30 ? 'warn' : 'secondary' };
}

/** `90, 60 30` as days, the most first, each once. Null when there is something else in it. */
export function daysFrom(text) {
    const parts = text.split(/[\s,;]+/).filter(Boolean);
    if (!parts.length || parts.some((part) => !/^\d{1,3}$/.test(part) || Number(part) < 1 || Number(part) > 365)) return null;

    return [...new Set(parts.map(Number))].sort((a, b) => b - a);
}

/** `2026-11` as a short month, whatever the time zone. */
export const monthName = (month) => new Intl.DateTimeFormat(undefined, { month: 'short' }).format(new Date(Number(month.slice(0, 4)), Number(month.slice(5, 7)) - 1, 1));

/** A file name cannot have the slashes a number may have. */
export const letterFile = (number) => `${String(number || 'letter').replace(/[^\p{L}\p{N}.-]+/gu, '-')}.pdf`;

/** The rows of the dashboard's calendar, by the keys that app/Services/Hr/Overview.php gives. */
export const AHEAD = {
    visa: { label: 'Visas', icon: 'pi pi-globe' },
    national_id: { label: 'National IDs', icon: 'pi pi-id-card' },
    passport: { label: 'Passports', icon: 'pi pi-book' },
    contract: { label: 'Contracts', icon: 'pi pi-file' },
    probation: { label: 'Probations', icon: 'pi pi-hourglass' },
    document: { label: 'Documents', icon: 'pi pi-paperclip' },
    leaving: { label: 'Last days', icon: 'pi pi-sign-out' },
};

/** One mark for each person of a department, or for each few: in, on leave, not in. Without attendance nobody is `not in`. */
export function marksOf({ count, here, away }, each = 1) {
    const total = Math.max(1, Math.round(count / each));
    const inside = here ? Math.max(1, Math.round(here / each)) : 0;
    const out = Math.min(total - Math.min(inside, total), away ? Math.max(1, Math.round(away / each)) : 0);

    return Array.from({ length: total }, (_, index) => (index < inside ? 'here' : index < inside + out ? 'away' : here === null ? 'known' : ''));
}

/** A line that steps from month to month, in a box of 120 by 40. It does not start at zero, so the figures stand beside it. */
export function stepsOf(totals) {
    const [least, most] = [Math.min(...totals), Math.max(...totals)];
    const width = 120 / totals.length;
    const y = (total) => (most === least ? 20 : 34 - ((total - least) / (most - least)) * 28);
    const path = totals.map((total, index) => `${index ? 'V' : 'M0 '}${y(total).toFixed(2)}H${((index + 1) * width).toFixed(2)}`).join('');

    return { path, area: `${path}V40H0Z` };
}
