<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useToast } from '@/toast';
import { errorText } from '@/api';
import DayDial from '@/components/ui/DayDial.vue';
import { clockMinutes, dayOf, minutesInZone } from '@/lib/dayDial';
import { placeNeeds } from '@/lib/place';
import { useOfficeStore } from '@/stores/office';
import { formatClock, isAttendanceOffDay, minutesLabel, shiftTotals, durationClock, wallClockLabel, workPortions } from '@/time';

const props = defineProps({
    variant: { type: String, default: 'compact' },
});

const office = useOfficeStore();
const toast = useToast();
const tick = ref(Date.now());
const busy = ref(false);
let timer;

const status = computed(() => office.today?.status || 'idle');
const totals = computed(() => shiftTotals(office.today?.events || [], tick.value));
const standardMinutes = computed(() => {
    // The day's own comes first: it is shorter with half a day of leave.
    const expected = office.today?.standard_day_minutes || office.workspace?.standard_day_minutes || 480;

    return Math.max(60, expected);
});
// Checked in at the machine: the hours are as of its last report. They stand still, nothing ticks.
const pending = computed(() => Boolean(office.today?.hours_pending));
const workClock = computed(() => (pending.value ? office.today.work_label : durationClock(totals.value.workSeconds)));
const breakClock = computed(() => (pending.value ? office.today.break_label : durationClock(totals.value.breakSeconds)));
const breakAllowanceMinutes = computed(() => Math.max(0, office.workspace?.break_allowance_minutes || 0));
const breakTakenMinutes = computed(() => (pending.value ? office.today.break_minutes : Math.floor(totals.value.breakSeconds / 60)));
const workedMinutes = computed(() => {
    if (status.value === 'completed' || pending.value) {
        return office.today?.work_minutes || 0;
    }

    return Math.floor(totals.value.workSeconds / 60);
});
const offDay = computed(() => isAttendanceOffDay(office.today));
const overtimeMinutes = computed(() => workPortions(
    workedMinutes.value,
    standardMinutes.value,
    offDay.value,
).overtime_minutes);
const progress = computed(() => Math.min(100, Math.round((workedMinutes.value / standardMinutes.value) * 100)));
const dayPlan = computed(() => {
    const hours = office.workspace
        ? `${wallClockLabel(office.workspace.work_start)}–${wallClockLabel(office.workspace.work_end)}`
        : '';
    const work = `${minutesLabel(standardMinutes.value)} work`;
    const breakPart = breakAllowanceMinutes.value
        ? `${minutesLabel(breakAllowanceMinutes.value)} break`
        : 'no break';

    return [office.workspace?.hours_name, hours, work, breakPart].filter(Boolean).join(' · ');
});
// Out for now: a machine day settles after the cutoff, and coming back reopens it.
const outForNow = computed(() => status.value === 'completed' && office.today?.provisional && office.today?.check_out_at);
const stateLabel = computed(() => (outForNow.value ? `Out since ${formatClock(office.today.check_out_at)}` : {
    idle: 'Not checked in',
    open: 'On the clock',
    on_break: 'On a break',
    completed: 'Day complete',
}[status.value]) || 'Not checked in');
const stateDetail = computed(() => {
    if (status.value === 'idle') {
        return dayPlan.value;
    }

    if (status.value === 'completed') {
        return `${office.today?.work_label || '0m'} worked · ${office.today?.break_label || '0m'} break`;
    }

    if (status.value === 'on_break') {
        const allowance = breakAllowanceMinutes.value
            ? ` / ${minutesLabel(breakAllowanceMinutes.value)} allowed`
            : '';
        const extra = overtimeMinutes.value > 0 ? ` · ${minutesLabel(overtimeMinutes.value)} overtime` : '';

        return `${breakClock.value} on break${allowance}${extra}`;
    }

    if (overtimeMinutes.value > 0) {
        return `${workClock.value} today · ${minutesLabel(overtimeMinutes.value)} overtime`;
    }

    return `${workClock.value} today`;
});
const note = computed(() => {
    if (office.today?.missing_checkout) return 'No check-out was recorded. Ask a manager to correct it.';
    const leave = office.today ? office.today.leave : office.myLeave;
    if (leave) return leave.half ? `On leave this ${leave.half} · ${leave.type}` : `On leave today · ${leave.type}`;
    if (office.today?.holiday_name) return `Holiday · ${office.today.holiday_name}`;
    if (office.today?.non_working_day) return 'Outside the working week';
    if (office.today?.outside_hours) return 'Outside scheduled hours';
    if (!office.punchesHere) return 'Punch at the office machine';
    if (office.workspace?.location_restricted) return `Check-in, breaks, and checkout need ${placeNeeds(office.workspace.location_mode)}`;
    return '';
});
const eventLabel = computed(() => ({
    check_in: 'Checked in',
    break_in: 'Break started',
    break_out: 'Back to work',
    check_out: 'Checked out',
}));
const events = computed(() => (office.today?.events || []).slice().sort((a, b) => new Date(a.happened_at) - new Date(b.happened_at)));

/* The day on the dial of the big card: the hours of the office and this person's punches, all by the company's clock. */
const zone = computed(() => office.workspace?.timezone);
const dialNow = computed(() => minutesInZone(new Date(tick.value), zone.value));
const dialDay = computed(() => dayOf({
    start: clockMinutes(office.workspace?.work_start),
    end: clockMinutes(office.workspace?.work_end),
    now: dialNow.value,
    punches: events.value.map((event) => ({ type: event.type, at: minutesInZone(new Date(event.happened_at), zone.value) })),
}));

onMounted(() => {
    timer = setInterval(() => { tick.value = Date.now(); }, 1000);
});

onBeforeUnmount(() => clearInterval(timer));

async function punch(action) {
    busy.value = true;
    try {
        const result = await office.punch(action);
        if (action === 'check_out') {
            toast.add({
                severity: 'success',
                summary: 'Shift filed',
                detail: result.day.provisional
                    ? `${result.day.work_label} so far. The day is filed overnight.`
                    : `${result.day.work_label} of work landed in Timesheets.`,
                life: 4000,
            });
        } else if (action === 'check_in') {
            toast.add({
                severity: 'success',
                summary: 'You are on the clock',
                detail: 'The floor clock is running.',
                life: 3200,
                confetti: true,
            });
        }
    } catch (error) {
        toast.add({ severity: 'warn', summary: 'Attendance', detail: errorText(error), life: 4000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section class="shift-widget" :class="[`shift-${variant}`, `shift-state-${status}`]">
        <div v-if="variant === 'hero'" class="shift-glow" />
        <header class="shift-head">
            <div>
                <p class="shift-kicker">
                    <span class="live-dot" :class="{ pulsing: status === 'open' || status === 'on_break' }" />
                    {{ stateLabel }}
                </p>
                <h2 v-if="variant === 'hero'" class="shift-time">
                    {{ status === 'completed' ? office.today?.work_label : workClock }}
                </h2>
                <p class="shift-detail">{{ stateDetail }}</p>
                <Tag v-if="overtimeMinutes > 0" class="shift-ot" severity="warn" :value="`Overtime ${minutesLabel(overtimeMinutes)}`" icon="pi pi-hourglass" />
            </div>
            <DayDial
                v-if="variant === 'hero'"
                :now="dialNow"
                :day="dialDay"
                :label="`${progress}% of today's ${minutesLabel(standardMinutes)}. ${stateLabel}.`"
                compact
                class="shift-dial"
            >
                <strong>{{ progress }}%</strong>
                <span>of {{ minutesLabel(standardMinutes) }}</span>
            </DayDial>
        </header>

        <div v-if="variant === 'hero'" class="shift-progress">
            <div class="shift-progress-labels">
                <span>Shift progress</span>
                <span>{{ minutesLabel(workedMinutes) }} / {{ minutesLabel(standardMinutes) }} work</span>
            </div>
            <ProgressBar :value="progress" :show-value="false" class="shift-bar" />
            <div class="shift-progress-meta">
                <span>{{ dayPlan }}</span>
                <span v-if="status === 'open' || status === 'on_break' || status === 'completed'">
                    Break {{ status === 'completed' ? (office.today?.break_label || '0m') : minutesLabel(breakTakenMinutes) }}
                    <template v-if="breakAllowanceMinutes"> / {{ minutesLabel(breakAllowanceMinutes) }}</template>
                </span>
            </div>
        </div>

        <p v-if="note" class="shift-note"><i class="pi pi-info-circle" /> {{ note }}</p>

        <div v-if="office.punchesHere || (status === 'completed' && !outForNow)" class="shift-actions">
            <Button
                v-if="!office.today || status === 'idle' || outForNow"
                label="Check in"
                icon="pi pi-sign-in"
                :loading="busy"
                size="small"
                @click="punch('check_in')"
            />
            <Button
                v-if="status === 'open'"
                label="Break"
                icon="pi pi-pause"
                severity="secondary"
                size="small"
                :loading="busy"
                @click="punch('break_in')"
            />
            <Button
                v-if="status === 'on_break'"
                label="Back to work"
                icon="pi pi-play"
                size="small"
                :loading="busy"
                @click="punch('break_out')"
            />
            <Button
                v-if="office.today && status !== 'completed'"
                label="Check out"
                icon="pi pi-sign-out"
                severity="secondary"
                outlined
                size="small"
                class="shift-checkout"
                :loading="busy"
                @click="punch('check_out')"
            />
            <Tag v-if="status === 'completed' && !outForNow" severity="success" value="Filed" icon="pi pi-check" />
        </div>

        <ol v-if="variant === 'hero' && events.length" class="shift-timeline">
            <li v-for="event in events" :key="`${event.type}-${event.happened_at}`">
                <span class="timeline-dot" :class="`dot-${event.type}`" />
                <span>{{ eventLabel[event.type] }}</span>
                <time>{{ formatClock(event.happened_at) }}</time>
            </li>
        </ol>
    </section>
</template>
