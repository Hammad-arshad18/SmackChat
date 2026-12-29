<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { payMoney, STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';
import { shortDay } from '@/lib/employees';

/** Every payroll of a year, and starting a new one. */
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
function turnYear(by) {
    year.value += by;
    data.value = null;
    load();
}

const open = (row) => router.push(`/w/${office.slug}/payroll/${row.ref}`);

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
const pastPeriods = computed(() => (data.value?.due.find((row) => row.schedule_id === other.schedule_id)?.past || []).map((row) => ({ ...row, label: dates(row) })));
const pastPeriod = computed(() => pastPeriods.value.find((row) => row.period_from === other.past));
watch(() => [other.schedule_id, otherOpen.value], () => (other.past = pastPeriods.value[0]?.period_from ?? null));
function openOther(kind) {
    Object.assign(other, { kind, name: '', pay_on: isoDateInZone(office.workspace.timezone), people: [], schedule_id: data.value.due[0]?.schedule_id ?? null, date: isoDateInZone(office.workspace.timezone) });
    otherOpen.value = true;
}
const otherReady = computed(() => {
    if (other.kind === 'extra') return other.name.trim() && other.pay_on && other.people.length;

    return other.kind === 'past' ? pastPeriod.value : other.schedule_id && other.date;
});
const createOther = () => create('other', other.kind === 'extra'
    ? { kind: 'extra', name: other.name.trim(), pay_on: other.pay_on, people: other.people }
    : { kind: 'regular', schedule_id: other.schedule_id, date: other.kind === 'past' ? other.past : other.date });
const dates = (row) => (row.period_from === row.period_to ? shortDay(row.period_from) : `${shortDay(row.period_from)} to ${shortDay(row.period_to)}`);
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load()" /></section>
    <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />
    <template v-else>
        <section v-if="manages" class="panel pay-next">
            <header class="card-head">
                <div><p class="card-kicker">Next</p><h2>Start a payroll</h2></div>
                <div class="page-tools">
                    <Button label="Past period" icon="pi pi-history" size="small" severity="secondary" outlined aria-label="Start the payroll of a past period" @click="openOther('past')" />
                    <Button label="Other" size="small" severity="secondary" outlined aria-label="Start another kind of payroll" @click="openOther('extra')" />
                </div>
            </header>
            <ul class="leave-list">
                <li v-for="row in data.due" :key="row.schedule_id">
                    <div class="setting-copy"><strong>{{ row.schedule }}</strong><small>{{ dates(row) }}</small></div>
                    <Button label="Start" size="small" :aria-label="`Start the payroll of ${row.schedule}`" :loading="busy === `due-${row.schedule_id}`" @click="create(`due-${row.schedule_id}`, { kind: 'regular', schedule_id: row.schedule_id, date: row.period_from })" />
                </li>
            </ul>
            <p v-if="data.without_salary.length" class="fine">No salary set, so not in any payroll: {{ data.without_salary.slice(0, 6).join(', ') }}<template v-if="data.without_salary.length > 6"> and {{ data.without_salary.length - 6 }} more</template>.</p>
        </section>

        <section class="panel">
            <header class="card-head">
                <div><p class="card-kicker">{{ year }}</p><h2>Payrolls</h2></div>
                <div class="month-switcher">
                    <Button icon="pi pi-chevron-left" text rounded aria-label="Previous year" @click="turnYear(-1)" />
                    <span class="month-label">{{ year }}</span>
                    <Button icon="pi pi-chevron-right" text rounded aria-label="Next year" :disabled="year > thisYear" @click="turnYear(1)" />
                </div>
            </header>
            <DataTable :value="data.payrolls" data-key="ref" paginator :rows="15" :always-show-paginator="false" scrollable row-hover class="attendance-table pay-table" @row-click="open($event.data)">
                <Column header="Payroll">
                    <template #body="{ data: row }">
                        <RouterLink class="pay-link" :to="`/w/${office.slug}/payroll/${row.ref}`" @click.stop><strong>{{ row.name }}</strong><small>{{ row.kind === 'regular' ? row.schedule : row.kind === 'extra' ? 'Extra payment' : 'Someone left' }}</small></RouterLink>
                    </template>
                </Column>
                <Column header="Payday"><template #body="{ data: row }">{{ shortDay(row.pay_on) }}</template></Column>
                <Column header="People" field="people" />
                <Column header="Net pay" class="num"><template #body="{ data: row }">{{ row.totals ? payMoney(row.totals.net, row.currency) : 'Needs a rate' }}</template></Column>
                <Column header="Company cost" class="num"><template #body="{ data: row }">{{ row.totals ? payMoney(row.totals.cost, row.currency) : '—' }}</template></Column>
                <Column header="Status"><template #body="{ data: row }"><Tag :value="STATUS[row.status].label" :severity="STATUS[row.status].severity" /></template></Column>
                <template #empty><div class="table-empty"><i class="pi pi-wallet" /><p>No payrolls in {{ year }}.</p></div></template>
            </DataTable>
        </section>
    </template>

    <Dialog v-model:visible="otherOpen" modal :style="{ width: '30rem' }" class="smack-dialog" header="Start a payroll">
        <form class="form-stack" @submit.prevent="createOther">
            <SelectButton v-model="other.kind" :options="kinds" option-label="label" option-value="value" :allow-empty="false" aria-label="Kind of payroll" />
            <template v-if="other.kind === 'extra'">
                <p class="fine">For a bonus or something that was forgotten. Salaries and fixed items are not in it. Taxes look at this payment alone.</p>
                <div class="field"><label for="extra-name">Name</label><InputText id="extra-name" v-model="other.name" maxlength="120" placeholder="Year-end bonus" fluid /></div>
                <div class="field"><label for="extra-people">Who gets it</label><MultiSelect v-model="other.people" input-id="extra-people" :options="people" option-label="label" option-value="value" filter placeholder="Choose people" :max-selected-labels="3" fluid /></div>
                <div class="field"><label for="extra-day">Payday</label><DateField v-model="other.pay_on" input-id="extra-day" required /></div>
            </template>
            <template v-else>
                <div class="field"><label for="period-schedule">Schedule</label><Select v-model="other.schedule_id" input-id="period-schedule" :options="data?.due" option-label="schedule" option-value="schedule_id" fluid /></div>
                <template v-if="other.kind === 'past'">
                    <div v-if="pastPeriods.length" class="field"><label for="period-past">Period</label><Select v-model="other.past" input-id="period-past" :options="pastPeriods" option-label="label" option-value="period_from" fluid /></div>
                    <p v-else class="fine">Every period of the last year has a payroll.</p>
                    <p v-if="pastPeriod && !pastPeriod.people" class="fine pay-warning">Nobody has a salary for this period. Under People, set one that starts on or before {{ shortDay(pastPeriod.period_from) }}.</p>
                    <p v-else-if="pastPeriod" class="fine">{{ pastPeriod.people }} {{ pastPeriod.people === 1 ? 'person has' : 'people have' }} a salary for this period. To only compare it with your own figures, keep it a draft: nobody gets a payslip. Loan installments and expenses in it wait until you cancel it.</p>
                </template>
                <div v-else class="field"><label for="period-date">Any day of the period</label><DateField v-model="other.date" input-id="period-date" required /></div>
            </template>
            <div class="dialog-actions">
                <Button label="Cancel" text severity="secondary" type="button" @click="otherOpen = false" />
                <Button type="submit" label="Start" :disabled="!otherReady" :loading="busy === 'other'" />
            </div>
        </form>
    </Dialog>
</template>
