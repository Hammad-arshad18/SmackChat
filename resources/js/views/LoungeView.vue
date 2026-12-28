<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import api, { errorText } from '@/api';
import ShiftWidget from '@/components/ShiftWidget.vue';
import { awayLabel, leftLabel } from '@/lib/leave';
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
    timeAgo,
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

const meterValue = computed(() => [
    { label: 'Worked', value: weekMinutes.value, color: '#0e7c66' },
    { label: 'Target', value: Math.max(0, expectedWeekMinutes.value - weekMinutes.value), color: '#e4dfd2' },
]);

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

const share = (row) => Math.max(0, Math.min(100, (row.remaining / (row.quota + row.carried || 1)) * 100));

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
        <header class="today-head">
            <div>
                <p class="eyebrow">{{ formatFullDay() }} <span class="dot-sep">·</span> {{ officeWindow }}</p>
                <h1 class="display-title">{{ greeting() }}, {{ firstName }} <span class="title-spark">✦</span></h1>
                <p class="lede">{{ summary }}</p>
            </div>
            <div class="today-actions">
                <Button :label="office.can('people.invite') ? 'Invite someone' : 'People'" :icon="office.can('people.invite') ? 'pi pi-user-plus' : 'pi pi-users'" severity="secondary" outlined @click="router.push(`/w/${office.slug}/members`)" />
                <Button label="Open attendance" icon="pi pi-arrow-up-right" @click="router.push(`/w/${office.slug}/attendance`)" />
            </div>
        </header>

        <div v-if="loading" class="bento">
            <Skeleton v-for="index in 5" :key="index" height="16rem" border-radius="24px" class="bento-card" />
        </div>

        <div v-else class="bento">
            <section class="bento-card hero-shift-card">
                <ShiftWidget variant="hero" />
            </section>

            <section class="bento-card pulse-card">
                <header class="card-head">
                    <div>
                        <p class="card-kicker">Team pulse</p>
                        <h2>{{ online.length }} online now</h2>
                    </div>
                    <RouterLink :to="`/w/${office.slug}/members`" class="text-link">Directory <i class="pi pi-arrow-right" /></RouterLink>
                </header>
                <div v-if="online.length" class="pulse-list">
                    <button v-for="person in online.slice(0, 5)" :key="person.id" type="button" class="pulse-row" @click="startDm(person)">
                        <span class="presence-avatar online">
                            <PersonAvatar :person="person" />
                        </span>
                        <span>
                            <strong>{{ person.name }}</strong>
                            <small>{{ person.status_text || person.title || 'Available' }}</small>
                        </span>
                        <i class="pi pi-send" />
                    </button>
                </div>
                <div v-else class="empty-mini">
                    <i class="pi pi-moon" />
                    <p>The floor is quiet. Everyone is away right now.</p>
                </div>
                <RouterLink v-if="onLeave.length" :to="`/w/${office.slug}/leave`" class="pulse-leave">
                    <i class="pi pi-calendar-minus" />
                    <span>
                        <template v-if="onLeave.length === 1">{{ onLeave[0].name }} is on leave · {{ awayLabel(onLeave[0].on_leave) }}</template>
                        <template v-else>{{ onLeave.length }} people are on leave today</template>
                    </span>
                </RouterLink>
                <div v-if="others.length > online.length" class="pulse-more">
                    + {{ others.length - online.length }} offline teammate{{ others.length - online.length === 1 ? '' : 's' }}
                </div>
            </section>

            <section class="bento-card catchup-card">
                <header class="card-head">
                    <div>
                        <p class="card-kicker">Needs you</p>
                        <h2>{{ totalUnread ? `${totalUnread} unread message${totalUnread === 1 ? '' : 's'}` : 'Inbox zero' }}</h2>
                    </div>
                    <Button v-if="totalUnread" label="Mark all read" link size="small" @click="office.markAllRead()" />
                </header>
                <ApprovalsHint :count="office.approvals.waiting" />
                <div v-if="catchUp.length" class="catchup-list">
                    <button v-for="channel in catchUp.slice(0, 4)" :key="channel.id" type="button" class="catchup-row" @click="open(channel.slug)">
                        <span class="conv-icon" :class="`type-${channel.type}`">
                            <i :class="channel.type === 'dm' ? 'pi pi-user' : channel.type === 'private' ? 'pi pi-lock' : 'pi pi-hashtag'" />
                        </span>
                        <span class="catchup-copy">
                            <span>
                                <strong>{{ channel.label }}</strong>
                                <time>{{ timeAgo(channel.last_at) }}</time>
                            </span>
                            <small>{{ channel.excerpt || 'New messages' }}</small>
                        </span>
                        <span class="unread-count">{{ channel.unread }}</span>
                    </button>
                </div>
                <div v-else class="empty-mini">
                    <i class="pi pi-check-circle" />
                    <p>Everything is read. Start a conversation or check in on a teammate.</p>
                </div>
            </section>

            <section class="bento-card week-card">
                <header class="card-head">
                    <div>
                        <p class="card-kicker">This week</p>
                        <h2>{{ minutesLabel(weekMinutes) }} <span class="muted">/ {{ minutesLabel(expectedWeekMinutes) }}</span></h2>
                    </div>
                    <Tag :value="`${weekProgress}%`" severity="success" />
                </header>
                <MeterGroup :value="meterValue" :max="expectedWeekMinutes" :label-position="'start'" class="week-meter" />
                <div class="week-chart">
                    <div v-for="bar in weekBars" :key="bar.label" class="week-bar-wrap" v-tooltip.top="`${bar.label} · ${minutesLabel(bar.minutes)}`">
                        <div class="week-bar-track">
                            <span class="week-bar" :class="{ today: bar.isToday, filled: bar.minutes > 0 }" :style="{ height: `${bar.height}%` }" />
                        </div>
                        <span class="week-bar-label" :class="{ today: bar.isToday }">{{ bar.label }}</span>
                        <span class="week-bar-number">{{ bar.number }}</span>
                    </div>
                </div>
                <div class="week-foot">
                    <span><strong>{{ weekDaysWorked }}</strong> day{{ weekDaysWorked === 1 ? '' : 's' }} with hours</span>
                    <span><strong>{{ minutesLabel(weekOvertime) }}</strong> overtime</span>
                    <span><strong>{{ minutesLabel(monthMinutes) }}</strong> this month</span>
                    <button type="button" class="text-link" @click="router.push(`/w/${office.slug}/attendance`)">Attendance <i class="pi pi-arrow-right" /></button>
                </div>
            </section>

            <section class="bento-card next-card">
                <header class="card-head">
                    <div>
                        <p class="card-kicker">Next up</p>
                        <h2>{{ schedule?.today?.office_open ? 'Office open today' : 'No office hours today' }}</h2>
                    </div>
                    <RouterLink :to="`/w/${office.slug}/hours`" class="icon-btn ghost" aria-label="Edit schedule"><i class="pi pi-pencil" /></RouterLink>
                </header>
                <div class="next-list">
                    <div class="next-row">
                        <span class="next-icon"><i class="pi pi-clock" /></span>
                        <span><strong>{{ officeWindow }}</strong><small>Working window</small></span>
                    </div>
                    <div class="next-row">
                        <span class="next-icon"><i class="pi pi-building" /></span>
                        <span>
                            <strong>{{ schedule?.today?.office_open ? 'Open now' : 'Closed' }}</strong>
                            <small>{{ schedule?.today?.holiday || (schedule?.today?.non_working_day ? 'Outside the working week' : 'Standard week') }}</small>
                        </span>
                    </div>
                    <div class="next-row">
                        <span class="next-icon accent"><i class="pi pi-sun" /></span>
                        <span>
                            <strong>{{ nextHoliday ? nextHoliday.name : 'No holiday scheduled' }}</strong>
                            <small>{{ nextHoliday ? formatFullDay(nextHoliday.date) : 'Add one in the schedule' }}</small>
                        </span>
                    </div>
                </div>
                <div class="next-actions">
                    <Button label="People" icon="pi pi-users" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/members`)" />
                    <Button label="Schedule" icon="pi pi-calendar" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/hours`)" />
                </div>
            </section>

            <section v-if="balances.length" class="bento-card leave-card">
                <header class="card-head">
                    <div>
                        <p class="card-kicker">Your leave</p>
                        <h2>What you have left this year</h2>
                    </div>
                    <RouterLink :to="`/w/${office.slug}/leave`" class="text-link">Ask for leave <i class="pi pi-arrow-right" /></RouterLink>
                </header>
                <ul class="leave-left">
                    <li v-for="row in balances" :key="row.type_id">
                        <span>{{ row.name }}</span>
                        <strong>{{ leftLabel(row) }}</strong>
                        <span v-if="row.remaining !== null" class="leave-bar" aria-hidden="true"><span :style="{ width: `${share(row)}%` }" /></span>
                        <small>{{ row.used }} used<template v-if="row.pending"> · {{ row.pending }} waiting for an answer</template></small>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
