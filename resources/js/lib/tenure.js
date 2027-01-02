const many = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

/** How long someone has been here, from one day to another (both `YYYY-MM-DD`): whole months, then years and months. */
export function tenureOf(since, today) {
    if (!since || !today || since > today) return '';
    const [year, month, day] = since.split('-').map(Number);
    const [thisYear, thisMonth, thisDay] = today.split('-').map(Number);
    const months = (thisYear - year) * 12 + (thisMonth - month) - (thisDay < day ? 1 : 0);

    if (months < 1) return 'Less than a month';
    const years = Math.floor(months / 12);
    const rest = months % 12;

    return [years && many(years, 'year'), rest && many(rest, 'month')].filter(Boolean).join(' ');
}
