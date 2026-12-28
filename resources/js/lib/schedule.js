/** The breaks an office can choose from, in minutes. */
export const BREAKS = [
    { label: 'No break', value: 0 },
    { label: '15 minutes', value: 15 },
    { label: '30 minutes', value: 30 },
    { label: '45 minutes', value: 45 },
    { label: '1 hour', value: 60 },
    { label: '1 hour 30 minutes', value: 90 },
    { label: '2 hours', value: 120 },
];

const DAY = 86400000;
const RAMADAN = '9';

/**
 * The Ramadan that is on or comes next, by the Umm al-Qura calendar every browser carries. The moon
 * can move either end by a day, so these are dates to start from.
 *
 * @param {string} today YYYY-MM-DD
 * @returns {{ starts_on: string, ends_on: string } | null}
 */
export function nextRamadan(today) {
    const month = new Intl.DateTimeFormat('en-u-ca-islamic-umalqura', { month: 'numeric', timeZone: 'UTC' });
    if (month.resolvedOptions().calendar !== 'islamic-umalqura') return null;

    const isRamadan = (time) => month.format(time) === RAMADAN;
    const iso = (time) => new Date(time).toISOString().slice(0, 10);
    let time = Date.parse(`${today}T12:00:00Z`);
    if (isRamadan(time)) {
        while (isRamadan(time - DAY)) time -= DAY;
    } else {
        for (let left = 400; !isRamadan(time); left -= 1) {
            if (!left) return null;
            time += DAY;
        }
    }
    const first = time;
    while (isRamadan(time + DAY)) time += DAY;

    return { starts_on: iso(first), ends_on: iso(time) };
}

const minutes = (clock) => clock.split(':').reduce((sum, part) => sum * 60 + Number(part), 0);

/** What a day with these hours asks for, or 0 while they make no sense yet. */
export function expectedMinutes({ work_start: start, work_end: end, break_allowance_minutes: pause }) {
    return start && end ? Math.max(0, minutes(end) - minutes(start) - (pause || 0)) : 0;
}
