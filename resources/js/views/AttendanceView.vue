<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import AttendanceLedger from '@/components/AttendanceLedger.vue';
import { DAY_KINDS, dayKind } from '@/lib/attendance';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import {
    currentMonth,
    formatClock,
    formatFullDay,
    formatMonth,
    averageWorkdayMinutes,
    isoDate,
    isoDateInZone,
    minutesLabel,
    shiftMonth,
} from '@/time';

const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();

const EVERYONE = 0;
const tabs = ['overview', 'ledger', 'team'];
const tab = ref(tabs.includes(route.query.tab) ? route.query.tab : 'overview');
const month = ref(route.query.month && /^\d{4}-\d{2}$/.test(route.query.month) ? route.query.month : currentMonth());
const scope = ref(auth.user.id);
/** One person's month. */
const rows = ref([]);
/** Approved leave days of the month. They have no row of their own unless someone worked. */
const leave = ref([]);
/** What each date of the month is for the office: `{ date, working, holiday, minutes }`, by its working week and holidays. */
const officeDays = ref([]);
/** Working days one person neither came in on nor had leave for. */
const absent = ref({});
/** The whole team's month, added up by the server. Only asked for when it is shown. */
const team = ref(null);
/** People who left and still have days here. */
const former = ref([]);
const formerReady = ref(false);
/** Someone the address names who was not found yet. */
let awaited = '';
const loading = ref(true);
const ledger = ref(null);
const selectedRow = ref(null);
const detailOpen = ref(false);
const touches = ref([]);

const manager = computed(() => office.can('attendance.view'));
const canExport = computed(() => office.can('attendance.export'));
/** An office here has a connector, so there are machine punches to export beside SmackChat's own days. */
const hasMachines = computed(() => Boolean(office.workspace?.attendance?.has_machines));
const exportMenu = ref(null);
/** Which export is being made, so a second click does not start another. */
const exporting = ref('');
const EXPORTS = {
    smackchat: { label: 'SmackChat export', path: '', file: 'attendance', byStatus: true },
    'time-card': { label: 'Time card', path: '/time-card', file: 'attendance-time-card' },
    machine: { label: 'Machine export', path: '/machine', file: 'attendance-machine' },
};
const exportItems = computed(() => [
    { label: EXPORTS.smackchat.label, detail: 'Hours, overtime, leave and absences, as SmackChat worked them out', icon: 'pi pi-table', command: () => download('smackchat') },
    { label: EXPORTS['time-card'].label, detail: 'Every date for each person: clock in, clock out, total time, late and absent', icon: 'pi pi-calendar', command: () => download('time-card') },
    ...(hasMachines.value ? [{ label: EXPORTS.machine.label, detail: 'Every punch, as the attendance machine recorded it', icon: 'pi pi-server', command: () => download('machine') }] : []),
]);
const canCorrect = computed(() => office.can('attendance.correct'));
const people = computed(() => (manager.value ? [...office.members, ...former.value.map((person) => ({ ...person, former: true }))] : []));
const everyone = computed(() => scope.value === EVERYONE);
const scopeOptions = computed(() => [{ id: EVERYONE, name: 'Everyone', avatar_color: '#25231f' }, ...people.value]);
const scopeName = computed(() => scopeOptions.value.find((person) => person.id === scope.value)?.name || 'You');
const minutesOf = (row) => row.counted_minutes ?? row.work_minutes ?? 0;
const sum = (list, value) => list.reduce((total, entry) => total + value(entry), 0);

const stats = computed(() => {
    if (everyone.value) {
        const totals = team.value?.totals || {};

        return { worked: totals.worked || 0, days: totals.dates || 0, leave: totals.leave || 0, average: totals.average || 0, overtime: totals.overtime || 0, breaks: totals.breaks || 0 };
    }

    return {
        worked: sum(rows.value, minutesOf),
        days: rows.value.filter((row) => minutesOf(row) > 0 || ['open', 'on_break'].includes(row.status)).length,
        leave: sum(leave.value, (off) => (off.half ? 0.5 : 1)),
        average: averageWorkdayMinutes(rows.value),
        overtime: sum(rows.value, (row) => row.overtime_minutes || 0),
        breaks: sum(rows.value, (row) => row.break_minutes || 0),
    };
});

/** Who is on the clock right now, whichever month is open. The office keeps this up to date. */
const openToday = computed(() => {
    if (manager.value) return office.activeFloor;

    return ['open', 'on_break'].includes(office.today?.status) ? [{ ...office.today, user_name: auth.user.name }] : [];
});
const nameOf = (row) => row.user_name || memberFor(row.user_id)?.name || 'Teammate';
const liveNeedsEmail = (row) => openToday.value.filter((other) => nameOf(other).trim().toLowerCase() === nameOf(row).trim().toLowerCase()).length > 1;

const teamSummary = computed(() => (team.value?.people || [])
    .map((entry) => {
        const person = memberFor(entry.user_id);

        return {
            ...entry,
            id: entry.user_id,
            name: entry.user_name,
            avatar_color: person?.avatar_color || '#0e7c66',
            avatar_url: person?.avatar_url || null,
            title: person?.title,
            online: person?.online,
            open: openToday.value.some((row) => row.user_id === entry.user_id),
        };
    })
    .sort((a, b) => b.worked - a.worked));

const scopeLeave = computed(() => (everyone.value ? team.value?.leave || [] : leave.value));

/** One person: the type and the pay. Everyone: who. */
function leaveText(offs) {
    if (!offs.length) return '';
    if (everyone.value) return `On leave: ${offs.map((off) => people.value.find((person) => person.id === off.user_id)?.name || 'Former teammate').join(', ')}`;
    const [off] = offs;

    return `${off.type}${off.half ? `, ${off.half} off` : ''} (${off.pay})`;
}

/** How full a day was: hours for one person, hours for each person who worked for everyone. */
function levelOf(minutes) {
    if (!minutes) return 'none';
    if (minutes < 180) return 'low';
    if (minutes < 360) return 'mid';

    return minutes < 480 ? 'high' : 'deep';
}

const heatmap = computed(() => {
    const [year, part] = month.value.split('-').map(Number);
    const first = new Date(year, part - 1, 1);
    const offset = (first.getDay() + 6) % 7;
    const days = new Date(year, part, 0).getDate();
    const cells = Array.from({ length: offset }, () => null);

    for (let day = 1; day <= days; day += 1) {
        const date = `${month.value}-${String(day).padStart(2, '0')}`;
        const row = everyone.value ? null : rows.value.find((entry) => entry.work_date === date);
        const total = everyone.value ? team.value?.dates.find((entry) => entry.date === date) : null;
        const offs = scopeLeave.value.filter((off) => off.date === date);
        const minutes = row ? minutesOf(row) : total?.worked || 0;
        const officeDay = officeDays.value.find((entry) => entry.date === date) || null;
        // What is late or missing is one person's. Everyone's month has the company's days off and its holidays.
        const kind = dayKind({ row, leave: everyone.value ? null : offs[0], day: officeDay, absent: Boolean(absent.value[date]) });
        const short = row?.short_minutes ? `${minutesLabel(row.short_minutes)} less than a full day` : total?.short ? `${total.short} with less than a full day` : '';
        const closed = officeDay?.holiday || (officeDay && !officeDay.working ? DAY_KINDS.off : '');
        const hours = total?.people ? `${total.people} ${total.people === 1 ? 'person' : 'people'} · ${minutesLabel(minutes)}` : minutes ? minutesLabel(minutes) : '';
        cells.push({
            date,
            day,
            minutes,
            row,
            // Everyone's month is about hours; a single person's shows their days off.
            leave: !everyone.value && offs.length ? (offs[0].half ? 'leave-half' : 'leave') : '',
            people: total?.people || 0,
            kind,
            text: [formatFullDay(date), hours || (offs.length || closed ? '' : 'No hours'), short, kind === 'absent' ? 'A working day without hours or leave' : '', closed, leaveText(offs)].filter(Boolean).join(' · '),
            level: levelOf(total?.people ? minutes / total.people : minutes),
            weekend: Boolean(officeDay) && !officeDay.working,
            today: date === isoDate(),
        });
    }

    return cells;
});
/** The marks that are in this month, for its legend. Leave has its own there. */
const marks = computed(() => ['short', 'absent', 'holiday', 'off'].filter((kind) => heatmap.value.some((cell) => cell?.kind === kind)).map((kind) => ({ kind, label: DAY_KINDS[kind] })));
const heatmapWeekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

onMounted(() => {
    // The address names a person by a ref, never by a number.
    const wanted = manager.value && String(route.query.person || '');
    if (wanted === 'everyone') scope.value = EVERYONE;
    else if (wanted) scope.value = people.value.find((person) => person.ref === wanted)?.id ?? scope.value;
    if (wanted && scope.value === auth.user.id) awaited = wanted;
    load();
    loadFormer();
    window.addEventListener('smack-attendance', refresh);
    window.addEventListener('smack-leave', refresh);
});
onBeforeUnmount(() => {
    window.removeEventListener('smack-attendance', refresh);
    window.removeEventListener('smack-leave', refresh);
});

watch([month, scope], () => { pickedDay.value = null; });
watch([month, scope, tab], ([, nextScope, nextTab], [, previousScope, previousTab]) => {
    if (nextScope !== previousScope) awaited = '';
    const person = awaited || (scope.value === auth.user.id ? undefined : everyone.value ? 'everyone' : people.value.find((entry) => entry.id === scope.value)?.ref);
    router.replace({ query: { ...route.query, month: month.value, person, tab: nextTab === 'overview' ? undefined : nextTab } });
    if (nextTab === 'ledger' && previousTab !== 'ledger') return;
    load();
});
// Someone who may no longer see the others is back on their own month.
watch(manager, (allowed) => {
    if (allowed) loadFormer();
    if (!allowed) {
        scope.value = auth.user.id;
        if (tab.value === 'team') tab.value = 'overview';
    }
});

let asked = 0;

/** Only what is on the screen: one person's month, or the team's totals. The ledger loads its own page. */
async function load({ quiet = false } = {}) {
    if (tab.value === 'ledger') {
        loading.value = false;
        return;
    }

    const mine = ++asked;
    const totals = everyone.value || tab.value === 'team';
    // News from the office does not turn a load someone waits for into a silent one.
    const silent = quiet && !loading.value;
    loading.value = !silent;
    // One person's hours never stand under the next one's name.
    if (!silent) {
        rows.value = [];
        leave.value = [];
        officeDays.value = [];
        absent.value = {};
        team.value = null;
    }
    try {
        const { data } = totals
            ? await api.get(`/workspaces/${office.slug}/attendance/summary`, { params: { month: month.value } })
            : await api.get(`/workspaces/${office.slug}/attendance`, { params: { month: month.value, user_id: scope.value } });
        // Another person or month was chosen while this one was on its way.
        if (mine !== asked) return;
        officeDays.value = data.calendar;
        if (totals) {
            team.value = data;
            absent.value = {};
        } else {
            rows.value = data.rows;
            leave.value = data.leave;
            absent.value = data.absent;
        }
    } catch (error) {
        if (mine === asked && !silent) toast.add({ severity: 'error', summary: 'Attendance', detail: errorText(error), life: 3500 });
    } finally {
        if (mine === asked) loading.value = false;
    }
}

function refresh() {
    load({ quiet: true });
    ledger.value?.reload();
}

async function loadFormer() {
    if (!manager.value) return;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/attendance/former`);
        former.value = data.people;
        const person = former.value.find((entry) => entry.ref === awaited);
        if (person) scope.value = person.id;
    } catch {
        // Everyone who is still here can be chosen without it.
    } finally {
        formerReady.value = true;
    }
}

function moveMonth(direction) {
    month.value = shiftMonth(month.value, direction);
}

function thisMonth() {
    month.value = currentMonth();
}

/**
 * What is on the screen: the ledger's filters, or this month for whoever is chosen.
 * The time card and the machines' own punches are of the same dates and people.
 */
async function download(kind = 'smackchat') {
    if (exporting.value) return;
    const onLedger = tab.value === 'ledger' && ledger.value;
    if (onLedger && !ledger.value.ready()) return;
    const { label, path, file, byStatus } = EXPORTS[kind];
    const { status, ...chosen } = onLedger
        ? ledger.value.params()
        : { month: month.value, ...(everyone.value || tab.value === 'team' ? {} : { people: [scope.value] }) };
    // A punch has no status, and a time card has every date whatever became of it.
    const params = byStatus && status ? { ...chosen, status } : chosen;

    exporting.value = kind;
    try {
        const response = await api.get(`/workspaces/${office.slug}/attendance/export${path}`, {
            params,
            responseType: 'blob',
        });
        const url = URL.createObjectURL(response.data);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${file}-${office.slug}-${params.month || `${params.from}_${params.to}`}.xlsx`;
        link.click();
        URL.revokeObjectURL(url);
    } catch (error) {
        // The answer was asked for as a file, so the reason comes as one too.
        const reason = await error?.response?.data?.text?.().then(JSON.parse).catch(() => null);
        toast.add({ severity: 'error', summary: label, detail: reason?.message || errorText(error), life: 6000 });
    } finally {
        exporting.value = '';
    }
}

function memberFor(userId) {
    return office.members.find((person) => Number(person.id) === Number(userId)) || null;
}

/** What the ledger says about a day, worst news first. */
function dayState(row) {
    if (row.needs_review) return { label: 'Needs review', severity: 'warn' };
    if (row.missing_checkout) return { label: 'No check-out', severity: 'danger' };
    if (row.status === 'completed' && row.provisional) return { label: 'Out', severity: 'secondary' };
    if (row.short_minutes) return { label: 'Short day', severity: 'warn' };

    return { label: statusLabel(row.status), severity: statusSeverity(row.status) };
}

const fix = reactive({ open: false, in: '', out: '', next: false, busy: false });

/** The office's wall clock, whatever zone this browser is in. */
function officeClock(value) {
    return value
        ? new Intl.DateTimeFormat('en-GB', { timeZone: office.workspace.timezone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(value))
        : '';
}

/** That wall clock on that date as an exact moment. Asked twice, so a clock change that day is right too. */
function officeMoment(date, clock) {
    const wanted = Date.parse(`${date}T${clock}:00Z`);
    let guess = wanted;
    for (let pass = 0; pass < 2; pass += 1) {
        const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', {
            timeZone: office.workspace.timezone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
        }).formatToParts(new Date(guess)).map((part) => [part.type, part.value]));
        guess += wanted - Date.parse(`${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}:00Z`);
    }

    return new Date(guess).toISOString();
}

function nextDate(date) {
    return new Date(Date.parse(`${date}T12:00:00Z`) + 86400000).toISOString().slice(0, 10);
}

function startFix() {
    const row = selectedRow.value;
    Object.assign(fix, {
        open: true,
        busy: false,
        in: officeClock(row.check_in_at),
        out: officeClock(row.check_out_at),
        next: !!row.check_out_at && isoDateInZone(office.workspace.timezone, new Date(row.check_out_at)) > row.work_date,
    });
}

async function saveDay(request, done) {
    fix.busy = true;
    try {
        const { data } = await request();
        selectedRow.value = { ...selectedRow.value, ...data.day };
        fix.open = false;
        loadTouches(selectedRow.value);
        toast.add({ severity: 'success', summary: 'Attendance', detail: done, life: 2600 });
        refresh();
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Attendance', detail: errorText(error), life: 4500 });
    } finally {
        fix.busy = false;
    }
}

function saveFix() {
    const date = selectedRow.value.work_date;
    saveDay(() => api.put(`/workspaces/${office.slug}/attendance/days/${selectedRow.value.id}`, {
        check_in_at: officeMoment(date, fix.in),
        check_out_at: officeMoment(fix.next ? nextDate(date) : date, fix.out),
    }), 'The day is corrected.');
}

function review(use) {
    saveDay(() => api.post(`/workspaces/${office.slug}/attendance/days/${selectedRow.value.id}/review`, { use }), use === 'machine' ? 'The machine\'s record is used.' : 'SmackChat\'s record is kept.');
}

function statusSeverity(status) {
    if (status === 'completed') return 'success';
    if (status === 'on_break') return 'warn';
    if (status === 'open') return 'info';

    return 'secondary';
}

function statusLabel(status) {
    if (status === 'completed') return 'Complete';
    if (status === 'on_break') return 'On break';
    if (status === 'open') return 'Open';

    return 'Not started';
}

function notes(row) {
    return [row.short_minutes ? `${minutesLabel(row.short_minutes)} less than a full day` : null, row.leave ? `On leave: ${row.leave.type}${row.leave.half ? `, ${row.leave.half}` : ''} (${row.leave.pay})` : null, row.holiday_name, row.non_working_day ? 'Off day' : null, row.outside_hours ? 'Outside hours' : null, row.source === 'machine' ? 'From the attendance machine' : null, row.source === 'both' ? 'From SmackChat and the machine' : null, row.corrected ? 'Checked by a manager' : null].filter(Boolean).join(' · ');
}

function shiftLabel(type) {
    return {
        check_in: 'Checked in',
        break_in: 'Break started',
        break_out: 'Back to work',
        check_out: 'Checked out',
    }[type] || type;
}

function selectPerson(personId) {
    scope.value = personId;
    tab.value = 'overview';
}

function inspectRow(row) {
    selectedRow.value = row;
    detailOpen.value = true;
    loadTimeline(row);
    loadTouches(row);
}

// The month has the hours of every day, not each punch. Those come when a day is opened.
async function loadTimeline(row) {
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/attendance/days/${row.id}`);
        if (selectedRow.value?.id === row.id && !fix.busy) {
            selectedRow.value = { ...selectedRow.value, ...data.day };
        }
    } catch {
        // The card is complete without it.
    }
}

// Everything the machine recorded that day, also the touches that did not change the hours.
async function loadTouches(row) {
    touches.value = [];
    if (!row?.id || (row.source === 'app' && !row.needs_review)) {
        return;
    }

    try {
        const { data } = await api.get(`/workspaces/${office.slug}/attendance/days/${row.id}/touches`);
        if (selectedRow.value?.id === row.id) {
            touches.value = data.touches;
        }
    } catch {
        // The card is complete without them.
    }
}

// Phones have no hover, so the heatmap tooltip never shows. Tapping a day
// with no record shows its hours here; a day with a record opens its details.
const pickedDay = ref(null);

function pickDay(cell) {
    if (cell.row) {
        pickedDay.value = null;
        inspectRow(cell.row);

        return;
    }

    pickedDay.value = cell;
}
</script>

<template>
    <div class="page attendance-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Attendance <template v-if="tab !== 'ledger'"><span class="dot-sep">·</span> {{ formatMonth(month) }}</template></p>
                <h1 class="display-title">{{ manager ? 'The floor, in focus' : 'Your hours, in focus' }}</h1>
                <p class="lede">A clear read on who worked, when, and how the month is shaping up.</p>
            </div>
            <div class="page-tools">
                <div v-if="tab !== 'ledger'" class="month-switcher">
                    <Button icon="pi pi-chevron-left" text rounded aria-label="Previous month" @click="moveMonth(-1)" />
                    <button type="button" class="month-label" @click="thisMonth">{{ formatMonth(month) }}</button>
                    <Button icon="pi pi-chevron-right" text rounded aria-label="Next month" @click="moveMonth(1)" />
                </div>
                <template v-if="canExport">
                    <Button
                        label="Export"
                        :icon="exporting ? 'pi pi-spin pi-spinner' : 'pi pi-download'"
                        severity="secondary"
                        outlined
                        :disabled="Boolean(exporting)"
                        aria-haspopup="true"
                        aria-controls="attendance-export-menu"
                        @click="exportMenu.toggle($event)"
                    />
                    <Menu id="attendance-export-menu" ref="exportMenu" :model="exportItems" popup class="export-menu">
                        <template #item="{ item, props }">
                            <a class="export-item" v-bind="props.action">
                                <span class="export-item-icon"><i :class="item.icon" /></span>
                                <span class="export-item-copy">
                                    <strong>{{ item.label }}</strong>
                                    <small>{{ item.detail }}</small>
                                </span>
                            </a>
                        </template>
                    </Menu>
                </template>
            </div>
        </header>

        <div v-if="tab === 'overview'" class="stat-strip" :aria-busy="loading">
            <div class="stat-card">
                <span class="stat-icon"><i class="pi pi-clock" /></span>
                <div><strong>{{ loading ? '–' : minutesLabel(stats.worked) }}</strong><small>Total worked</small></div>
                <Tag v-if="openToday.length && (everyone || !manager)" :value="`${openToday.length} live`" severity="success" />
            </div>
            <div class="stat-card">
                <span class="stat-icon amber"><i class="pi pi-calendar" /></span>
                <div><strong>{{ loading ? '–' : stats.days }}</strong><small>Days with hours</small></div>
            </div>
            <div v-if="stats.leave" class="stat-card">
                <span class="stat-icon amber"><i class="pi pi-calendar-minus" /></span>
                <div><strong>{{ stats.leave }}</strong><small>{{ stats.leave === 1 ? 'Day' : 'Days' }} of leave</small></div>
            </div>
            <div class="stat-card">
                <span class="stat-icon blue"><i class="pi pi-chart-line" /></span>
                <div><strong>{{ loading ? '–' : minutesLabel(stats.average) }}</strong><small>Average day</small></div>
            </div>
            <div class="stat-card">
                <span class="stat-icon amber"><i class="pi pi-hourglass" /></span>
                <div><strong>{{ loading ? '–' : minutesLabel(stats.overtime) }}</strong><small>Overtime</small></div>
            </div>
            <div class="stat-card">
                <span class="stat-icon rose"><i class="pi pi-pause" /></span>
                <div><strong>{{ loading ? '–' : minutesLabel(stats.breaks) }}</strong><small>Break time</small></div>
            </div>
        </div>

        <Tabs v-model:value="tab" lazy class="attendance-tabs">
            <TabList>
                <Tab value="overview"><i class="pi pi-chart-bar" /> Overview</Tab>
                <Tab value="ledger"><i class="pi pi-list" /> Ledger</Tab>
                <Tab value="team" v-if="manager"><i class="pi pi-users" /> Team</Tab>
            </TabList>

            <TabPanels>
                <TabPanel value="overview">
                    <div class="attendance-grid">
                        <section class="panel attendance-heat">
                            <header class="card-head">
                                <div>
                                    <p class="card-kicker">Pulse</p>
                                    <h2>{{ formatMonth(month) }} <span class="muted">· {{ scopeName }}</span></h2>
                                </div>
                                <Select
                                    v-if="manager"
                                    v-model="scope"
                                    :options="scopeOptions"
                                    option-label="name"
                                    option-value="id"
                                    class="scope-select"
                                    filter
                                    aria-label="Whose month"
                                >
                                    <template #value="slotProps">
                                        <div v-if="slotProps.value !== null" class="select-person compact">
                                            <span class="person-dot" :style="{ background: scopeOptions.find((person) => person.id === slotProps.value)?.avatar_color }" />
                                            <span>{{ scopeOptions.find((person) => person.id === slotProps.value)?.name }}</span>
                                        </div>
                                    </template>
                                    <template #option="slotProps">
                                        <div class="select-person compact">
                                            <span class="person-dot" :style="{ background: slotProps.option.avatar_color }" />
                                            <span>{{ slotProps.option.name }}<small v-if="slotProps.option.former"> · former</small></span>
                                        </div>
                                    </template>
                                </Select>
                            </header>

                            <div class="heatmap">
                                <span v-for="day in heatmapWeekdays" :key="day" class="heat-weekday">{{ day }}</span>
                                <template v-for="(cell, index) in heatmap" :key="cell?.date || `empty-${index}`">
                                    <span v-if="!cell" class="heat-cell empty" />
                                    <button
                                        v-else
                                        type="button"
                                        class="heat-cell"
                                        :class="[`level-${cell.level}`, cell.leave, `is-${cell.kind}`, { weekend: cell.weekend, today: cell.today }]"
                                        v-tooltip.top="cell.text"
                                        :aria-label="cell.text"
                                        @click="pickDay(cell)"
                                    >
                                        <span>{{ cell.day }}</span>
                                        <small v-if="cell.people" class="heat-people"><i class="pi pi-user" /> {{ cell.people }}</small>
                                        <i v-if="cell.row?.status === 'open' || cell.row?.status === 'on_break'" class="live-dot pulsing" />
                                    </button>
                                </template>
                            </div>

                            <p v-if="pickedDay" class="heat-picked" role="status">
                                {{ pickedDay.text }}
                            </p>

                            <div class="heat-legend">
                                <span>Less</span>
                                <i class="level-none" /><i class="level-low" /><i class="level-mid" /><i class="level-high" /><i class="level-deep" />
                                <span>More</span>
                                <template v-if="!everyone && scopeLeave.length"><i class="leave" /><span>Leave</span></template>
                                <template v-for="mark in marks" :key="mark.kind"><i :class="`is-${mark.kind}`" /><span>{{ mark.label }}</span></template>
                                <span class="heat-note">{{ openToday.length ? `${openToday.length} shift${openToday.length === 1 ? '' : 's'} on the clock now` : 'No live shifts' }}</span>
                            </div>
                        </section>

                        <section class="panel today-summary">
                            <header class="card-head">
                                <div>
                                    <p class="card-kicker">Today</p>
                                    <h2>{{ formatFullDay() }}</h2>
                                </div>
                                <Tag :value="manager ? 'Team' : 'You'" severity="secondary" />
                            </header>
                            <div v-if="openToday.length" class="live-list">
                                <div v-for="row in openToday" :key="row.user_id" class="live-row">
                                    <span class="presence-avatar online">
                                        <PersonAvatar :person="memberFor(row.user_id)" :name="nameOf(row)" />
                                    </span>
                                    <span>
                                        <strong>{{ nameOf(row) }}</strong>
                                        <small>
                                            {{ row.status === 'on_break' ? 'On a break' : 'Working now' }}
                                            · in at {{ formatClock(row.check_in_at) }}
                                            <template v-if="liveNeedsEmail(row) && row.user_email"> · {{ row.user_email }}</template>
                                        </small>
                                    </span>
                                    <Tag :value="row.status === 'on_break' ? 'Break' : 'Live'" :severity="row.status === 'on_break' ? 'warn' : 'success'" />
                                </div>
                            </div>
                            <div v-else class="empty-mini">
                                <i class="pi pi-sun" />
                                <p>{{ manager ? 'No one is on the clock right now.' : 'You are not on the clock right now.' }}</p>
                            </div>
                            <Divider />
                            <div class="today-meta">
                                <div><span>Working days</span><strong>{{ office.workspace.work_days?.length || 5 }}</strong></div>
                                <div><span>Office hours</span><strong>{{ office.workspace.work_start }}–{{ office.workspace.work_end }}<template v-if="office.workspace.hours_name"> ({{ office.workspace.hours_name }})</template></strong></div>
                                <div><span>Timezone</span><strong>{{ office.workspace.timezone }}</strong></div>
                            </div>
                        </section>
                    </div>
                </TabPanel>

                <TabPanel value="ledger">
                    <AttendanceLedger ref="ledger" :people="people" :people-ready="formerReady" :sees-everyone="manager" :day-state="dayState" @inspect="inspectRow" />
                </TabPanel>

                <TabPanel value="team" v-if="manager">
                    <div class="team-grid">
                        <button
                            v-for="person in teamSummary"
                            :key="person.id"
                            type="button"
                            class="team-card"
                            :class="{ selected: scope === person.id }"
                            @click="selectPerson(person.id)"
                        >
                            <span class="presence-avatar" :class="{ online: person.online }">
                                <PersonAvatar :person="person" />
                            </span>
                            <span class="team-copy">
                                <strong>{{ person.name }}</strong>
                                <small>{{ person.title || 'Teammate' }}</small>
                            </span>
                            <span class="team-hours">
                                <strong>{{ minutesLabel(person.worked) }}</strong>
                                <small>{{ person.days }} day{{ person.days === 1 ? '' : 's' }}<template v-if="person.overtime"> · {{ minutesLabel(person.overtime) }} overtime</template></small>
                            </span>
                            <Tag v-if="person.open" value="Live" severity="success" />
                        </button>
                        <Skeleton v-for="index in loading ? 4 : 0" :key="index" height="4.5rem" border-radius="16px" />
                        <div v-if="!loading && !teamSummary.length" class="empty-state small">
                            <i class="pi pi-users" />
                            <p>No team attendance in this month yet.</p>
                        </div>
                    </div>
                </TabPanel>
            </TabPanels>
        </Tabs>

        <Dialog v-model:visible="detailOpen" modal :style="{ width: '34rem' }" class="smack-dialog" @hide="selectedRow = null; fix.open = false">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-stopwatch" /></span>
                    <div>
                        <strong>{{ selectedRow ? formatFullDay(selectedRow.work_date) : 'Shift' }}</strong>
                        <small>{{ selectedRow?.user_name }}</small>
                    </div>
                </div>
            </template>
            <div v-if="selectedRow" class="shift-detail">
                <div class="shift-detail-stats">
                    <div><span>Worked</span><strong>{{ selectedRow.counted_label || selectedRow.work_label }}</strong></div>
                    <div><span>Regular</span><strong>{{ selectedRow.regular_label || '0m' }}</strong></div>
                    <div><span>Overtime</span><strong>{{ selectedRow.overtime_label || '0m' }}</strong></div>
                    <div><span>Breaks</span><strong>{{ selectedRow.break_label }}</strong></div>
                </div>
                <div class="shift-detail-times">
                    <span><i class="pi pi-sign-in" /> {{ selectedRow.check_in_at ? formatClock(selectedRow.check_in_at) : 'Not checked in' }}</span>
                    <span><i class="pi pi-sign-out" /> {{ selectedRow.check_out_at ? formatClock(selectedRow.check_out_at) : selectedRow.missing_checkout ? 'No check-out' : 'Still open' }}</span>
                </div>
                <ol v-if="selectedRow.events?.length" class="event-timeline">
                    <li v-for="event in selectedRow.events" :key="`${event.type}-${event.happened_at}`">
                        <span class="timeline-dot" />
                        <span>{{ shiftLabel(event.type) }}</span>
                        <time>{{ formatClock(event.happened_at) }}</time>
                    </li>
                </ol>
                <section v-if="touches.length" class="touch-list" aria-labelledby="touch-list-title">
                    <h3 id="touch-list-title">Touches at the machine</h3>
                    <ol class="event-timeline">
                        <li v-for="(touch, index) in touches" :key="index" :class="{ 'is-uncounted': !touch.counted }">
                            <span class="timeline-dot" />
                            <span>{{ touch.counted ? shiftLabel(touch.counted) : 'No change to the hours' }}</span>
                            <time>{{ formatClock(touch.at) }}</time>
                        </li>
                    </ol>
                </section>
                <Message v-if="notes(selectedRow)" severity="info" :closable="false">{{ notes(selectedRow) }}</Message>
                <div v-if="canCorrect && selectedRow.needs_review" class="day-review">
                    <p>The attendance machine also has punches for this day. These hours are SmackChat's. Which record is right?</p>
                    <div class="settings-actions">
                        <Button label="Keep SmackChat's" size="small" severity="secondary" outlined :disabled="fix.busy" @click="review('app')" />
                        <Button label="Use the machine's" size="small" :disabled="fix.busy" @click="review('machine')" />
                    </div>
                </div>
                <form v-else-if="canCorrect && fix.open" class="day-fix" @submit.prevent="saveFix">
                    <div class="field">
                        <label for="fix-in">Check in</label>
                        <DateField v-model="fix.in" input-id="fix-in" time required />
                    </div>
                    <div class="field">
                        <label for="fix-out">Check out</label>
                        <DateField v-model="fix.out" input-id="fix-out" time required />
                    </div>
                    <label class="day-fix-next"><ToggleSwitch v-model="fix.next" /> Left after midnight</label>
                    <p class="fine">Office time ({{ office.workspace.timezone }}). Later machine punches will not change this day.</p>
                    <div class="settings-actions">
                        <Button type="submit" label="Save times" size="small" :loading="fix.busy" />
                        <Button label="Cancel" size="small" severity="secondary" text @click="fix.open = false" />
                    </div>
                </form>
                <Button v-else-if="canCorrect && (selectedRow.status === 'completed' && !selectedRow.provisional)" label="Correct times" icon="pi pi-pencil" size="small" severity="secondary" outlined class="day-fix-open" @click="startFix" />
            </div>
        </Dialog>
    </div>
</template>
