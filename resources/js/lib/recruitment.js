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
    offer_sent: 'Offer emailed to the candidate',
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

/** "1 February 2027", from a day as the API speaks it. */
export const longDay = (day) => new Intl.DateTimeFormat('en-GB', { timeZone: 'UTC', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(`${day}T00:00:00Z`));

/**
 * The terms of an offer as the table in its email, in the order someone reads them. `salary` is the amount
 * in words, and is only given by someone who sees amounts and chose to put it in.
 */
export function offerDetails({ title, department, type, office, startOn, salary, answerBy }) {
    return [
        ['Position', title],
        ['Department', department],
        ['Employment', type],
        ['Office', office],
        ['First day', startOn ? longDay(startOn) : ''],
        ['Salary', salary],
        ['Please answer by', answerBy ? longDay(answerBy) : ''],
    ].filter(([, value]) => value && String(value).trim()).map(([label, value]) => ({ label, value: String(value).trim() }));
}

/** The offer itself. The terms are in the table under it, so the text does not repeat them. */
export function offerMail({ candidate, title, company, letter, answers, answerBy, sender, senderTitle }) {
    const by = answerBy ? ` by ${longDay(answerBy)}` : '';

    return {
        subject: `Job offer: ${title} at ${company}`,
        body: [
            `Dear ${first(candidate)},`,
            '',
            `Thank you for the time you gave us and for everything you shared in our conversations. We enjoyed meeting you, and we are delighted to offer you the position of ${title} at ${company}.`,
            '',
            `The main terms are in the table below.${letter ? ' The full offer letter is attached to this email: please read it carefully, as it has the complete terms.' : ''}`,
            '',
            answers
                ? `To answer, use the Accept or Decline button below${by}. If you have questions or would like to talk anything through first, simply reply to this email.`
                : `Please reply to this email${by} to let us know your decision, or if you have questions or would like to talk anything through first.`,
            '',
            'We very much hope you will join us.',
            '',
            'Kind regards,',
            ...[sender, senderTitle, company].filter(Boolean),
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

/**
 * What an AI can be asked to write here: `kind` is the key the server knows (RecruitmentWriter::KINDS).
 * `role` and `rules` are for the AI on the device, which gets no more than these lines.
 */
export const AI_KINDS = {
    description: {
        noun: 'description', ask: 'What is the job about?', change: 'Say how to change it', start: 'Write it from the job title',
        role: 'You help a recruiter write what a job is, for a job opening of their company: what the person will do and with whom.',
        rules: 'Never invent a salary, a benefit, a date or a promise. Write two short paragraphs, or one paragraph and a list of duties in lines that begin with "- ". Plain text, no heading. Do not list skills the job asks for.',
        ideas: [
            { label: 'Day to day', wish: 'What the person does day to day: ' },
            { label: 'The team', wish: 'They work with ' },
            { label: 'For an advert', wish: 'Written so that it can go into a job advert. The job is about ' },
        ],
    },
    requirements: {
        noun: 'requirements', ask: 'What should the person bring?', change: 'Say how to change it', start: 'Write them from the job title',
        role: 'You help a recruiter write what a job asks for, for a job opening of their company: skills, experience and languages.',
        rules: 'Write a list of five to nine lines that begin with "- ", what is a must first. Plain text, no heading. Ask for nothing about age, gender, nationality, religion, marital status or health. Do not describe the job itself.',
        ideas: [
            { label: 'Must have', wish: 'They must have ' },
            { label: 'Good to have', wish: 'Good to have, not a must: ' },
            { label: 'Languages', wish: 'Languages: ' },
        ],
    },
    email: {
        noun: 'message', ask: 'Say what the email should say', change: 'Say how to change it', start: '',
        role: 'You help a recruiter write an email to someone who applied for a job at their company. The candidate reads it.',
        rules: 'Never invent a fact, a time, a place, an amount or a promise. Keep the greeting and the sign-off. Write the body only, in plain text with an empty line between paragraphs, without a subject line.',
        ideas: [],
    },
};

/** The changes an AI can make to a text. RecruitmentWriter::ACTIONS has the same keys, and RecruitmentTest compares them. */
export const RECRUIT_AI_ACTIONS = [
    { value: 'improve', label: 'Improve', task: 'Make the text clearer and better to read. Keep what it says.' },
    { value: 'shorter', label: 'Shorter', task: 'Make the text shorter. Keep every fact.' },
    { value: 'formal', label: 'More formal', task: 'Make the text more formal. Keep what it says.' },
    { value: 'friendly', label: 'Friendlier', task: 'Make the text warmer and more friendly, still right for a company. Keep what it says.' },
    { value: 'spelling', label: 'Fix spelling', task: 'Correct spelling and grammar only. Change nothing else.' },
];

/**
 * A text without the sentences and lines it says twice. A small model on a device goes round in
 * circles when it has little to go on: what it said once stays, the echo goes.
 */
export function withoutRepeats(text) {
    const seen = new Set();
    const once = (piece) => {
        const key = piece.trim().toLowerCase();
        if (key.length < 12) return true;
        if (seen.has(key)) return false;
        seen.add(key);

        return true;
    };

    return String(text || '').split('\n')
        .map((line) => (line.trim() && !once(line) ? null : (line.match(/[^.!?]+[.!?]*\s*/g) || [line]).filter((part, index, all) => all.length === 1 || once(part)).join('').trimEnd()))
        .filter((line) => line !== null)
        .join('\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}
