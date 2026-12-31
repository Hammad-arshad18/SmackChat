<script setup>
/** The person's own day in one row: worked, how far that is, the week, and the leave they have left. */
import { computed } from 'vue';
import { leftLabel } from '@/lib/leave';
import { useShift } from '@/shift';
import { formatClock, minutesLabel } from '@/time';

const props = defineProps({
    week: { type: Number, required: true },
    weekExpected: { type: Number, required: true },
    // The kinds of leave with a quota; the first is the one that is shown. TodayLeave has all of them.
    balances: { type: Array, default: () => [] },
    // `today` of the schedule: a holiday or a day off is known before anyone checks in.
    today: { type: Object, default: null },
});
const { status, worked, progress, left, overtime, since, events, plan, note, actions, busy, punch, breaks } = useShift();
const leave = computed(() => props.balances.find((row) => row.remaining !== null));
const PUNCHES = { check_in: 'In', break_in: 'break', break_out: 'back', check_out: 'out' };
const punches = computed(() => events.value.map((event) => `${PUNCHES[event.type]} ${formatClock(event.happened_at)}`).join(', '));
/** What is special about today comes before how the day is planned. */
const about = computed(() => note.value || (props.today?.holiday ? `Holiday: ${props.today.holiday}` : props.today?.non_working_day ? 'Outside the working week' : plan.value));
const free = computed(() => !worked.value && status.value === 'idle' && Boolean(props.today && !props.today.office_open));
const line = computed(() => {
    if (free.value) return 'No office hours today';
    if (overtime.value) return `${minutesLabel(overtime.value)} of overtime`;
    if (status.value === 'completed') return 'Done for today';

    return `${minutesLabel(left.value)} to go`;
});
</script>

<template>
    <section class="shift" aria-label="Your shift">
        <div class="figure main">
            <span>Worked today</span>
            <strong>{{ minutesLabel(worked) }}</strong>
        </div>
        <div class="way">
            <div class="way-words"><span>{{ since ? `Checked in at ${since}` : 'Not checked in' }}<template v-if="breaks">, {{ minutesLabel(breaks) }} break</template></span><span>{{ line }}</span></div>
            <div class="way-line" role="img" :aria-label="`${progress} percent of the day worked`"><span :style="{ width: `${progress}%` }" /></div>
            <p v-if="events.length > 1">{{ punches }}</p>
            <p>{{ about }}</p>
        </div>
        <div class="figure"><span>This week</span><strong>{{ minutesLabel(week) }}</strong><small>of {{ minutesLabel(weekExpected) }}</small></div>
        <div v-if="leave" class="figure"><span>{{ leave.name }} left</span><strong>{{ leftLabel(leave).replace(/ left$/, '') }}</strong><small v-if="leave.pending">{{ leave.pending }} waiting</small></div>
        <div v-if="actions.length" class="do">
            <Button v-for="action in actions" :key="action.punch" :label="action.label" :severity="action.main ? undefined : 'secondary'" :loading="busy === action.punch" :disabled="Boolean(busy)" @click="punch(action.punch)" />
        </div>
    </section>
</template>

<style scoped>
.shift {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 14px 36px;
    padding: 18px 20px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
}

.figure > :is(span, small) {
    display: block;
    color: var(--muted);
}

.figure strong {
    display: block;
    color: var(--ink);
    font-size: var(--type-xl);
    line-height: 1.5;
}

.figure.main strong {
    font-size: var(--type-3xl);
    line-height: 1.2;
    letter-spacing: -0.02em;
}

.way { flex: 1 1 260px; min-width: 0; }

.way-words {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 7px;
}

.way-words > :last-child,
.way p { color: var(--muted); }

.way p { margin-top: 5px; font-size: var(--type-sm); }

.way-line {
    height: 8px;
    overflow: hidden;
    border-radius: 4px;
    background: var(--bar-track);
}

.way-line span {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--bar);
    transition: width var(--motion-slow) var(--curve-out);
}

.reduce-motion .way-line span { transition: none; }

/* The top bar has the buttons, but not all of them on a phone. */
.do { display: none; }

@media (max-width: 640px) {
    .do {
        display: flex;
        flex: 1 1 100%;
        gap: 8px;
    }

    .do .p-button { flex: 1; }
}
</style>
