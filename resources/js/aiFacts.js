import api from '@/api';
import { awayLabel, leaveDates } from '@/lib/leave';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay, formatFullDay, isoDateInZone } from '@/time';

/**
 * What this device knows for the AI on it: who is writing, where to, the people, the shift, the person's own
 * leave and the holidays. It stays here. lib/aiText.js picks what a request is about, so most of it is not even
 * shown to the model. The leave and the schedule are asked for as the pages do, and only when a request is
 * about them; what was asked of the AI is in no request.
 */
const KEEP = 5 * 60 * 1000;
let known = { slug: '', at: 0, leave: null, holidays: [] };

const ABOUT_TIME_OFF = /\b(leave|vacation|holidays?|days? off|time off|off (?:on|from|until)|away|annual|sick|out of office|ooo)\b/i;

async function timeOff(office) {
    if (known.slug === office.slug && Date.now() - known.at < KEEP) return known;
    const [leave, schedule] = await Promise.all([
        api.get(`/workspaces/${office.slug}/leave`).then(({ data }) => data).catch(() => null),
        api.get(`/workspaces/${office.slug}/schedule`).then(({ data }) => data.schedule).catch(() => null),
    ]);
    const today = isoDateInZone(office.workspace.timezone);
    // Only what was approved: nobody should announce leave that may be declined. Never why someone is off.
    known = {
        slug: office.slug,
        at: Date.now(),
        leave: leave && {
            ahead: leave.mine.filter((row) => row.end_date >= today && row.status === 'approved').toReversed()
                .map((row) => `I am on ${row.type.toLowerCase()} ${row.start_date === row.end_date ? 'on' : 'from'} ${leaveDates(row.start_date, row.end_date, row.half)}.`),
            left: leave.balances.filter((row) => row.remaining > 0).map((row) => `I have ${row.remaining} days of ${row.name.toLowerCase()} left.`),
        },
        holidays: (schedule?.holidays || []).filter((day) => day.observed_on >= today).slice(0, 2).map((day) => `${formatDay(day.observed_on)} is a holiday, ${day.name}.`),
    };

    return known;
}

const shiftFact = (today) => {
    if (today?.status === 'on_break') return 'I am on a break.';
    if (today?.status === 'open') return `I have been at work since ${formatClock(today.check_in_at)}.`;

    return today?.status === 'completed' ? 'I have checked out for today.' : '';
};

/** Names the AI may meet in a text, so that a mention stays one. */
export const knownNames = () => useOfficeStore().members.map((person) => person.name);

export async function factsAbout(request, { channelSlug = '' } = {}) {
    const office = useOfficeStore();
    const me = useAuthStore().user;
    const channel = office.channels.find((item) => item.slug === channelSlug);
    const off = ABOUT_TIME_OFF.test(request) ? await timeOff(office) : null;

    return {
        me: { name: me.name, title: me.title },
        company: office.workspace.name,
        today: formatFullDay(),
        place: channel ? { label: channel.type === 'dm' ? channel.label : `#${channel.label.replace(/^#/, '')}`, type: channel.type, topic: channel.topic } : null,
        people: office.members.filter((person) => person.id !== me.id).map((person) => ({ name: person.name, title: person.title, away: person.leave ? awayLabel(person.leave) : '' })),
        shift: shiftFact(office.today),
        leave: off?.leave,
        holidays: off?.holidays,
    };
}
