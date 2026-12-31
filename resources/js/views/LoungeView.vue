<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import ShiftWidget from '@/components/ShiftWidget.vue';
import TodayInbox from '@/components/today/TodayInbox.vue';
import TodayLeave from '@/components/today/TodayLeave.vue';
import TodayNext from '@/components/today/TodayNext.vue';
import TodayPulse from '@/components/today/TodayPulse.vue';
import TodayWeek from '@/components/today/TodayWeek.vue';
import UiPageHead from '@/components/ui/UiPageHead.vue';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import {
    currentMonth,
    formatDay,
    formatFullDay,
    formatWeekday,
    greeting,
    isoDate,
    minutesLabel,
    isAttendanceOffDay,
    shiftTotals,
    startOfWeek,
    wallClockLabel,
    workPortions,
} from '@/time';

const office = useOfficeStore();
const auth = useAuthStore();
const router = useRouter();
const toast = useToast();
const loading = ref(true);
const schedule = ref(null);
/** This person's own leave this year: what is left of each type. */
const balances = ref([]);
const now = ref(Date.now());
let tick;

const firstName = computed(() => auth.user.name.split(' ')[0]);
const myRows = computed(() => office.monthRows.filter((row) => row.user_id === auth.user.id));
const weekStart = computed(() => startOfWeek());
const weekDays = computed(() => {
    const start = weekStart.value;
    const rows = [];

    for (let index = 0; index < 7; index += 1) {
        const date = new Date(start);
        date.setDate(start.getDate() + index);
        rows.push(date);
    }

    return rows;
});
const standardMinutes = computed(() => office.today?.standard_day_minutes || office.workspace?.standard_day_minutes || 480);
const liveWorkMinutes = computed(() => {
    if (!office.today || office.today.status === 'completed' || office.today.hours_pending) {
        return office.today?.work_minutes || 0;
    }

    return Math.floor(shiftTotals(office.today.events || [], now.value).workSeconds / 60);
});
const todayOffDay = computed(() => isAttendanceOffDay(office.today));
const liveOvertimeMinutes = computed(() => workPortions(
    liveWorkMinutes.value,
    standardMinutes.value,
    todayOffDay.value,
).overtime_minutes);
const rowFor = (date) => myRows.value.find((row) => row.work_date === isoDate(date));
const minutesFor = (date) => {
    const row = rowFor(date);

    if (!row) {
        return isoDate(date) === isoDate() ? liveWorkMinutes.value : 0;
    }

    if (isoDate(date) === isoDate() && row.status !== 'completed') {
        return Math.max(row.work_minutes || 0, liveWorkMinutes.value);
    }

    return row.work_minutes || 0;
};
const weekMinutes = computed(() => weekDays.value.reduce((total, date) => total + minutesFor(date), 0));
const weekOvertime = computed(() => weekDays.value.reduce((total, date) => {
    if (isoDate(date) === isoDate() && office.today && office.today.status !== 'completed') {
        return total + liveOvertimeMinutes.value;
    }

    return total + (rowFor(date)?.overtime_minutes || 0);
}, 0));
const weekDaysWorked = computed(() => weekDays.value.filter((date) => minutesFor(date) > 0).length);
// The open shift is also one of the month's rows, so its row is left out for the live count.
const monthMinutes = computed(() => {
    const live = office.today && office.today.status !== 'completed' ? office.today : null;

    return myRows.value.reduce((total, row) => total + (row.id === live?.id ? 0 : row.work_minutes || 0), 0) + (live ? liveWorkMinutes.value : 0);
});
const expectedWeekMinutes = computed(() => {
    const fromSchedule = schedule.value?.week_expected_minutes;

    if (fromSchedule != null) {
        return fromSchedule;
    }

    return (office.workspace?.work_days?.length || 5) * standardMinutes.value;
});
const weekProgress = computed(() => Math.min(100, Math.round((weekMinutes.value / expectedWeekMinutes.value) * 100)));
const weekMax = computed(() => Math.max(standardMinutes.value, ...weekDays.value.map((date) => minutesFor(date))));
const barHeight = (date) => {
    const minutes = minutesFor(date);

    if (!minutes) return 3;

    return Math.max(6, Math.round((minutes / weekMax.value) * 100));
};
const dayName = (date) => formatWeekday(date);
const dayNumber = (date) => new Date(date).getDate();
const weekBars = computed(() => weekDays.value.map((date) => ({
    date,
    label: dayName(date),
    number: dayNumber(date),
    minutes: minutesFor(date),
    height: barHeight(date),
    isToday: isoDate(date) === isoDate(),
})));
const totalUnread = computed(() => office.totalUnread);
const catchUp = computed(() => office.catchUp);
const online = computed(() => office.onlineMembers.filter((person) => person.id !== auth.user.id));
const onLeave = computed(() => office.members.filter((person) => person.on_leave && person.id !== auth.user.id));
const others = computed(() => office.members.filter((person) => person.id !== auth.user.id));

const nextHoliday = computed(() => {
    if (!schedule.value?.holidays?.length) return null;

    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const items = schedule.value.holidays
        .map((holiday) => {
            const date = new Date(`${holiday.observed_on}T12:00:00`);

            if (holiday.repeats_yearly && date < today) {
                date.setFullYear(today.getFullYear());
                if (date < today) {
                    date.setFullYear(today.getFullYear() + 1);
                }
            }

            return { ...holiday, date };
        })
        .filter((holiday) => holiday.date >= today)
        .sort((a, b) => a.date - b.date);

    return items[0] || null;
});

const summary = computed(() => {
    if (office.today?.status === 'open') {
        if (todayOffDay.value && liveOvertimeMinutes.value > 0) {
            return `This is an off day, so ${minutesLabel(liveOvertimeMinutes.value)} so far is overtime. Breaks are not counted.`;
        }

        if (liveOvertimeMinutes.value > 0) {
            return `You're past a ${minutesLabel(standardMinutes.value)} day, with ${minutesLabel(liveOvertimeMinutes.value)} of overtime. Breaks are not counted.`;
        }

        return `You're on the clock with ${minutesLabel(liveWorkMinutes.value)} in the tank. Make the day count.`;
    }

    if (office.today?.status === 'on_break') {
        if (liveOvertimeMinutes.value > 0) {
            return `You are on a break, with ${minutesLabel(liveOvertimeMinutes.value)} of overtime already earned.`;
        }

        return 'You are on a break. The floor clock is paused — enjoy it.';
    }

    if (office.today?.status === 'completed' && office.today.provisional) {
        return `${office.today.work_label} of work so far. Your day is filed overnight.`;
    }

    if (office.today?.status === 'completed') {
        const overtime = office.today.overtime_minutes || 0;

        return overtime > 0
            ? `Your shift is filed: ${office.today.work_label} of work, including ${office.today.overtime_label} of overtime.`
            : `Your shift is filed: ${office.today.work_label} of work. Here is what is moving across the workspace.`;
    }

    if (office.today?.holiday_name) {
        return `${office.today.holiday_name} today. No need to punch the clock.`;
    }

    if (office.myLeave && !office.myLeave.half) {
        return `You are on leave until ${formatDay(office.myLeave.until)}. No need to punch the clock.`;
    }

    if (!office.punchesHere) {
        return `A fresh ${formatFullDay()}. Punch at the office machine, or catch up on what the team is doing.`;
    }

    return `A fresh ${formatFullDay()}. Check in when you are ready, or catch up on what the team is doing.`;
});

// How high a standard day reaches in the week's chart, whose tallest bar is the longest day.
const standardShare = computed(() => Math.round((standardMinutes.value / weekMax.value) * 100));

const officeWindow = computed(() => {
    if (!office.workspace) return '';

    return [office.workspace.hours_name, `${wallClockLabel(office.workspace.work_start)}–${wallClockLabel(office.workspace.work_end)}`, office.workspace.timezone].filter(Boolean).join(' · ');
});

async function loadSchedule() {
    const { data } = await api.get(`/workspaces/${office.slug}/schedule`);
    schedule.value = data.schedule;
}

async function loadBalances() {
    const { data } = await api.get(`/workspaces/${office.slug}/leave/balances`);
    balances.value = data.balances;
}

// Approved leave takes hours off this week's target, and days off the balance.
const leaveChanged = () => Promise.all([loadSchedule(), loadBalances()]).catch(() => {});

onMounted(async () => {
    window.addEventListener('smack-leave', leaveChanged);
    try {
        await Promise.all([office.loadMonth(currentMonth()), loadSchedule(), loadBalances()]);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Today', detail: errorText(error), life: 3000 });
    } finally {
        loading.value = false;
    }

    tick = setInterval(() => { now.value = Date.now(); }, 30000);
});

onBeforeUnmount(() => {
    clearInterval(tick);
    window.removeEventListener('smack-leave', leaveChanged);
});

function open(slug) {
    router.push(`/w/${office.slug}/c/${slug}`);
}

async function startDm(person) {
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: person.id });
        open(data.slug);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Direct message', detail: errorText(error), life: 3000 });
    }
}
</script>

<template>
    <div class="page today-page">
        <UiPageHead :lead="summary">
            <template #meta>{{ formatFullDay() }} <span class="dot-sep">·</span> {{ officeWindow }}</template>
            <template #title>{{ greeting() }}, {{ firstName }} <span class="title-spark" aria-hidden="true">✦</span></template>
            <Button :label="office.can('people.invite') ? 'Invite someone' : 'People'" :icon="office.can('people.invite') ? 'pi pi-user-plus' : 'pi pi-users'" severity="secondary" outlined @click="router.push(`/w/${office.slug}/members`)" />
            <Button label="Open attendance" icon="pi pi-arrow-up-right" @click="router.push(`/w/${office.slug}/attendance`)" />
        </UiPageHead>

        <div v-if="loading" class="bento">
            <Skeleton v-for="index in 5" :key="index" height="16rem" border-radius="18px" class="bento-card" />
        </div>

        <div v-else class="bento">
            <section class="bento-card hero-shift-card">
                <ShiftWidget variant="hero" />
            </section>

            <TodayPulse class="bento-card pulse-card" :online="online" :on-leave="onLeave" :others="others" :slug="office.slug" @message="startDm" />

            <TodayInbox class="bento-card catchup-card" :unread="totalUnread" :channels="catchUp" :waiting="office.approvals.waiting" @open="open" @read="office.markAllRead()" />

            <TodayWeek
                class="bento-card week-card"
                :bars="weekBars"
                :worked="weekMinutes"
                :expected="expectedWeekMinutes"
                :progress="weekProgress"
                :standard="standardShare"
                :days="weekDaysWorked"
                :overtime="weekOvertime"
                :month="monthMinutes"
                :slug="office.slug"
            />

            <TodayNext class="bento-card next-card" :hours="officeWindow" :today="schedule?.today" :holiday="nextHoliday" :slug="office.slug" />

            <TodayLeave v-if="balances.length" class="bento-card leave-card" :balances="balances" :slug="office.slug" />
        </div>
    </div>
</template>

<style scoped>
/* The spark after the greeting is the one piece of colour of the page head. */
.title-spark {
    color: var(--accent);
    font-size: 0.58em;
    vertical-align: 0.35em;
}

.bento {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 14px;
}

.bento-card {
    min-width: 0;
    padding: 20px;
    border: 1px solid var(--line);
    border-radius: 18px;
    background: var(--surface);
    box-shadow: 0 1px 0 rgba(23, 30, 42, 0.03);
}

/* The clock is the one dark card: the day, on the ground of the sidebar. Its own styles are with ShiftWidget, in app.css. */
.hero-shift-card {
    position: relative;
    grid-column: span 7;
    overflow: hidden;
    border-color: #232b36;
    background:
        radial-gradient(90% 120% at 100% 0%, rgba(44, 201, 168, 0.2), transparent 55%),
        radial-gradient(80% 100% at 0% 100%, rgba(215, 241, 113, 0.07), transparent 50%),
        linear-gradient(145deg, #121820 0%, #0a0f14 100%);
    color: #f4f2ea;
}

.pulse-card { grid-column: span 5; }
.catchup-card { grid-column: span 5; }
.week-card { grid-column: span 4; }
.next-card { grid-column: span 3; }
.leave-card { grid-column: 1 / -1; }

@media (max-width: 1240px) {
    .hero-shift-card { grid-column: span 8; }
    .pulse-card { grid-column: span 4; }
    .catchup-card { grid-column: span 6; }
    .week-card { grid-column: span 6; }
    .next-card { grid-column: span 12; }
}

@media (max-width: 860px) {
    .bento { grid-template-columns: repeat(2, minmax(0, 1fr)); }

    .hero-shift-card,
    .pulse-card,
    .catchup-card,
    .week-card,
    .next-card { grid-column: span 2; }
}

@media (max-width: 700px) {
    .bento { grid-template-columns: minmax(0, 1fr); }

    .hero-shift-card,
    .pulse-card,
    .catchup-card,
    .week-card,
    .next-card { grid-column: span 1; }
}
</style>
