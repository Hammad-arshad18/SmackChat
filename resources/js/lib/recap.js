import { dayAfter } from './ahead.js';

/** Which part of a conversation a summary is of: what is new, a day, or the last seven. Days are `YYYY-MM-DD`. */

const WEEK = 7;

/** The first and the last day of a choice. What is new has none: it begins at a message. */
export function recapDays(choice, today, date = '') {
    return {
        today: { from: today, to: today },
        yesterday: { from: dayAfter(today, -1), to: dayAfter(today, -1) },
        week: { from: dayAfter(today, 1 - WEEK), to: today },
        date: date ? { from: date, to: date } : null,
    }[choice] || null;
}

/**
 * Whether a choice can have anything in it, when the last message is of the day `newest`. Without one nobody
 * knows, and every choice stays open.
 */
export function recapHas(choice, today, newest) {
    const days = recapDays(choice, today);

    return !days || !newest || newest >= days.from;
}

/** The moments a day begins and the one after it, by the clock of this device, as the days of a chat are. */
export function recapMoments({ from, to }) {
    const begins = (day) => {
        const [year, month, date] = day.split('-').map(Number);

        return new Date(year, month - 1, date).toISOString();
    };

    return { from: begins(from), to: begins(dayAfter(to, 1)) };
}

/** The period that someone named when they asked for a summary in words. Null when they did not. */
export function recapAsked(text) {
    const asked = String(text || '').toLowerCase();
    if (/\byesterday\b/.test(asked)) return 'yesterday';
    if (/\b(?:week|(?:7|seven) days)\b/.test(asked)) return 'week';
    if (/\btoday\b/.test(asked)) return 'today';

    // "New" alone can be anything: the new pricing, the new office.
    return /\b(?:what(?:'?s| is) new|new messages?|unread|i(?:'ve| have)? missed|catch me up)\b/.test(asked) ? 'new' : null;
}
