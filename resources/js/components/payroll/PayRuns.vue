<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiState from '@/components/ui/UiState.vue';
import UiStepper from '@/components/ui/UiStepper.vue';
import { payMoney, periodText, STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';
import { shortDay } from '@/lib/employees';

/** Every payroll of a year with the periods that are due on top, and starting one. */
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const thisYear = Number(isoDateInZone(office.workspace.timezone).slice(0, 4));
const year = ref(thisYear);
const data = ref(null);
const failed = ref('');
const busy = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);
const manages = computed(() => office.can('payroll.manage'));

const quiet = () => load();
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load() {
    const wanted = year.value;
    try {
        const answer = (await api.get(`${base.value}/runs`, { params: { year: wanted } })).data;
        if (wanted !== year.value) return;
        data.value = answer;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}
function showYear(wanted) {
    // Next year can be started already, not the one after.
    if (wanted === year.value || wanted > thisYear + 1) return;
    year.value = wanted;
    data.value = null;
    load();
}

const open = (row) => { if (row.ref) router.push(`/w/${office.slug}/payroll/${row.ref}`); };
/** What each schedule is due for stands in the table as well: a payroll that has not been started. */
const rows = computed(() => [
    ...(manages.value && year.value === thisYear ? data.value.due.map((row) => ({ ...row, key: `due-${row.schedule_id}` })) : []),
    ...data.value.payrolls.map((row) => ({ ...row, key: row.ref })),
]);
const about = (row) => ({ regular: row.schedule, extra: 'Extra payment', settlement: 'Someone left' })[row.kind];

async function create(key, body) {
    busy.value = key;
    try {
        const { data: made } = await api.post(`${base.value}/runs`, body);
        open(made.payroll);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Payroll', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
    }
}

const otherOpen = ref(false);
const other = reactive({ kind: 'extra', name: '', pay_on: '', people: [], schedule_id: null, date: '', past: null });
const kinds = [{ value: 'past', label: 'Past period' }, { value: 'regular', label: 'By date' }, { value: 'extra', label: 'Extra payment' }];
const people = computed(() => office.members.map((member) => ({ value: member.id, label: member.name })));
/* What ended without a payroll. `people` is who had a salary by then. */
const pastPeriods = computed(() => (data.value?.due.find((row) => row.schedule_id === other.schedule_id)?.past || []).map((row) => ({ ...row, label: periodText(row, true) })));
const pastPeriod = computed(() => pastPeriods.value.find((row) => row.period_from === other.past));
watch(() => [other.schedule_id, otherOpen.value], () => (other.past = pastPeriods.value[0]?.period_from ?? null));
function openOther() {
    Object.assign(other, { kind: data.value.due.some((row) => row.past?.length) ? 'past' : 'extra', name: '', pay_on: isoDateInZone(office.workspace.timezone), people: [], schedule_id: data.value.due[0]?.schedule_id ?? null, date: isoDateInZone(office.workspace.timezone) });
    otherOpen.value = true;
}
const otherReady = computed(() => {
    if (other.kind === 'extra') return other.name.trim() && other.pay_on && other.people.length;

    return other.kind === 'past' ? pastPeriod.value : other.schedule_id && other.date;
});
const createOther = () => create('other', other.kind === 'extra'
    ? { kind: 'extra', name: other.name.trim(), pay_on: other.pay_on, people: other.people }
    : { kind: 'regular', schedule_id: other.schedule_id, date: other.kind === 'past' ? other.past : other.date });
</script>

<template>
    <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load()" /></template></UiNotice>
    <template v-else>
        <Teleport v-if="manages" to="#pay-do" defer><Button label="Start a payroll" icon="pi pi-plus" :disabled="!data" @click="openOther" /></Teleport>
        <UiBar>
            <UiStepper :label="String(year)" what="year" @step="(way) => showYear(year + way)" @now="showYear(thisYear)" />
            <span v-if="data" class="count-note">{{ data.payrolls.length === 1 ? '1 payroll' : `${data.payrolls.length} payrolls` }}</span>
        </UiBar>
        <UiNotice v-if="manages && data?.without_salary.length" class="without">No salary set, so not in any payroll: {{ data.without_salary.slice(0, 6).join(', ') }}<template v-if="data.without_salary.length > 6"> and {{ data.without_salary.length - 6 }} more</template>.</UiNotice>
        <Skeleton v-if="!data" height="16rem" />
        <div v-else class="table-wrap">
            <DataTable :value="rows" data-key="key" paginator :rows="25" :always-show-paginator="false" class="opens" :table-style="{ minWidth: '760px' }" :row-class="(row) => ({ 'is-due': !row.ref })" @row-click="open($event.data)">
                <Column header="Payroll">
                    <template #body="{ data: row }">
                        <RouterLink v-if="row.ref" class="two-lines name" :to="`/w/${office.slug}/payroll/${row.ref}`" @click.stop><strong>{{ row.name }}</strong><small>{{ about(row) }}</small></RouterLink>
                        <span v-else class="two-lines"><strong>{{ periodText(row, true) }}</strong><small>{{ row.schedule }}</small></span>
                    </template>
                </Column>
                <Column header="State">
                    <template #body="{ data: row }"><UiState v-if="row.ref" :tone="STATUS[row.status].tone">{{ STATUS[row.status].label }}</UiState><UiState v-else>Not started</UiState></template>
                </Column>
                <Column header="Payday"><template #body="{ data: row }">{{ row.pay_on ? shortDay(row.pay_on) : '' }}</template></Column>
                <Column header="People" field="people" class="num" header-class="num" />
                <Column header="Net pay" class="num" header-class="num">
                    <template #body="{ data: row }">
                        <template v-if="row.ref">{{ row.totals ? payMoney(row.totals.net, row.currency) : 'Needs a rate' }}</template>
                    </template>
                </Column>
                <Column header="Company cost" class="num" header-class="num">
                    <template #body="{ data: row }">
                        <template v-if="row.totals">{{ payMoney(row.totals.cost, row.currency) }}</template>
                        <Button v-else-if="!row.ref" label="Start" size="small" severity="secondary" :aria-label="`Start the payroll of ${row.schedule}, ${periodText(row, true)}`" :loading="busy === row.key" @click.stop="create(row.key, { kind: 'regular', schedule_id: row.schedule_id, date: row.period_from })" />
                    </template>
                </Column>
                <template #empty><UiEmpty icon="pi pi-wallet">No payrolls in {{ year }}.</UiEmpty></template>
            </DataTable>
        </div>
    </template>

    <Dialog v-model:visible="otherOpen" modal :style="{ width: '30rem' }" class="smack-dialog" header="Start a payroll">
        <form class="form-stack" @submit.prevent="createOther">
            <UiSegment v-model="other.kind" :options="kinds" aria-label="Kind of payroll" />
            <template v-if="other.kind === 'extra'">
                <p class="muted">For a bonus or something that was forgotten. Salaries and fixed items are not in it. Taxes look at this payment alone.</p>
                <div class="field"><label for="extra-name">Name</label><InputText id="extra-name" v-model="other.name" maxlength="120" placeholder="Year-end bonus" fluid /></div>
                <div class="field"><label for="extra-people">Who gets it</label><MultiSelect v-model="other.people" input-id="extra-people" :options="people" option-label="label" option-value="value" filter placeholder="Choose people" :max-selected-labels="3" fluid /></div>
                <div class="field"><label for="extra-day">Payday</label><DateField v-model="other.pay_on" input-id="extra-day" required /></div>
            </template>
            <template v-else>
                <div class="field"><label for="period-schedule">Schedule</label><Select v-model="other.schedule_id" input-id="period-schedule" :options="data?.due" option-label="schedule" option-value="schedule_id" fluid /></div>
                <template v-if="other.kind === 'past'">
                    <div v-if="pastPeriods.length" class="field"><label for="period-past">Period</label><Select v-model="other.past" input-id="period-past" :options="pastPeriods" option-label="label" option-value="period_from" fluid /></div>
                    <p v-else class="muted">Every period of the last year has a payroll.</p>
                    <p v-if="pastPeriod && !pastPeriod.people" class="danger-text">Nobody has a salary for this period. Under People, set one that starts on or before {{ shortDay(pastPeriod.period_from) }}.</p>
                    <p v-else-if="pastPeriod" class="muted">{{ pastPeriod.people }} {{ pastPeriod.people === 1 ? 'person has' : 'people have' }} a salary for this period. To only compare it with your own figures, keep it a draft: nobody gets a payslip. Loan installments and expenses in it wait until you cancel it.</p>
                </template>
                <div v-else class="field"><label for="period-date">Any day of the period</label><DateField v-model="other.date" input-id="period-date" required /></div>
            </template>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="otherOpen = false" />
                <Button type="submit" label="Start" :disabled="!otherReady" :loading="busy === 'other'" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.name {
    color: inherit;
    text-decoration: none;
}

.without.notice.notice { margin-top: 0; }
.table-wrap :deep(tr.is-due.is-due) { cursor: default; }
</style>
