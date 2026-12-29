import { minutesLabel, money } from '../time.js';

/** Words and money for payroll. Amounts are whole numbers of the currency's smallest unit, as the server has them. */

/** app/Support/Money.php has the same two lists; change both. */
const NO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

/** The largest amount the server takes: Money::MAX. */
export const MOST_UNITS = 100_000_000_000;

export function decimalsOf(currency) {
    if (NO_DECIMALS.includes(currency)) return 0;

    return THREE_DECIMALS.includes(currency) ? 3 : 2;
}

/** What someone typed, 1234.5, as the whole number the server takes. */
export const toUnits = (value, currency) => (value === null || value === undefined || value === '' ? null : Math.round(Number(value) * 10 ** decimalsOf(currency)));
export const fromUnits = (amount, currency) => (amount === null || amount === undefined ? null : amount / 10 ** decimalsOf(currency));
export const payMoney = (amount, currency) => money(amount, currency, decimalsOf(currency));

/** All the currencies the browser knows, for a list to choose from. */
export function currencies() {
    let codes = ['USD', 'EUR', 'GBP', 'AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'INR', 'PKR', 'EGP', 'JOD', 'PHP'];
    try {
        codes = Intl.supportedValuesOf('currency');
    } catch {
        /* an older browser: the short list */
    }
    const names = typeof Intl.DisplayNames === 'function' ? new Intl.DisplayNames(undefined, { type: 'currency' }) : null;

    return codes.map((code) => ({ value: code, label: names ? `${code} · ${names.of(code)}` : code }));
}

export const STATUS = {
    draft: { label: 'Draft', severity: 'secondary' },
    submitted: { label: 'Waiting for approval', severity: 'warn' },
    approved: { label: 'Approved', severity: 'info' },
    paid: { label: 'Paid', severity: 'success' },
    cancelled: { label: 'Cancelled', severity: 'secondary' },
};

export const REQUEST_STATUS = {
    pending: { label: 'Waiting', severity: 'warn' },
    approved: { label: 'Approved', severity: 'success' },
    rejected: { label: 'Declined', severity: 'danger' },
    paid: { label: 'Paid', severity: 'success' },
};

export const FREQUENCIES = [
    { value: 'monthly', label: 'Every month' },
    { value: 'twice_a_month', label: 'Twice a month' },
    { value: 'two_weeks', label: 'Every two weeks' },
    { value: 'weekly', label: 'Every week' },
];

export const BASES = [
    { value: 'monthly', label: 'By the month', each: 'a month' },
    { value: 'daily', label: 'By the day', each: 'a day' },
    { value: 'hourly', label: 'By the hour', each: 'an hour' },
];

export const PAY_METHODS = [
    { value: 'bank', label: 'Bank transfer' },
    { value: 'cash', label: 'Cash' },
    { value: 'cheque', label: 'Cheque' },
];

export const LOAN_KINDS = [
    { value: 'advance', label: 'Salary advance' },
    { value: 'loan', label: 'Loan' },
];

export const ITEM_KINDS = [
    { value: 'earning', label: 'Earning', help: 'Added to pay.' },
    { value: 'deduction', label: 'Deduction', help: 'Taken off pay, like a tax.' },
    { value: 'employer', label: 'Paid by the company', help: 'On top of pay. It is not taken from the person.' },
];

export const labelOf = (list, value) => list.find((row) => row.value === value)?.label ?? value;

/** Lines that make net pay smaller. */
export const isMinus = (line) => ['reduction', 'deduction', 'repayment'].includes(line.kind);

/** The parts of a payslip, in the order they are read. Empty ones are left out. */
export function slipParts(slip) {
    const of = (...kinds) => slip.lines.filter((line) => kinds.includes(line.kind));

    return [
        { title: 'Earnings', lines: of('earning', 'reduction'), sum: { label: 'Gross pay', amount: slip.totals.gross } },
        { title: 'Deductions', lines: of('deduction'), sum: { label: 'Deductions', amount: -slip.totals.deductions } },
        { title: 'Expenses and loans', lines: of('expense', 'advance', 'repayment', 'rounding') },
        { title: 'Paid by the company on top', lines: of('employer'), aside: true },
    ].filter((part) => part.lines.length);
}

const dayMonth = (date) => new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' }).format(new Date(`${date}T12:00:00`));

/** More dates than this stand in a list of their own that opens. */
export const DAYS_INLINE = 2;

/** The dates a deduction is for, with how much of each. PayslipWords has the same for paper and Excel. */
export const dayRows = (line) => (line.days || []).map((day, index) => ({
    key: `${day.date}-${index}`,
    date: new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date(`${day.date}T12:00:00`)),
    amount: day.minutes ? minutesLabel(day.minutes) : day.units < 2 ? 'Half day' : '',
}));

/** All of them in a few words: "20 days · 13h 2m". */
export function daySummary(line) {
    const list = line.days || [];
    const sum = (key) => list.reduce((total, day) => total + (day[key] || 0), 0);
    const minutes = sum('minutes');
    const count = minutes ? list.length : sum('units') / 2;

    return [`${count} ${count === 1 ? 'day' : 'days'}`, minutes ? minutesLabel(minutes) : ''].filter(Boolean).join(' · ');
}

/** Why less was taken than the rules make. */
export const agreedText = (line, currency) => (line.agreed
    ? `Agreed ${dayMonth(line.agreed.on)}${line.agreed.by ? ` by ${line.agreed.by}` : ''}${line.agreed.approved_by && line.agreed.approved_by !== line.agreed.by ? `, approved by ${line.agreed.approved_by}` : ''}, instead of ${payMoney(line.agreed.was, currency)}: ${line.agreed.reason}`
    : '');

/** What was asked for or agreed on in a payroll, for its history. */
export function adjustmentTitle(row) {
    const was = payMoney(row.was, row.currency);
    if (row.amount === null) return `${row.label}: all of ${was} again`;

    if (row.removes) return row.status === 'approved' ? `${row.label}: removed, was ${was}` : `${row.label}: remove ${was}`;

    return `${row.label}: ${payMoney(row.amount, row.currency)} instead of ${was}`;
}
export const ADJUSTMENT_STATUS = {
    waiting: { label: 'Waiting for approval', severity: 'warn' },
    approved: { label: 'Approved', severity: 'success' },
    declined: { label: 'Declined', severity: 'danger' },
    withdrawn: { label: 'Taken back', severity: 'secondary' },
};

const days = (count, one, many) => (count === 1 ? one : many.replace('#', count));

/** What a problem means and what to do about it. */
export function problemText(problem) {
    const count = problem.count;

    return {
        no_salary: 'No salary is set for this period.',
        missing_rate: 'Enter the exchange rate for their currency.',
        below_zero: 'Deductions are larger than their pay.',
        missing_checkout: days(count, 'One day has no check-out, so it counts no hours.', '# days have no check-out, so they count no hours.'),
        needs_review: days(count, 'One attendance day waits for review.', '# attendance days wait for review.'),
        open: days(count, 'One day is still running, so its hours are not counted yet.', '# days are not closed yet, so their hours are not counted.'),
        pending_leave: days(count, 'One leave request is not decided yet.', '# leave requests are not decided yet.'),
        no_account: 'No bank details yet.',
        deduction_waiting: 'A change of a deduction waits for approval. Until then this payroll cannot be submitted.',
        agreed_changed: 'A deduction changed after a smaller amount was agreed on. What was added since is taken in full. Look at it once more.',
        loan_currency: 'They have a loan in another currency. Settle it by hand.',
    }[problem.code] || problem.code;
}

/** What is not like the payslip before. */
export function changeText(change, currency) {
    const by = change.own ? ' by themself' : change.by ? ` by ${change.by}` : '';
    const approved = change.approved_by && change.approved_by !== change.by ? `, approved by ${change.approved_by}` : '';

    switch (change.code) {
        case 'new': return 'New in payroll';
        case 'salary': return change.before === null ? `Salary set${by}` : `Salary changed${by}, was ${payMoney(change.before, currency)}`;
        case 'items': return `Their own pay items changed${by}: an allowance or a deduction is another amount, or off`;
        case 'account': return `Bank details changed${by}`;
        case 'removed': return `${change.label} of ${payMoney(change.before, currency)}, removed${by}${approved}. ${change.reason}`;
        case 'agreed': return `${change.label}: ${payMoney(change.now, currency)} instead of ${payMoney(change.before, currency)}, changed${by}${approved}. ${change.reason}`;
        case 'entry': return `${change.label}, added${by}`;
        case 'net': return `Net pay ${change.percent > 0 ? 'up' : 'down'} ${Math.abs(change.percent)}%, was ${payMoney(change.before, currency)}`;
        default: return change.code;
    }
}

/** Set up in one sentence: "5% of basic pay", "50 a month". */
export function itemSummary(item, currency, items = []) {
    const config = item.config;
    const base = config.of === 'items'
        ? (config.items || []).map((id) => (id === 'basic' ? 'basic pay' : items.find((other) => other.id === id)?.name)).filter(Boolean).join(' + ')
        : { basic: 'basic pay', gross: 'gross pay', taxable: 'taxable pay' }[config.of || 'taxable'];

    return {
        fixed: () => `${payMoney(config.amount, currency)} a month`,
        percent: () => `${config.percent}% of ${base}`,
        rate: () => `${payMoney(config.amount, currency)} for each ${{ hour: 'hour worked', day: 'day worked', unit: 'unit' }[config.per]}`,
        bands: () => `${config.bands.length} ${config.bands.length === 1 ? 'step' : 'steps'}, up to ${Math.max(...config.bands.map((band) => band.percent))}% of ${base}`,
    }[item.method]();
}
