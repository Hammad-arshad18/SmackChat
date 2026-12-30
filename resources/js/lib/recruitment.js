/**
 * Words for recruitment, and what can be worked out without the server. The keys are in
 * app/Models/JobOpening.php, JobApplication.php, Candidate.php and Interview.php; change both.
 */

const option = (value, label) => ({ value, label });

export const STAGES = [
    { value: 'applied', label: 'Applied', severity: 'secondary' },
    { value: 'shortlisted', label: 'Shortlisted', severity: 'info' },
    { value: 'interview', label: 'Interview', severity: 'info' },
    { value: 'offer', label: 'Offer', severity: 'warn' },
    { value: 'hired', label: 'Hired', severity: 'success' },
    { value: 'rejected', label: 'Rejected', severity: 'danger' },
    { value: 'withdrawn', label: 'Withdrew', severity: 'secondary' },
];
/** The ones a candidate is moved between by hand. */
export const ACTIVE_STAGES = STAGES.slice(0, 4);
export const stageOf = (value) => STAGES.find((stage) => stage.value === value) ?? { value, label: value, severity: 'secondary' };

const OPENING_STATUS = {
    draft: { label: 'Draft', severity: 'secondary' },
    open: { label: 'Open', severity: 'success' },
    on_hold: { label: 'On hold', severity: 'warn' },
    closed: { label: 'Closed', severity: 'secondary' },
    filled: { label: 'Filled', severity: 'info' },
};
export const openingStatus = (value) => OPENING_STATUS[value] ?? { label: value, severity: 'secondary' };

export const SOURCES = [
    option('linkedin', 'LinkedIn'), option('indeed', 'Indeed'), option('referral', 'Referral'), option('website', 'Company website'),
    option('agency', 'Agency'), option('walk_in', 'Walk-in'), option('internal', 'Internal'), option('other', 'Other'),
];
export const sourceLabel = (value) => SOURCES.find((source) => source.value === value)?.label ?? '';

export const INTERVIEW_KINDS = [option('video', 'Video call'), option('phone', 'Phone'), option('onsite', 'On site')];
export const kindLabel = (value) => INTERVIEW_KINDS.find((kind) => kind.value === value)?.label ?? value;
/** What the field under the kind asks for. */
export const placeLabel = (kind) => ({ video: 'Link to the call', phone: 'Number to call (optional)', onsite: 'Where' })[kind] ?? 'Where';

export const RATINGS = [
    { value: 4, label: 'Strong yes', severity: 'success' },
    { value: 3, label: 'Yes', severity: 'success' },
    { value: 2, label: 'Not sure', severity: 'warn' },
    { value: 1, label: 'No', severity: 'danger' },
];
export const ratingOf = (value) => RATINGS.find((rating) => rating.value === value) ?? null;

export const OFFER_BASES = [option('month', 'a month'), option('year', 'a year'), option('hour', 'an hour')];
export const OFFER_STATUS = { made: 'Offer made', accepted: 'Offer accepted', declined: 'Offer declined' };

/** Tock's match, from 1 to 5. */
export const MATCH = { 1: 'Does not match', 2: 'Matches little', 3: 'Matches in part', 4: 'Matches well', 5: 'Matches all of it' };
export const matchSeverity = (rating) => (rating >= 4 ? 'success' : rating === 3 ? 'warn' : 'secondary');

export const HIRE_STATE = {
    invited: 'Invited. They are an employee once they accept.',
    expired: 'The invite ran out before they accepted.',
    joined: 'Works here now.',
};

const EVENTS = {
    added: 'Added',
    note: 'Note',
    interview: 'Interview planned',
    interview_off: 'Interview cancelled',
    feedback: 'Gave interview feedback',
    offer: 'Offer changed',
    offer_accepted: 'The candidate accepted the offer',
    offer_declined: 'The candidate declined the offer',
    offer_made: 'Offer is open again',
    emailed: 'Emailed the candidate',
    screened: 'CV read by the AI',
    invited: 'Invite sent again',
    joined: 'Joined the company',
};
/** One line of the history. */
export const eventLabel = (event) => (event.type === 'stage' ? `Moved to ${stageOf(event.stage).label}` : EVENTS[event.type] ?? event.type);

/** A day and a clock time in the company's own time, as the forms take and send them. */
export function companyClock(iso, timeZone) {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
        .formatToParts(new Date(iso)).map((part) => [part.type, part.value]));

    return { day: `${parts.year}-${parts.month}-${parts.day}`, time: `${parts.hour}:${parts.minute}` };
}

/** "Wed 30 Dec 2026, 10:00", by the clock of the company. */
export const interviewTime = (iso, timeZone) => new Intl.DateTimeFormat('en-GB', { timeZone, weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
    .format(new Date(iso)).replace(' at ', ', ');

const EMAIL = /[\w.+-]+@[\w-]+(?:\.[\w-]+)+/;
const PHONE = /(?:\+|00)?\d[\d\s().-]{7,}\d/g;
/** "2015 - 2024" is when someone worked somewhere. */
const YEARS = /^(?:19|20)\d{2}\s*[-.]\s*(?:19|20)\d{2}$/;
/** Headings a CV starts with, which are not the person. */
const NOT_A_NAME = /^(curriculum|resume|résumé|cv|profile|personal|contact|summary|objective|about|page)\b/i;

/** A file name as a name: "sam-rivera_cv (2).pdf" is "Sam Rivera". */
export function nameFromFile(fileName) {
    const words = fileName.replace(/\.[^.]+$/, '').replace(/[_\-.()[\]\d]+/g, ' ').split(/\s+/)
        .filter((word) => word && !/^(cv|resume|résumé|curriculum|vitae|final|new|updated|copy|latest)$/i.test(word));

    return words.map((word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase()).join(' ').slice(0, 120);
}

/**
 * Who a CV is of, as far as its text says: a guess for the person to check, never a fact.
 * Without text the name comes from the file name.
 */
export function guessCandidate(text, fileName = '') {
    const lines = (text || '').split('\n').map((line) => line.trim()).filter(Boolean);
    const named = lines.slice(0, 8).find((line) => {
        const words = line.split(/\s+/);

        return words.length >= 2 && words.length <= 4 && !NOT_A_NAME.test(line) && words.every((word) => /^[\p{L}][\p{L}.'’-]*$/u.test(word));
    });
    const name = named ? named.split(/\s+/).map((word) => (word === word.toUpperCase() ? word.charAt(0) + word.slice(1).toLowerCase() : word)).join(' ') : nameFromFile(fileName);
    const phone = ((text || '').match(PHONE) ?? []).map((found) => found.replace(/\s+/g, ' ').trim())
        .find((found) => found.replace(/\D/g, '').length >= 8 && !YEARS.test(found)) ?? '';

    return { name, email: (text || '').match(EMAIL)?.[0].toLowerCase() ?? '', phone };
}

const first = (name) => name.trim().split(/\s+/)[0] || 'there';

/** What a recruiter starts from when they write to a candidate. They read and change it before it goes. */
export function interviewMail({ candidate, opening, company, when, kind, place, minutes, sender }) {
    const where = kind === 'onsite' ? (place ? `at ${place}` : 'at our office') : kind === 'video' ? (place ? `by video call: ${place}` : 'by video call') : 'by phone';

    return {
        subject: `Interview for ${opening} at ${company}`,
        body: [
            `Dear ${first(candidate)},`,
            '',
            `Thank you for applying for ${opening} at ${company}. We would like to meet you for an interview.`,
            '',
            `When: ${when}`,
            `How: ${where}`,
            `It takes about ${minutes} minutes. The time is also in the attached calendar file.`,
            '',
            'Please reply to this email to confirm, or to ask for another time.',
            '',
            'Kind regards,',
            sender,
        ].join('\n'),
    };
}

export function rejectionMail({ candidate, opening, company, sender }) {
    return {
        subject: `Your application for ${opening} at ${company}`,
        body: [
            `Dear ${first(candidate)},`,
            '',
            `Thank you for your interest in ${opening} at ${company}, and for the time you gave us.`,
            '',
            'After careful consideration we have decided not to take your application further this time.',
            '',
            'We wish you every success.',
            '',
            'Kind regards,',
            sender,
        ].join('\n'),
    };
}

export function cancelledMail({ candidate, opening, company, when, sender }) {
    return {
        subject: `Your interview for ${opening} at ${company}`,
        body: [`Dear ${first(candidate)},`, '', `We are sorry: the interview on ${when} cannot take place. We will be in touch about what comes next.`, '', 'Kind regards,', sender].join('\n'),
    };
}
