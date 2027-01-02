<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import TodayDecisions from '@/components/today/TodayDecisions.vue';
import TodayLeave from '@/components/today/TodayLeave.vue';
import TodayNext from '@/components/today/TodayNext.vue';
import TodayShift from '@/components/today/TodayShift.vue';
import TodayTeam from '@/components/today/TodayTeam.vue';
import TodayUnread from '@/components/today/TodayUnread.vue';
import TodayWeek from '@/components/today/TodayWeek.vue';
import { leaveDates } from '@/lib/leave';
import { usePageName } from '@/page';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import {
    currentMonth,
    formatFullDay,
    formatWeekday,
    isAttendanceOffDay,
    isoDate,
    isoDateInZone,
    shiftTotals,
    startOfWeek,
    workPortions,
} from '@/time';

const office = useOfficeStore();
const auth = useAuthStore();
const router = useRouter();
const toast = useToast();
const loading = ref(true);
const schedule = ref(null);
/** This year's leave: what this person has left of each kind, their own requests, and who will be away. */
const leave = ref(null);
const now = ref(Date.now());
let tick;

usePageName(() => ({ title: 'Today', note: formatFullDay() }));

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
/** The next holidays, the person's own leave and that of others, in the order they come. */
const ahead = computed(() => {
    const today = isoDateInZone(office.workspace.timezone);
    const holidays = (schedule.value?.holidays || []).map((holiday) => {
        let date = holiday.observed_on;
        if (holiday.repeats_yearly && date < today) {
            date = `${today.slice(0, 4)}${date.slice(4)}`;
            if (date < today) date = `${Number(today.slice(0, 4)) + 1}${date.slice(4)}`;
        }

        return { key: `h-${holiday.id}`, date, title: holiday.name, detail: 'The office is closed', to: `/w/${office.slug}/hours` };
    });
    const mine = (leave.value?.mine || []).filter((row) => row.status === 'approved')
        .map((row) => ({ key: `m-${row.id}`, date: row.start_date, title: `Your ${row.type.toLowerCase()}`, detail: leaveDates(row.start_date, row.end_date, row.half), to: `/w/${office.slug}/leave` }));
    const away = (leave.value?.away || []).filter((row) => row.user_id !== auth.user.id)
        .map((row, index) => ({ row, index, person: office.members.find((one) => one.id === row.user_id) }))
        .filter(({ person }) => person)
        .map(({ row, index, person }) => ({ key: `a-${index}`, date: row.from, title: person.name, detail: `${row.type}, ${leaveDates(row.from, row.until, row.half)}`, to: `/w/${office.slug}/leave` }));

    return [...holidays, ...mine, ...away].filter((item) => item.date > today || (item.date === today && item.key.startsWith('h-'))).sort((a, b) => a.date.localeCompare(b.date)).slice(0, 6);
});

// How high a standard day reaches in the week's chart, whose tallest bar is the longest day.
const standardShare = computed(() => Math.round((standardMinutes.value / weekMax.value) * 100));

async function loadSchedule() {
    const { data } = await api.get(`/workspaces/${office.slug}/schedule`);
    schedule.value = data.schedule;
}

async function loadLeave() {
    const { data } = await api.get(`/workspaces/${office.slug}/leave`);
    leave.value = data;
}

// Approved leave takes hours off this week's target, and days off the balance.
const leaveChanged = () => Promise.all([loadSchedule(), loadLeave()]).catch(() => {});

onMounted(async () => {
    window.addEventListener('smack-leave', leaveChanged);
    try {
        await Promise.all([office.loadMonth(currentMonth()), loadSchedule(), loadLeave()]);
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
    <div class="page loose">
        <div class="columns">
            <div class="main">
                <template v-if="loading"><Skeleton height="290px" border-radius="22px" /><Skeleton height="420px" border-radius="22px" /></template>
                <template v-else>
                    <TodayShift :week="weekMinutes" :week-expected="expectedWeekMinutes" :balances="leave?.balances" :today="schedule?.today" />
                    <TodayTeam :start="schedule?.today?.work_start" :end="schedule?.today?.work_end" @message="startDm" @open="(person) => router.push({ path: `/w/${office.slug}/members`, query: { person: person.ref } })" />
                    <TodayWeek :bars="weekBars" :standard="standardShare" :days="weekDaysWorked" :overtime="weekOvertime" :month="monthMinutes" :slug="office.slug" />
                </template>
            </div>
            <div class="aside">
                <template v-if="loading"><Skeleton height="180px" border-radius="22px" /><Skeleton height="180px" border-radius="22px" /></template>
                <template v-else>
                    <TodayDecisions v-if="office.approvals.shown" />
                    <TodayUnread @read="office.markAllRead()" />
                    <TodayNext :items="ahead" :slug="office.slug" />
                    <TodayLeave v-if="leave?.balances.length" :balances="leave.balances" :slug="office.slug" />
                </template>
            </div>
        </div>
    </div>
</template>

<style scoped>
.page { padding: 1px 1px 24px; }

.columns {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 14px;
}

.main,
.aside {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 14px;
    min-width: 0;
}

.main { flex: 999 1 520px; }
.aside { flex: 1 1 320px; }

@media (max-width: 1080px) {
    .page { padding: 1px 12px 28px; }
}

@media (max-width: 700px) {
    .main,
    .aside { flex-basis: 100%; }
}
</style>
