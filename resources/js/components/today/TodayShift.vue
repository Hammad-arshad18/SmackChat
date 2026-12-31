<script setup>
/**
 * The person's own day, on pine: the hours so far, the day as a ruler, the week and the leave they have
 * left. The buttons of the shift are here on Today, so the top bar leaves its own out.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DayRuler from '@/components/today/DayRuler.vue';
import UiLight from '@/components/ui/UiLight.vue';
import UiRoll from '@/components/ui/UiRoll.vue';
import UiTicks from '@/components/ui/UiTicks.vue';
import { clockMinutes, minutesInZone, workedSpans } from '@/lib/clock';
import { axisOf, breakSpans } from '@/lib/floor';
import { leftLabel } from '@/lib/leave';
import { useShift } from '@/shift';
import { useOfficeStore } from '@/stores/office';
import { formatClock, minutesLabel } from '@/time';

const props = defineProps({
    week: { type: Number, required: true },
    weekExpected: { type: Number, required: true },
    // The kinds of leave with a quota; the first is the one that is shown. TodayLeave has all of them.
    balances: { type: Array, default: () => [] },
    // `today` of the schedule: a holiday or a day off is known before anyone checks in.
    today: { type: Object, default: null },
});
const office = useOfficeStore();
const { status, pending, said, worked, progress, left, overtime, since, events, plan, note, actions, busy, punch, breaks } = useShift();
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

/** The day as a ruler, by the clock of the company. */
const tick = ref(Date.now());
let timer;
onMounted(() => { timer = setInterval(() => { tick.value = Date.now(); }, 15000); });
onBeforeUnmount(() => clearInterval(timer));
const zone = computed(() => office.workspace?.timezone);
const now = computed(() => minutesInZone(new Date(tick.value), zone.value));
const marks = computed(() => events.value.map((event) => ({ type: event.type, at: minutesInZone(new Date(event.happened_at), zone.value) })));
// From a machine the hours are only known up to its last report, so an open stretch is not drawn on to now.
const until = computed(() => (pending.value ? Math.max(0, ...marks.value.map((mark) => mark.at)) : now.value));
const workedOn = computed(() => workedSpans(marks.value, until.value));
const breaksOn = computed(() => breakSpans(marks.value, until.value));
const axis = computed(() => axisOf({ start: clockMinutes(props.today?.work_start || office.workspace?.work_start) ?? 540, end: clockMinutes(props.today?.work_end || office.workspace?.work_end) ?? 1020 }, workedOn.value, now.value));
</script>

<template>
    <section class="shift" aria-label="Your shift">
        <UiLight />
        <div class="top">
            <div class="clock">
                <p class="state-line"><span class="lamp" :class="`is-${status}`" aria-hidden="true" /><template v-if="status === 'on_break'">{{ said }}</template><template v-else>{{ since ? `Checked in at ${since}` : 'Not checked in' }}<template v-if="breaks">, {{ minutesLabel(breaks) }} break</template></template></p>
                <p class="hours">
                    <span class="sr-only">Worked today: {{ minutesLabel(worked) }}</span>
                    <span aria-hidden="true"><template v-if="worked >= 60"><UiRoll :value="Math.floor(worked / 60)" /><small>h</small></template><UiRoll :value="worked % 60" :digits="worked >= 60 ? 2 : 1" /><small>m</small></span>
                </p>
                <p class="to-go">{{ line }}</p>
            </div>
            <div class="beside">
                <div class="figure">
                    <span>This week</span>
                    <strong>{{ minutesLabel(week) }} <small>of {{ minutesLabel(weekExpected) }}</small></strong>
                    <UiTicks :amount="week" :whole="weekExpected" :most="24" />
                </div>
                <div v-if="leave" class="figure">
                    <span>{{ leave.name }} left</span>
                    <strong>{{ leftLabel(leave).replace(/ left$/, '') }}<small v-if="leave.pending">, {{ leave.pending }} waiting</small></strong>
                    <UiTicks v-if="leave.remaining > 0" :amount="leave.remaining" :whole="leave.quota + leave.carried" :most="24" />
                </div>
            </div>
        </div>

        <span class="sr-only">{{ progress }} percent of the day worked</span>
        <DayRuler :axis="axis" :worked="workedOn" :breaks="breaksOn" :now="now" :live="status === 'open' && !pending" />

        <div class="foot">
            <div class="words"><p v-if="events.length > 1">{{ punches }}</p><p>{{ about }}</p></div>
            <div v-if="actions.length" class="do">
                <button v-for="action in actions" :key="action.punch" type="button" class="punch" :class="{ main: action.main || !actions.some((one) => one.main) && action.punch === 'check_out' }" :aria-busy="busy === action.punch || undefined" :disabled="Boolean(busy)" @click="punch(action.punch)">
                    <i v-if="busy === action.punch" class="pi pi-spin pi-spinner" aria-hidden="true" />{{ action.label }}
                </button>
            </div>
        </div>
    </section>
</template>

<style scoped>
.shift {
    --tick: var(--lumen);
    --tick-rest: var(--pine-dim);
    position: relative;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
    isolation: isolate;
    padding: 26px 28px 20px;
    border-radius: var(--radius-lg);
    background: var(--pine);
    box-shadow: inset 0 0 0 1px var(--pine-line), var(--rest-pine);
    color: var(--pine-ink);
}

.shift > :not(.light) { position: relative; z-index: 1; }
.shift > .sr-only { position: absolute; }

.top {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 22px 40px;
}

.state-line {
    display: flex;
    align-items: center;
    gap: 9px;
    font-weight: 500;
}

.lamp {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--pine-muted);
}

.lamp.is-open {
    background: var(--lumen);
    box-shadow: 0 0 0 4px var(--lumen-soft), 0 0 14px var(--lumen);
}

.lamp.is-on_break { background: var(--pause); box-shadow: 0 0 0 4px color-mix(in srgb, var(--pause) 18%, transparent); }

.hours {
    display: flex;
    margin: 8px 0 6px;
    font-size: var(--type-4xl);
    font-weight: 500;
    line-height: 1.05;
    letter-spacing: -0.045em;
    font-variant-numeric: normal;
}

.hours small {
    margin: 0 11px 0 4px;
    color: var(--pine-muted);
    font-size: 22px;
    font-weight: 400;
    letter-spacing: -0.02em;
}

.to-go,
.words,
.figure > span,
.figure small { color: var(--pine-muted); }

.beside {
    display: flex;
    flex-wrap: wrap;
    gap: 18px 36px;
}

.figure { display: grid; align-content: start; gap: 3px; min-width: 168px; }

.figure strong {
    margin-bottom: 7px;
    font-size: var(--type-xl);
    font-weight: 550;
    letter-spacing: -0.025em;
    white-space: nowrap;
}

.figure small {
    font-size: var(--type-base);
    font-weight: 400;
    letter-spacing: 0;
}

.foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px 24px;
    margin-top: 2px;
}

.words { flex: 1 1 240px; min-width: 0; font-size: var(--type-sm); }

.do { display: flex; gap: 8px; }

@media (max-width: 640px) {
    .shift { gap: 22px; padding: 22px 18px 18px; }
    .beside { gap: 18px 24px; width: 100%; }
    .figure { flex: 1 1 130px; min-width: 0; align-content: space-between; }
    .figure strong { white-space: normal; }
    .figure :deep(.ticks) { gap: 2px; }
    .do { flex: 1 1 100%; }
    .do .punch { flex: 1; height: 44px; }
}
</style>
