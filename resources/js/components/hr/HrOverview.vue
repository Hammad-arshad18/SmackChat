<script setup>
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import HrWait from '@/components/hr/HrWait.vue';
import { EMPLOYMENT_TYPES, labelOf, shortDay } from '@/lib/employees';
import { AHEAD, marksOf, monthName, stepsOf } from '@/lib/hr';
import { payMoney } from '@/lib/payroll';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { minutesLabel } from '@/time';

/** The company today, what runs out in the next three months, and what to do about it. A part the viewer may not see is null in the answer, and is left out. */
const office = useOfficeStore();
const router = useRouter();
const data = ref(null);
const failed = ref('');

useRefresh(['smack-hr', 'smack-payroll', 'smack-leave', 'smack-attendance'], load);
async function load() {
    try {
        data.value = (await api.get(`/workspaces/${office.slug}/hr/overview`)).data;
        failed.value = '';

        return true;
    } catch (error) {
        if (!data.value) failed.value = errorText(error);

        return false;
    }
}

const tab = (value) => `/w/${office.slug}/hr?tab=${value}`;
const has = (value) => office.hrTabs.some((item) => item.value === value);
const people = (count) => (count === 1 ? '1 person' : `${count} people`);
const plural = (count, one, more) => (count === 1 ? `1 ${one}` : `${count} ${more}`);

/* ---- today ---- */
const notIn = computed(() => data.value.people.departments.reduce((sum, row) => sum + Math.max(0, row.count - (row.here || 0) - row.away), 0));
/** In a large company one mark stands for more than one person. */
const each = computed(() => Math.max(1, Math.ceil(data.value.people.total / 240)));
const rooms = computed(() => data.value.people.departments.map((row) => ({ ...row, marks: marksOf(row, each.value) })));
const typesLine = computed(() => data.value.people.types.filter((row) => row.name).map((row) => `${row.count} ${labelOf(EMPLOYMENT_TYPES, row.name).toLowerCase()}`).join(', '));
const monthLine = computed(() => {
    const month = data.value.attendance;

    return month && `This month: ${plural(month.absent_days, 'day absent', 'days absent')}, ${plural(month.late, 'late arrival', 'late arrivals')}, ${minutesLabel(month.overtime_minutes)} overtime.`;
});

/* ---- the next three months ---- */
/** The last days of a month have no room for its name beside the next one. */
const starts = (all, index) => index === 0 || all[index].slice(0, 7) !== all[index - 1].slice(0, 7);
const weeks = computed(() => (data.value.ahead?.weeks || []).map((day, index, all) => ({ day, month: starts(all, index) && !(index === 0 && starts(all, 1)) ? monthName(day) : '' })));
const lanes = computed(() => (data.value.ahead?.rows || []).map((row) => ({ ...row, ...AHEAD[row.kind], to: tab(row.kind === 'leaving' ? 'leaving' : 'expiries') })));
/** How soon someone has to act: a month is little time to renew a visa. */
const urgency = (week) => (week < 4 ? 'soon' : 'later');
const cellLabel = (lane, count, week) => `${lane.label}: ${count}, week of ${shortDay(weeks.value[week].day)}`;

/* ---- to do ---- */
const todo = computed(() => {
    const { expiries, leaving, letters, people: all } = data.value;
    const unknown = all.departments.find((row) => !row.name)?.count || 0;

    return [
        expiries?.expired && { tone: 'late', figure: expiries.expired, text: expiries.expired === 1 ? 'date has passed' : 'dates have passed', to: has('expiries') && tab('expiries') },
        expiries?.d30 && { tone: 'soon', figure: expiries.d30, text: expiries.d30 === 1 ? 'runs out within 30 days' : 'run out within 30 days', to: has('expiries') && tab('expiries') },
        letters && { figure: letters, text: letters === 1 ? 'letter to write' : 'letters to write', to: `/w/${office.slug}/approvals` },
        leaving && { figure: leaving, text: leaving === 1 ? 'person is leaving' : 'people are leaving', to: has('leaving') && tab('leaving') },
        unknown && office.can('employees.edit') && { figure: unknown, text: unknown === 1 ? 'person has no department' : 'people have no department', to: `/w/${office.slug}/members?view=table` },
    ].filter(Boolean);
});

/* ---- the last year ---- */
const line = computed(() => stepsOf(data.value.movement.months.map((row) => row.total)));
const mostCost = computed(() => Math.max(1, ...(data.value.payroll?.months || []).map((row) => row.cost)));
</script>

<template>
    <HrWait v-if="!data" :failed="failed" @again="load" />
    <template v-else>
        <UiStats>
            <UiStat label="People" :value="data.people.total" :note="typesLine" />
            <UiStat v-if="data.attendance" label="In today" :value="data.attendance.here" :note="`${notIn} not in`" />
            <UiStat label="On leave today" :value="data.people.away" />
            <UiStat label="Joined in 12 months" :value="data.movement.joined" />
            <UiStat label="Left in 12 months" :value="data.movement.left" :note="`Turnover ${data.movement.turnover}%`" />
        </UiStats>

        <div class="board">
            <div class="column">
                <UiPanel title="Today by department" flush>
                    <template v-if="data.attendance" #actions>
                        <ul class="key">
                            <li><i class="person here" />In</li>
                            <li><i class="person away" />On leave</li>
                            <li><i class="person" />Not in</li>
                            <li v-if="each > 1">One mark is {{ each }} people</li>
                        </ul>
                    </template>
                    <ul class="rooms">
                        <li v-for="room in rooms" :key="room.name || ''">
                            <strong>{{ room.name || 'No department yet' }}</strong>
                            <span class="marks" aria-hidden="true"><i v-for="(mark, index) in room.marks" :key="index" class="person" :class="mark" /></span>
                            <span class="muted">{{ room.here === null ? people(room.count) : `${room.here} of ${room.count} in` }}{{ room.away ? `, ${room.away} on leave` : '' }}</span>
                        </li>
                    </ul>
                    <p v-if="monthLine" class="foot">{{ monthLine }}</p>
                </UiPanel>

                <UiPanel v-if="data.ahead" title="The next 13 weeks">
                    <div v-if="lanes.length" class="lanes">
                        <div class="lane scale" aria-hidden="true"><span /><b>Passed</b><b v-for="week in weeks" :key="week.day">{{ week.month }}</b></div>
                        <div v-for="lane in lanes" :key="lane.kind" class="lane">
                            <strong>{{ lane.label }}</strong>
                            <button v-if="lane.overdue" type="button" class="late" :aria-label="`${lane.label}: ${lane.overdue} passed`" @click="router.push(lane.to)">{{ lane.overdue }}</button>
                            <span v-else />
                            <template v-for="(count, week) in lane.weeks" :key="week">
                                <button v-if="count" v-tooltip.top="`Week of ${shortDay(weeks[week].day)}`" type="button" :class="urgency(week)" :aria-label="cellLabel(lane, count, week)" @click="router.push(lane.to)">{{ count }}</button>
                                <span v-else />
                            </template>
                        </div>
                    </div>
                    <UiEmpty v-else icon="pi pi-calendar">Nothing runs out. Dates come from employee details: visas, passports, IDs, contracts and probations.</UiEmpty>
                </UiPanel>

                <UiPanel title="Headcount">
                    <div class="year">
                        <svg viewBox="0 0 120 40" preserveAspectRatio="none" aria-hidden="true"><path class="fill" :d="line.area" /><path class="edge" :d="line.path" /></svg>
                        <ol>
                            <li v-for="row in data.movement.months" :key="row.month" v-tooltip.top="people(row.total)" tabindex="0">
                                <strong>{{ row.total }}</strong>
                                <small>{{ monthName(row.month) }}</small>
                                <span class="moved" aria-hidden="true"><em v-if="row.joined" class="plus">+{{ row.joined }}</em><em v-if="row.left" class="minus">−{{ row.left }}</em></span>
                                <span class="sr-only">{{ people(row.total) }}, {{ row.joined }} joined, {{ row.left }} left</span>
                            </li>
                        </ol>
                    </div>
                </UiPanel>
            </div>

            <div class="column">
                <UiPanel title="To do" flush>
                    <div v-if="todo.length" class="rows">
                        <component :is="item.to ? 'RouterLink' : 'div'" v-for="item in todo" :key="item.text" :to="item.to || undefined" class="todo" :class="[item.tone, { 'row-link': item.to }]"><b>{{ item.figure }}</b><span>{{ item.text }}</span><i v-if="item.to" class="pi pi-chevron-right" aria-hidden="true" /></component>
                    </div>
                    <UiEmpty v-else icon="pi pi-check-circle">Nothing waits for you.</UiEmpty>
                </UiPanel>

                <UiPanel v-if="data.payroll || data.gratuity" title="Cost">
                    <div class="cost">
                        <template v-if="data.payroll">
                            <p><span class="muted">Approved payroll in {{ data.payroll.year }}</span><strong>{{ payMoney(data.payroll.cost, data.payroll.currency) }}</strong></p>
                            <ol class="months">
                                <li v-for="row in data.payroll.months" :key="row.month" v-tooltip.top="payMoney(row.cost, data.payroll.currency)"><i :style="{ height: `${(row.cost / mostCost) * 100}%` }" /><span class="sr-only">{{ monthName(`${data.payroll.year}-${String(row.month).padStart(2, '0')}`) }}: {{ payMoney(row.cost, data.payroll.currency) }}</span></li>
                            </ol>
                        </template>
                        <p v-for="row in data.gratuity || []" :key="row.currency"><span class="muted">Gratuity, if everyone left today</span><strong>{{ payMoney(row.amount, row.currency) }}</strong></p>
                    </div>
                </UiPanel>
            </div>
        </div>
    </template>
</template>

<style scoped>
.board {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 316px;
    align-items: start;
    gap: 20px;
    padding: 20px var(--edge) 0;
}

.column {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
}

:is(ul, ol) {
    margin: 0;
    padding: 0;
    list-style: none;
}

.key {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 14px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.key li {
    display: flex;
    align-items: center;
    gap: 6px;
}

/* In is full, on leave is half, not in is empty, so the colour is not the only sign. */
.person {
    flex: none;
    width: 10px;
    height: 10px;
    border: 1.5px solid var(--off);
    border-radius: 50%;
}

.person.here {
    border-color: var(--bar);
    background: var(--bar);
}

.person.away {
    border-color: var(--leave);
    background: linear-gradient(90deg, var(--leave) 50%, transparent 50%);
}

.person.known {
    border-color: var(--bar-soft);
    background: var(--bar-soft);
}

.rooms li {
    display: grid;
    grid-template-columns: minmax(110px, 180px) minmax(0, 1fr) auto;
    align-items: center;
    gap: 6px 16px;
    min-height: 40px;
    padding: 8px 16px;
}

.rooms li + li { border-top: 1px solid var(--line-soft); }

.rooms strong {
    font-weight: 500;
    overflow-wrap: anywhere;
}

.marks {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}

.foot {
    padding: 10px 16px;
    border-top: 1px solid var(--line);
    background: var(--surface-2);
    color: var(--muted);
}

/* ---- What runs out: a row for each kind of date, a column for each week. */

.lane {
    display: grid;
    grid-template-columns: minmax(6.4rem, 1.6fr) 3.4rem repeat(13, minmax(0, 1fr));
    align-items: center;
    min-height: 38px;
    border-top: 1px solid var(--line-soft);
}

.lane:last-child { margin-bottom: -6px; }
.lane > * { min-width: 0; }
.lane strong { font-weight: 500; }

.scale {
    min-height: 26px;
    margin-top: -6px;
    border-top: 0;
    color: var(--muted);
    font-size: var(--type-sm);
}

.scale b {
    font-weight: 400;
    text-align: center;
    white-space: nowrap;
}

.lane button {
    justify-self: center;
    width: min(26px, calc(100% - 2px));
    height: 24px;
    padding: 0;
    border: 1px solid;
    border-radius: var(--radius-sm);
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    transition: border-color var(--motion-fast) ease;
}

.lane .late {
    border-color: var(--danger-line);
    background: var(--danger-soft);
    color: var(--danger-ink);
}

.lane .soon {
    border-color: var(--warn-line);
    background: var(--warn-soft);
    color: var(--warn-ink);
}

.lane .later {
    border-color: var(--line-strong);
    background: var(--surface-3);
    color: var(--ink);
}

.lane button:hover { border-color: currentColor; }

/* ---- */

.todo {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 16px;
}

.todo b {
    min-width: 26px;
    font-size: var(--type-md);
    font-weight: 600;
}

.todo span { flex: 1; min-width: 0; }
.todo.late b { color: var(--danger-ink); }
.todo.soon b { color: var(--warn-ink); }
.todo i { color: var(--faint); font-size: 14px; }

.year svg {
    display: block;
    width: 100%;
    height: 72px;
}

.year .fill { fill: var(--primary-soft); }

.year .edge {
    fill: none;
    stroke: var(--bar);
    stroke-width: 1.5;
    vector-effect: non-scaling-stroke;
}

.year ol {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    border-top: 1px solid var(--line-strong);
}

.year li {
    position: relative;
    display: grid;
    justify-items: center;
    align-content: start;
    min-height: 52px;
    padding-top: 6px;
}

.year strong { font-weight: 600; }
.year small { color: var(--muted); font-size: var(--type-sm); }

.moved {
    display: flex;
    gap: 4px;
    font-size: var(--type-sm);
}

.moved em { font-style: normal; font-weight: 600; }
.plus { color: var(--primary); }
.minus { color: var(--danger-ink); }

.cost {
    display: grid;
    gap: 14px;
}

.cost p { display: grid; }

.cost strong {
    font-size: var(--type-2xl);
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.months {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 3px;
    height: 48px;
    border-bottom: 1px solid var(--line-strong);
}

.months li {
    position: relative;
    display: flex;
    align-items: flex-end;
}

.months i {
    width: 100%;
    border-radius: 2px 2px 0 0;
    background: var(--bar);
}

@media (max-width: 1240px) {
    .board { grid-template-columns: minmax(0, 1fr); }
    /* What to do comes before the year. */
    .board > :last-child { order: -1; }
}

@media (min-width: 701px) and (max-width: 1240px) {
    .board > :last-child {
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        align-items: start;
    }
}

@media (max-width: 700px) {
    .rooms li { grid-template-columns: minmax(0, 1fr) auto; }
    .rooms .marks { grid-row: 2; grid-column: 1 / -1; }

    /* The name stands above its weeks: beside them there is no room for thirteen. */
    .lane {
        grid-template-columns: 2.9rem repeat(13, minmax(0, 1fr));
        padding: 7px 0;
    }

    .lane strong { grid-column: 1 / -1; padding-bottom: 4px; }
    .scale > span { display: none; }
    .lane button { font-size: var(--type-sm); }
    .year :is(strong, small) { font-size: var(--type-xs); }
}
</style>
