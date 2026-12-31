<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import AttendanceLedger from '@/components/AttendanceLedger.vue';
import DayPeek from '@/components/attendance/DayPeek.vue';
import FloorLine from '@/components/attendance/FloorLine.vue';
import MonthTable from '@/components/attendance/MonthTable.vue';
import TeamDay from '@/components/attendance/TeamDay.vue';
import TeamTable from '@/components/attendance/TeamTable.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import UiStepper from '@/components/ui/UiStepper.vue';
import { dayKind } from '@/lib/attendance';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { averageWorkdayMinutes, currentMonth, formatFullDay, formatMonth, isoDateInZone, minutesLabel, shiftMonth, wallClockLabel } from '@/time';

const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();

const EVERYONE = 0;
const tabs = ['overview', 'ledger', ...(office.can('attendance.view') ? ['team'] : [])];
const tab = ref(tabs.includes(route.query.tab) ? route.query.tab : 'overview');
const month = ref(route.query.month && /^\d{4}-\d{2}$/.test(route.query.month) ? route.query.month : currentMonth());
const scope = ref(auth.user.id);
/** One person's month. */
const rows = ref([]);
/** Approved leave days of the month. They have no row of their own unless someone worked. */
const leave = ref([]);
/** What each date of the month is for the office, and the working days this person missed (`{ date: how much }`). */
const officeDays = ref([]);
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

const manager = computed(() => office.can('attendance.view'));
const canExport = computed(() => office.can('attendance.export'));
/** An office here has a connector, so there are machine punches to export beside SmackChat's own days. */
const hasMachines = computed(() => Boolean(office.workspace?.attendance?.has_machines));
const exportMenu = ref(null);
/** Which export is being made, so a second click does not start another. */
const exporting = ref('');
/** The files there are: where each is, what its name starts with, and whether a chosen status counts in it. */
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
const people = computed(() => (manager.value ? [...office.members, ...former.value.map((person) => ({ ...person, former: true }))] : []));
const everyone = computed(() => scope.value === EVERYONE);
const scopeOptions = computed(() => [{ id: EVERYONE, name: 'Everyone' }, ...people.value]);
const today = computed(() => isoDateInZone(office.workspace.timezone));
const fullDay = computed(() => office.workspace.standard_officeDayminutes || 480);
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

const teamSummary = computed(() => (team.value?.people || [])
    .map((entry) => {
        const person = memberFor(entry.user_id);

        return {
            ...entry,
            id: entry.user_id,
            name: entry.user_name,
            person,
            title: person ? person.title : 'Former teammate',
            average: entry.days ? Math.round(entry.worked / entry.days) : 0,
            open: openToday.value.some((row) => row.user_id === entry.user_id),
        };
    }));

const scopeLeave = computed(() => (everyone.value ? team.value?.leave || [] : leave.value));

const nameFor = (id) => people.value.find((person) => person.id === id)?.name || 'Former teammate';

/** The word in a day that is not an ordinary one. */
function dayLabel(kind, { row, off, day }) {
    if (row?.needs_review) return 'Needs review';
    if (kind === 'holiday') return day.holiday;
    if (kind === 'off') return 'Day off';
    if (kind === 'leave') return off.type;
    if (kind === 'unclear') return 'No check-out';
    if (kind === 'absent') return 'No hours';
    if (kind === 'short') return `${minutesLabel(row.short_minutes)} short`;

    return off ? `${off.type}, ${off.half}` : '';
}

/** One person: the type and the pay. Everyone: who. */
function leaveText(offs) {
    if (!offs.length) return '';
    if (everyone.value) return `On leave: ${offs.map((off) => nameFor(off.user_id)).join(', ')}`;
    const [off] = offs;

    return `${off.type}${off.half ? `, ${off.half} off` : ''} (${off.pay})`;
}

const calendar = computed(() => {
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
        const off = everyone.value ? null : offs[0] || null;
        const kind = dayKind({ row, leave: off, day: officeDay, absent: Boolean(absent.value[date]) });
        const short = total?.short || 0;
        const label = dayLabel(kind, { row, off, day: officeDay }) || (short ? `${short} short` : '');
        const hours = total?.people ? `${total.people} ${total.people === 1 ? 'person' : 'people'}, ${minutesLabel(minutes)}` : minutes ? minutesLabel(minutes) : '';
        cells.push({
            date,
            day,
            minutes,
            kind,
            label,
            full: officeDay?.minutes,
            // Of one person the server says it: half a day of leave makes a full day shorter.
            overtime: row ? row.overtime_minutes || 0 : undefined,
            row,
            attention: Boolean(row?.needs_review || row?.missing_checkout),
            people: total?.people || 0,
            short,
            text: [formatFullDay(date), hours || (offs.length || ['off', 'holiday'].includes(kind) ? '' : 'No hours'), leaveText(offs), short ? `${short} with less than a full day` : ['leave', 'absent'].includes(kind) || label.startsWith(off?.type) ? '' : label].filter(Boolean).join(', '),
            live: ['open', 'on_break'].includes(row?.status),
            today: date === today.value,
        });
    }

    return cells;
});
const views = computed(() => [
    { value: 'overview', label: 'Overview' },
    { value: 'ledger', label: 'Ledger' },
    ...(manager.value ? [{ value: 'team', label: 'Team' }] : []),
]);

/** Everyone who was in today, whoever is still here first. */
const floor = computed(() => {
    const rows = manager.value ? office.floorRows : office.today?.check_in_at ? [{ ...office.today, user_name: auth.user.name }] : [];
    const order = { open: 0, on_break: 1 };

    return rows
        .filter((row) => row.check_in_at)
        .sort((a, b) => (order[a.status] ?? 2) - (order[b.status] ?? 2) || new Date(a.check_in_at) - new Date(b.check_in_at))
        .map((row) => ({ id: row.user_id, name: nameOf(row), person: memberFor(row.user_id), row }));
});
const awayToday = computed(() => office.members.length - floor.value.length);

/**
 * The day that is open beside the page: `{ date, id, row }`, with the person of it. It is in the address as
 * its date and, for someone else than the page shows, a ref. Someone's own month knows its row by itself.
 */
const opened = ref(null);
const openedRow = computed(() => (tab.value === 'overview' && opened.value?.id === scope.value ? rows.value.find((row) => row.work_date === opened.value.date) : null) || opened.value?.row || null);
const openedCell = computed(() => calendar.value.find((cell) => cell?.date === opened.value?.date));
const openedLeave = computed(() => leave.value.find((off) => off.date === opened.value?.date && opened.value.id === scope.value) || null);
const awayOn = computed(() => scopeLeave.value.filter((off) => off.date === opened.value?.date)
    .map((off) => ({ id: off.user_id, name: nameFor(off.user_id), person: memberFor(off.user_id), half: off.half })));
const refOf = (id) => (id === auth.user.id ? undefined : id === EVERYONE ? 'everyone' : people.value.find((person) => person.id === id)?.ref);

function openDay(day) {
    opened.value = day;
    router.replace({ query: { ...route.query, day: day?.date, of: day && (tab.value === 'ledger' || day.id !== scope.value) ? refOf(day.id) : undefined } });
}
const inspect = (row) => openDay({ date: row.work_date, id: Number(row.user_id), row });

/** A day of the address. In the ledger, or for someone else, its row is asked for by itself. */
async function openWanted({ day, of }) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day || '') || tab.value === 'team' || (awaited && !of)) return;
    if (tab.value === 'overview' && !of) {
        if (day.startsWith(month.value)) opened.value = { date: day, id: scope.value };
        return;
    }
    const id = !of || !manager.value ? auth.user.id : people.value.find((person) => person.ref === of)?.id;
    if (!id) return;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/attendance/ledger`, { params: { from: day, to: day, people: [id] } });
        if (!opened.value && data.rows[0]) opened.value = { date: day, id, row: data.rows[0] };
    } catch {
        // The page is complete without it.
    }
}

/** From a day of everyone to each of them. The ledger reads its dates from the address. */
async function showInLedger() {
    const { date } = opened.value;
    await router.replace({ query: { ...route.query, from: date, to: date, people: undefined, status: undefined, view: undefined } });
    tab.value = 'ledger';
}

onMounted(() => {
    // The address names a person by a ref, never by a number.
    const wanted = manager.value && String(route.query.person || '');
    if (wanted === 'everyone') scope.value = EVERYONE;
    else if (wanted) scope.value = people.value.find((person) => person.ref === wanted)?.id ?? scope.value;
    if (wanted && scope.value === auth.user.id) awaited = wanted;
    load();
    const { day, of } = route.query;
    openWanted({ day, of });
    loadFormer().then(() => {
        if (of && !opened.value && route.query.day === day) openWanted({ day, of });
    });
    window.addEventListener('smack-attendance', refresh);
    window.addEventListener('smack-leave', refresh);
});
onBeforeUnmount(() => {
    window.removeEventListener('smack-attendance', refresh);
    window.removeEventListener('smack-leave', refresh);
});

watch([month, scope, tab], ([, nextScope, nextTab], [, previousScope, previousTab]) => {
    if (nextScope !== previousScope) awaited = '';
    // A day belongs to the month and the person it was opened from.
    opened.value = null;
    router.replace({ query: { ...route.query, month: month.value, person: awaited || refOf(scope.value), tab: nextTab === 'overview' ? undefined : nextTab, day: undefined, of: undefined } });
    if (nextTab === 'ledger' && previousTab !== 'ledger') return;
    load();
});
// Someone who may no longer see the others is back on their own month.
watch(manager, (allowed) => {
    if (allowed) loadFormer();
    if (!allowed) {
        scope.value = auth.user.id;
        opened.value = null;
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
        absent.value = {};
        officeDays.value = [];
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
            absent.value = data.absent;
            rows.value = data.rows;
            leave.value = data.leave;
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
 * `machine` is the machines' own punches for the same dates and people, `time-card` a row for each date.
 */
async function download(kind) {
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

function selectPerson(personId) {
    scope.value = personId;
    tab.value = 'overview';
}
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment v-model="tab" :options="views" aria-label="Part of attendance" />
            <template #end>
                <Select v-if="manager && tab === 'overview'" v-model="scope" :options="scopeOptions" option-label="name" option-value="id" filter aria-label="Whose month" class="whose">
                    <template #option="{ option }">
                        <span class="select-person"><PersonAvatar v-if="option.id" :person="option" /><span>{{ option.name }}<small v-if="option.former">Former teammate</small></span></span>
                    </template>
                </Select>
                <UiStepper v-if="tab !== 'ledger'" :label="formatMonth(month)" @step="moveMonth" @now="thisMonth" />
                <template v-if="canExport">
                    <Button label="Export" icon="pi pi-download" severity="secondary" :loading="Boolean(exporting)" aria-haspopup="true" aria-controls="attendance-export-menu" @click="exportMenu.toggle($event)" />
                    <Menu id="attendance-export-menu" ref="exportMenu" :model="exportItems" popup>
                        <template #item="{ item, props }">
                            <a v-bind="props.action" class="export"><i :class="item.icon" aria-hidden="true" /><span><strong>{{ item.label }}</strong><small>{{ item.detail }}</small></span></a>
                        </template>
                    </Menu>
                </template>
            </template>
        </UiBar>

        <template v-if="tab === 'overview'">
            <UiStats :busy="loading">
                <UiStat label="Worked" :value="loading ? '–' : minutesLabel(stats.worked)" :note="loading ? '' : `${stats.days} ${stats.days === 1 ? 'day' : 'days'} with hours`" />
                <UiStat label="Average day" :value="loading ? '–' : minutesLabel(stats.average)" :note="`A full day is ${minutesLabel(fullDay)}`" />
                <UiStat label="Overtime" :value="loading ? '–' : minutesLabel(stats.overtime)" />
                <UiStat label="Breaks" :value="loading ? '–' : minutesLabel(stats.breaks)" />
                <UiStat v-if="stats.leave" label="Leave" :value="`${stats.leave} ${stats.leave === 1 ? 'day' : 'days'}`" />
            </UiStats>
            <MonthTable :cells="calendar" :standard="fullDay" :chosen="opened?.id === scope ? opened.date : ''" :busy="loading" @pick="(cell) => openDay({ date: cell.date, id: scope })" />

            <section class="floor" aria-labelledby="floor-title">
                <header>
                    <h2 id="floor-title" class="section-title">{{ manager ? `${openToday.length} on the clock` : openToday.length ? 'You are on the clock' : 'Not on the clock' }}</h2>
                    <p class="muted">{{ formatFullDay() }}<template v-if="manager && awayToday > 0">, {{ awayToday }} {{ awayToday === 1 ? 'person has' : 'people have' }} not been in</template>. The office is open {{ wallClockLabel(office.workspace.work_start) }} to {{ wallClockLabel(office.workspace.work_end) }}<template v-if="office.workspace.hours_name"> ({{ office.workspace.hours_name }})</template>, {{ office.workspace.timezone }} time.</p>
                </header>
                <FloorLine v-if="floor.length" :people="floor" :start="office.workspace.work_start" :end="office.workspace.work_end" :zone="office.workspace.timezone" :chosen="opened?.row && opened.date === opened.row.work_date && opened.date === today ? opened.id : null" @pick="(line) => inspect(line.row)" />
                <UiEmpty v-else icon="pi pi-clock">{{ manager ? 'Nobody has checked in yet today.' : 'You have not checked in today.' }}</UiEmpty>
            </section>
        </template>

        <AttendanceLedger v-if="tab === 'ledger'" ref="ledger" :people="people" :people-ready="formerReady" :sees-everyone="manager" :chosen="opened?.row?.id" @inspect="inspect" />
        <TeamTable v-if="tab === 'team' && manager" :people="teamSummary" :totals="team?.totals" :loading="loading" @pick="selectPerson" />

        <template v-if="opened" #peek>
            <TeamDay v-if="opened.id === EVERYONE" :key="opened.date" :date="opened.date" :people="openedCell?.people" :minutes="openedCell?.minutes" :away="awayOn" @close="openDay(null)" @ledger="showInLedger" />
            <DayPeek v-else :key="`${opened.id}-${opened.date}`" :date="opened.date" :row="openedRow" :person="memberFor(opened.id)" :name="openedRow?.user_name || (opened.id === auth.user.id ? auth.user.name : nameFor(opened.id))" :leave="openedLeave" :kind="openedCell?.kind" :office-day="officeDays.find((entry) => entry.date === opened.date)" :loading="loading" @close="openDay(null)" @changed="refresh" />
        </template>
    </UiSplit>
</template>

<style scoped>
.whose { width: 190px; }

.export { max-width: 320px; height: auto; padding-block: 8px; align-items: flex-start; }
.export > span { display: grid; gap: 1px; }
.export strong { font-weight: 500; }
.export small { color: var(--muted); font-size: var(--type-sm); line-height: 1.4; }

.floor {
    --row-edge: var(--edge);
    margin-top: 28px;
}

.floor header { padding: 0 var(--edge) 12px; }
.floor :deep(.floor-wrap) { border-block: 1px solid var(--line); }

@media (max-width: 700px) {
    .whose { flex: 1; width: auto; }
}
</style>
