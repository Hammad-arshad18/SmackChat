import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { errorText } from '@/api';
import { placeNeeds } from '@/lib/place';
import { useOfficeStore } from '@/stores/office';
import { formatClock, isAttendanceOffDay, minutesLabel, shiftTotals, wallClockLabel, workPortions } from '@/time';
import { useToast } from '@/toast';

/**
 * The viewer's own shift of today: where it stands, what was worked so far, and the four punches.
 * The top bar and Today both show it, so what it says is worked out here once.
 */
export function useShift() {
    const office = useOfficeStore();
    const toast = useToast();
    const tick = ref(Date.now());
    const busy = ref(false);
    let timer;

    onMounted(() => {
        timer = setInterval(() => { tick.value = Date.now(); }, 5000);
    });
    onBeforeUnmount(() => clearInterval(timer));
    watch(() => office.today, () => { tick.value = Date.now(); });

    const status = computed(() => office.today?.status || 'idle');
    const totals = computed(() => shiftTotals(office.today?.events || [], tick.value));
    // The day's own comes first: it is shorter with half a day of leave.
    const standard = computed(() => Math.max(60, office.today?.standard_day_minutes || office.workspace?.standard_day_minutes || 480));
    // Checked in at the machine: the hours are as of its last report. They stand still, nothing ticks.
    const pending = computed(() => Boolean(office.today?.hours_pending));
    const settled = computed(() => status.value === 'completed' || pending.value);
    const worked = computed(() => (settled.value ? office.today?.work_minutes || 0 : Math.floor(totals.value.workSeconds / 60)));
    const breaks = computed(() => (settled.value ? office.today?.break_minutes || 0 : Math.floor(totals.value.breakSeconds / 60)));
    const allowance = computed(() => Math.max(0, office.workspace?.break_allowance_minutes || 0));
    const overtime = computed(() => workPortions(worked.value, standard.value, isAttendanceOffDay(office.today)).overtime_minutes);
    const progress = computed(() => Math.min(100, Math.round((worked.value / standard.value) * 100)));
    const left = computed(() => Math.max(0, standard.value - worked.value));
    // Out for now: a machine day settles after the cutoff, and coming back reopens it.
    const outForNow = computed(() => Boolean(status.value === 'completed' && office.today?.provisional && office.today?.check_out_at));
    const events = computed(() => (office.today?.events || []).slice().sort((a, b) => new Date(a.happened_at) - new Date(b.happened_at)));
    const since = computed(() => {
        const first = events.value.find((event) => event.type === 'check_in');

        return first ? formatClock(first.happened_at) : '';
    });

    /** One line for the top bar. */
    const said = computed(() => {
        if (outForNow.value) return `Out since ${formatClock(office.today.check_out_at)}`;
        if (status.value === 'open') return `Checked in, ${minutesLabel(worked.value)}`;
        if (status.value === 'on_break') return `On a break, ${minutesLabel(breaks.value)}`;
        if (status.value === 'completed') return `Done, ${office.today?.work_label || '0m'}`;

        return 'Not checked in';
    });
    const tone = computed(() => ({ open: 'in', on_break: 'warn', completed: 'off', idle: 'off' }[status.value] || 'off'));

    /** The day as it is planned: the hours of the office, the work and the break. */
    const plan = computed(() => [
        office.workspace?.hours_name,
        office.workspace ? `${wallClockLabel(office.workspace.work_start)} to ${wallClockLabel(office.workspace.work_end)}` : '',
        `${minutesLabel(standard.value)} of work`,
        allowance.value ? `${minutesLabel(allowance.value)} break` : '',
    ].filter(Boolean).join(', '));

    /** What is special about today, or what a punch needs. */
    const note = computed(() => {
        if (office.today?.missing_checkout) return 'No check-out was recorded. Ask a manager to correct it.';
        const leave = office.today ? office.today.leave : office.myLeave;
        if (leave) return leave.half ? `On leave this ${leave.half}: ${leave.type}` : `On leave today: ${leave.type}`;
        if (office.today?.holiday_name) return `Holiday: ${office.today.holiday_name}`;
        if (office.today?.non_working_day) return 'Outside the working week';
        if (office.today?.outside_hours) return 'Outside scheduled hours';
        if (!office.punchesHere) return 'Punch at the office machine';
        if (office.workspace?.location_restricted) return `Check-in, breaks and check-out need ${placeNeeds(office.workspace.location_mode)}`;

        return '';
    });

    /** The buttons that make sense now, the main one last. Nobody has any who punches at the machine. */
    const actions = computed(() => {
        if (!office.punchesHere) return [];
        if (!office.today || status.value === 'idle' || outForNow.value) return [{ punch: 'check_in', label: 'Check in', main: true }];
        if (status.value === 'open') return [{ punch: 'break_in', label: 'Take a break' }, { punch: 'check_out', label: 'Check out' }];
        if (status.value === 'on_break') return [{ punch: 'break_out', label: 'End break', main: true }, { punch: 'check_out', label: 'Check out' }];

        return [];
    });

    async function punch(action) {
        busy.value = action;
        try {
            const result = await office.punch(action);
            if (action === 'check_out') {
                toast.add({
                    severity: 'success',
                    summary: 'Checked out',
                    detail: result.day.provisional
                        ? `${result.day.work_label} so far. The day is filed overnight.`
                        : `${result.day.work_label} of work is in Timesheets.`,
                    life: 4000,
                });
            } else if (action === 'check_in') {
                toast.add({ severity: 'success', summary: 'Checked in', life: 2400, confetti: true });
            }
        } catch (error) {
            toast.add({ severity: 'warn', summary: 'Attendance', detail: errorText(error), life: 4000 });
        } finally {
            busy.value = false;
        }
    }

    return { status, standard, pending, worked, breaks, allowance, overtime, progress, left, outForNow, events, since, said, tone, plan, note, actions, busy, punch };
}
