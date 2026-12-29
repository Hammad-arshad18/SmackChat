<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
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
const todayLine = computed(() => {
    const { attendance, people: all } = data.value;
    const away = plural(all.away, 'is on leave', 'are on leave');
    if (!attendance) return `Today ${away}.`;

    return `${attendance.here} came in today, ${away}, and ${notIn.value} ${notIn.value === 1 ? 'is' : 'are'} not in.`;
});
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
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></section>
    <Skeleton v-else-if="!data" height="26rem" border-radius="22px" />
    <div v-else class="hr-board">
        <section class="hr-today" aria-labelledby="hr-today-title">
            <header>
                <div>
                    <h2 id="hr-today-title">{{ people(data.people.total) }}</h2>
                    <p>{{ todayLine }}</p>
                </div>
                <ul v-if="data.attendance" class="hr-key">
                    <li><i class="hr-mark here" />In</li>
                    <li><i class="hr-mark away" />On leave</li>
                    <li><i class="hr-mark" />Not in</li>
                    <li v-if="each > 1">One mark is {{ each }} people</li>
                </ul>
            </header>
            <ul class="hr-rooms">
                <li v-for="room in rooms" :key="room.name || ''">
                    <span class="hr-marks" aria-hidden="true"><i v-for="(mark, index) in room.marks" :key="index" class="hr-mark" :class="mark" /></span>
                    <strong>{{ room.name || 'No department yet' }}</strong>
                    <small>{{ room.here === null ? people(room.count) : `${room.here} of ${room.count} in` }}{{ room.away ? `, ${room.away} on leave` : '' }}</small>
                </li>
            </ul>
            <footer v-if="monthLine || typesLine"><span v-if="monthLine">{{ monthLine }}</span><span v-if="typesLine">{{ typesLine }}.</span></footer>
        </section>

        <section v-if="data.ahead" class="panel hr-ahead" aria-labelledby="hr-ahead-title">
            <h2 id="hr-ahead-title">The next 90 days</h2>
            <div v-if="lanes.length" class="hr-lanes">
                <div class="hr-lane hr-scale" aria-hidden="true"><span /><b>Passed</b><b v-for="week in weeks" :key="week.day">{{ week.month }}</b></div>
                <div v-for="lane in lanes" :key="lane.kind" class="hr-lane">
                    <strong><i :class="lane.icon" aria-hidden="true" />{{ lane.label }}</strong>
                    <button v-if="lane.overdue" type="button" class="late" :aria-label="`${lane.label}: ${lane.overdue} passed`" @click="router.push(lane.to)">{{ lane.overdue }}</button>
                    <span v-else />
                    <template v-for="(count, week) in lane.weeks" :key="week">
                        <button v-if="count" v-tooltip.top="`Week of ${shortDay(weeks[week].day)}`" type="button" :class="urgency(week)" :aria-label="cellLabel(lane, count, week)" @click="router.push(lane.to)">{{ count }}</button>
                        <span v-else />
                    </template>
                </div>
            </div>
            <div v-else class="empty-mini"><i class="pi pi-calendar" /><p>Nothing runs out. Dates come from employee details: visas, passports, IDs, contracts and probations.</p></div>
        </section>

        <section class="panel hr-todo" aria-labelledby="hr-todo-title">
            <h2 id="hr-todo-title">To do</h2>
            <ul v-if="todo.length">
                <li v-for="item in todo" :key="item.text">
                    <component :is="item.to ? 'RouterLink' : 'span'" :to="item.to || undefined" :class="item.tone"><b>{{ item.figure }}</b><span>{{ item.text }}</span><i v-if="item.to" class="pi pi-chevron-right" aria-hidden="true" /></component>
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-check-circle" /><p>Nothing waits for you.</p></div>
        </section>

        <section class="panel hr-year" :class="{ alone: !data.payroll && !data.gratuity }" aria-labelledby="hr-year-title">
            <header>
                <h2 id="hr-year-title">Headcount</h2>
                <p>{{ data.movement.joined }} joined and {{ data.movement.left }} left in 12 months. Turnover is {{ data.movement.turnover }}%.</p>
            </header>
            <div class="hr-line">
                <svg viewBox="0 0 120 40" preserveAspectRatio="none" aria-hidden="true"><path class="fill" :d="line.area" /><path class="edge" :d="line.path" /></svg>
                <ol>
                    <li v-for="row in data.movement.months" :key="row.month" v-tooltip.top="people(row.total)" tabindex="0">
                        <strong>{{ row.total }}</strong>
                        <small>{{ monthName(row.month) }}</small>
                        <span><em v-if="row.joined" class="plus">+{{ row.joined }}</em><em v-if="row.left" class="minus">−{{ row.left }}</em></span>
                        <span class="sr-only">{{ people(row.total) }}, {{ row.joined }} joined, {{ row.left }} left</span>
                    </li>
                </ol>
            </div>
        </section>

        <section v-if="data.payroll || data.gratuity" class="panel hr-cost" aria-labelledby="hr-cost-title">
            <h2 id="hr-cost-title">Cost</h2>
            <template v-if="data.payroll">
                <p class="hr-sum"><strong>{{ payMoney(data.payroll.cost, data.payroll.currency) }}</strong><span>Approved payroll in {{ data.payroll.year }}</span></p>
                <ol class="hr-cost-months">
                    <li v-for="row in data.payroll.months" :key="row.month" v-tooltip.top="payMoney(row.cost, data.payroll.currency)"><i :style="{ height: `${(row.cost / mostCost) * 100}%` }" /><span class="sr-only">{{ monthName(`${data.payroll.year}-${String(row.month).padStart(2, '0')}`) }}: {{ payMoney(row.cost, data.payroll.currency) }}</span></li>
                </ol>
            </template>
            <p v-for="row in data.gratuity || []" :key="row.currency" class="hr-sum"><strong>{{ payMoney(row.amount, row.currency) }}</strong><span>Gratuity, if everyone left today</span></p>
        </section>
    </div>
</template>
