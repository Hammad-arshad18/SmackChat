/**
 * Time as ticks, like the marks on a ruler. A day is one tick for every few minutes, and a number of
 * days is one tick for each. `DayRuler.vue` and `UiTicks.vue` draw them.
 */

const inside = (spans, from, to) => spans.reduce((sum, [start, end]) => sum + Math.max(0, Math.min(end, to) - Math.max(start, from)), 0);

/**
 * The ticks of a day between two moments, in minutes since midnight. Each says what most of it was:
 * `work`, `rest`, `gone` (nothing was recorded) or `ahead`. `hour` is one that begins an hour, and `now`
 * the one that is running.
 */
export function dayTicks({ from, to }, { worked = [], breaks = [], now = null, step = 10 } = {}) {
    const ticks = [];

    for (let at = from; at < to; at += step) {
        const end = at + step;
        const work = inside(worked, at, end);
        const rest = inside(breaks, at, end);
        const kind = work && work >= rest ? 'work' : rest ? 'rest' : now !== null && end <= now ? 'gone' : 'ahead';

        ticks.push({ at, kind, hour: at % 60 === 0, now: now !== null && at <= now && now < end });
    }

    return ticks;
}

/**
 * An amount out of a whole as ticks, each filled from 0 to 1. One tick is one of the whole (a day of
 * leave), or a share of it when there would be more than `most`.
 */
export function amountTicks(amount, whole, most = 30) {
    if (!(whole > 0)) return [];
    const count = Math.max(1, Math.min(Math.ceil(whole), most));
    const each = whole / count;

    return Array.from({ length: count }, (_, index) => Math.min(1, Math.max(0, (amount - index * each) / each)));
}
