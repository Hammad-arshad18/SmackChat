<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import AgreeDialog from '@/components/payroll/AgreeDialog.vue';
import EntryDialog from '@/components/payroll/EntryDialog.vue';
import SlipPeek from '@/components/payroll/SlipPeek.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import UiState from '@/components/ui/UiState.vue';
import UiSteps from '@/components/ui/UiSteps.vue';
import { downloadFile } from '@/download';
import { shortDay } from '@/lib/employees';
import { changeText, isWhole, payFigure, payMoney, periodText, problemShort, slipColumns } from '@/lib/payroll';
import { openBeside, usePageName } from '@/page';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';

/** One payroll, from a draft to paid, with the payslip of one person beside it. */
const office = useOfficeStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();

const payroll = ref(null);
const failed = ref('');
const busy = ref('');
const runs = computed(() => `/workspaces/${office.slug}/payroll/runs`);
const base = computed(() => `${runs.value}/${route.params.payroll}`);
const manages = computed(() => office.can('payroll.manage'));
const approves = computed(() => office.can('payroll.approve'));
const draft = computed(() => payroll.value.status === 'draft');
const canEdit = computed(() => manages.value && draft.value);
const final = computed(() => ['approved', 'paid'].includes(payroll.value.status));

const quiet = () => { if (!busy.value) load(); };
onMounted(async () => {
    window.addEventListener('smack-payroll', quiet);
    await load();
    findBefore();
    // Attendance, leave or a salary may have changed since it was last worked out.
    if (payroll.value && canEdit.value) {
        await act('recalculate', () => api.put(base.value, {}));
        findCorrections();
    }
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load() {
    try {
        take((await api.get(base.value)).data.payroll);
        failed.value = '';
    } catch (error) {
        if (!payroll.value) failed.value = errorText(error);
    }
}
function take(next) {
    payroll.value = next;
    if (busy.value !== 'rates') rates.value = Object.fromEntries(next.currencies.map((code) => [code, next.rates[code] ?? null]));
}

async function act(key, action, done = '') {
    busy.value = key;
    try {
        const { data } = await action();
        busy.value = '';
        take(data.payroll);
        if (done) toast.add({ severity: 'success', summary: payroll.value.name, detail: done, life: 2800 });

        return true;
    } catch (error) {
        busy.value = '';
        toast.add({ severity: 'error', summary: payroll.value?.name || 'Payroll', detail: errorText(error), life: 6000 });
        // Refused because something changed: show what it is now.
        await load();

        return false;
    }
}
const step = (name, body = {}) => api.post(`${base.value}/${name}`, { version: payroll.value.version, ...body });

/* ---- the whole payroll ---- */

const settlement = computed(() => payroll.value.kind === 'settlement');
const dates = computed(() => periodText(payroll.value));
usePageName(() => (payroll.value ? {
    title: settlement.value ? payroll.value.slips[0]?.user.name || payroll.value.name : payroll.value.name,
    parent: 'Payroll',
    to: { path: `/w/${office.slug}/payroll`, query: { tab: 'runs' } },
    note: settlement.value ? 'Final settlement' : payroll.value.schedule ? '' : 'Extra payment',
} : null));

const STEPS = ['draft', 'submitted', 'approved', 'paid'];
const stopped = computed(() => payroll.value.status === 'cancelled');
const inIt = computed(() => payroll.value.slips.filter((slip) => slip.status !== 'left_out'));
const blocking = computed(() => inIt.value.filter((slip) => slip.problems.some((problem) => problem.blocks)));
const flagged = computed(() => inIt.value.filter((slip) => slip.problems.length));
const changed = computed(() => inIt.value.filter((slip) => slip.changes.length));
const unpaid = computed(() => inIt.value.filter((slip) => !slip.paid_on));
const people = computed(() => `${inIt.value.length} ${inIt.value.length === 1 ? 'person' : 'people'}`);
const history = computed(() => [
    payroll.value.created_by ? `Started by ${payroll.value.created_by}` : '',
    payroll.value.submitted_by ? `submitted by ${payroll.value.submitted_by}` : '',
    payroll.value.approved_by ? `approved by ${payroll.value.approved_by}` : '',
].filter(Boolean).join(', '));

/* ---- the figures. The server adds them up; the columns only put the lines of a payslip side by side. ---- */

const table = computed(() => payroll.value.slips.map((slip) => ({ ...slip, ...slipColumns(slip), name: slip.user.name, since: sinceBefore(slip) })));
const counted = computed(() => table.value.filter((row) => row.status !== 'left_out'));
const whole = computed(() => isWhole([...table.value.flatMap((row) => [row.basic, row.additions, row.deductions, row.net]), ...Object.values(payroll.value.totals || {})], payroll.value.currency));
const figure = (amount) => payFigure(amount, payroll.value.currency, whole.value);
/** In a table of another currency each amount says its own. */
const cell = (row, key) => (row.currency === payroll.value.currency ? figure(row[key]) : payMoney(row[key], row.currency));
const signed = (amount, text) => (amount > 0 ? `+${text}` : text);
/** A column of several currencies has no sum of its own. */
const oneCurrency = computed(() => counted.value.every((row) => row.currency === payroll.value.currency));
const sum = (key) => counted.value.reduce((total, row) => total + row[key], 0);
const total = (key) => (payroll.value.totals ? payMoney(payroll.value.totals[key], payroll.value.currency) : 'Needs a rate');
const stats = computed(() => {
    const totals = payroll.value.totals;
    const show = (key) => (totals ? figure(totals[key]) : 'Needs a rate');
    const net = { label: 'Net pay', value: show('net'), note: `${payroll.value.currency}, to ${people.value}` };
    const cost = { label: 'Company cost', value: show('cost'), note: '' };
    if (!totals || !oneCurrency.value) {
        return [net, { label: 'Gross pay', value: show('gross'), note: dates.value }, { label: 'Deductions', value: show('deductions') }, cost];
    }

    return [
        net,
        { label: 'Basic pay', value: figure(sum('basic')), note: dates.value },
        { label: 'Additions', value: figure(sum('additions')), note: payroll.value.kind === 'regular' ? 'Overtime, allowances' : '' },
        { label: 'Deductions', value: figure(sum('deductions')), note: payroll.value.kind === 'regular' ? 'Unpaid days, loans' : '' },
        { ...cost, note: `Gross pay ${show('gross')}` },
    ];
});

/* ---- the payroll before it, for how much moved ---- */

const before = ref(null);
async function findBefore() {
    if (payroll.value?.kind !== 'regular') return;
    const { period_to: to, schedule } = payroll.value;
    const year = Number(payroll.value.pay_on.slice(0, 4));
    try {
        for (const wanted of [year, year - 1]) {
            const { data } = await api.get(runs.value, { params: { year: wanted } });
            const last = data.payrolls.filter((row) => row.kind === 'regular' && row.schedule === schedule && ['approved', 'paid'].includes(row.status) && row.period_to < to)
                .sort((a, b) => b.period_to.localeCompare(a.period_to))[0];
            if (last) {
                before.value = (await api.get(`${runs.value}/${last.ref}`)).data.payroll;

                return;
            }
        }
    } catch {
        // The column is left out.
    }
}
const beforeName = computed(() => {
    const year = before.value?.period_to.slice(0, 4);

    return year === payroll.value.period_to.slice(0, 4) ? before.value.name.replace(` ${year}`, '') : before.value?.name;
});
function sinceBefore(slip) {
    const old = before.value?.slips.find((row) => row.user.id && row.user.id === slip.user.id && row.status !== 'left_out');
    if (old) return old.currency === slip.currency ? slip.totals.net - old.totals.net : null;

    return slip.changes.some((change) => change.code === 'new') ? 'New' : null;
}
const totalSince = computed(() => (payroll.value.totals && before.value?.totals && before.value.currency === payroll.value.currency ? payroll.value.totals.net - before.value.totals.net : null));

/* ---- what is set for all of it ---- */

const rates = ref({});
const saveRates = () => act('rates', () => api.put(base.value, { rates: Object.fromEntries(Object.entries(rates.value).filter(([, rate]) => rate > 0)) }), 'Exchange rates saved.');
const payOn = computed({ get: () => payroll.value.pay_on, set: (value) => { if (value && value !== payroll.value.pay_on) act('pay_on', () => api.put(base.value, { pay_on: value })); } });

/* ---- what to check ---- */

const MOST_CHECKS = 3;
const checks = computed(() => flagged.value.flatMap((slip) => slip.problems.map((problem) => ({ key: `${slip.id}-${problem.code}`, slip, blocks: problem.blocks, says: `${slip.user.name}: ${problemShort(problem)}` })))
    .sort((a, b) => Number(b.blocks) - Number(a.blocks)));
const checksFor = computed(() => (canEdit.value ? ' before you submit' : payroll.value.can.approve ? ' before you approve' : ''));

const view = ref('all');
const views = computed(() => [
    { value: 'all', label: 'Everyone', count: payroll.value.slips.length },
    ...(flagged.value.length ? [{ value: 'problems', label: 'To check', count: flagged.value.length }] : []),
    ...(changed.value.length ? [{ value: 'changes', label: 'Changed', count: changed.value.length }] : []),
]);
/** The last one to check may be solved while they are shown. */
const shownView = computed(() => (views.value.some((item) => item.value === view.value) ? view.value : 'all'));
const search = ref('');
const rows = computed(() => {
    const list = { problems: counted.value.filter((row) => row.problems.length), changes: counted.value.filter((row) => row.changes.length) }[shownView.value] || table.value;
    const needle = search.value.trim().toLowerCase();

    return needle ? list.filter((row) => row.name.toLowerCase().includes(needle)) : list;
});
/** The sums are of everyone, so they stand only under everyone. */
const everyone = computed(() => rows.value.length === payroll.value.slips.length);
const noteOf = (row) => ({ problems: () => row.problems.map(problemShort).join(', ').replace(/^./, (letter) => letter.toUpperCase()), changes: () => row.changes.map((change) => changeText(change, row.currency)).join('. ') }[shownView.value]?.());

/* ---- one person, whose payslip stands in the address ---- */

const slip = computed(() => payroll.value?.slips.find((row) => row.ref === route.query.slip) || null);
const open = (row) => openBeside(router, route, 'slip', row?.ref);
function openPdf(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `/workspaces/${office.slug}/payroll/payslips/${row.ref}/pdf`, name: `Payslip ${payroll.value.name} ${row.user.name}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });
}
const openSalary = (row) => router.push({ path: `/w/${office.slug}/payroll`, query: { tab: 'people', person: row.user.ref } });

const entryOpen = ref(false);
const entryFor = ref(null);
function openEntry(person = null) {
    entryFor.value = person;
    entryOpen.value = true;
}
async function saveEntry(body) {
    if (await act('entry', () => api.post(`${base.value}/entries`, body), 'Added.')) entryOpen.value = false;
}

const agreeing = ref(null);
async function saveAgree({ key, body, done }) {
    if (await act(key, () => api.post(`${base.value}/slips/${slip.value.id}/agree`, { version: payroll.value.version, ...body }), done)) agreeing.value = null;
}
/** What was added by hand goes away altogether, a deduction with the same approval. By the unit it is a part of a line. */
function removeEntry(row) {
    if (row.kind !== 'deduction') {
        act(`entry-${row.id}`, () => api.delete(`${base.value}/entries/${row.id}`), 'Removed.');

        return;
    }
    const line = slip.value.lines.find((item) => item.key === `entry-${row.id}`)
        || { key: `entry-${row.id}`, kind: 'deduction', label: row.label, amount: row.taken, how: row.quantity ? `${row.quantity} units` : null };
    agreeing.value = { line, remove: true };
}
const withdraw = (row) => act(`withdraw-${row.id}`, () => api.post(`${base.value}/deductions/${row.id}/withdraw`), 'Taken back.');

/* ---- differences in the payroll before ---- */

const corrections = ref([]);
async function findCorrections() {
    if (payroll.value?.kind !== 'regular') return;
    try {
        corrections.value = (await api.get(`${base.value}/corrections`)).data.corrections;
    } catch {
        corrections.value = [];
    }
}
async function addCorrection(row) {
    const body = { people: [row.user_id], kind: row.amount > 0 ? 'earning' : 'deduction', label: row.label, amount: Math.abs(row.amount), corrects: row.payslip_id };
    if (await act(`correct-${row.payslip_id}`, () => api.post(`${base.value}/entries`, body), 'Added.')) findCorrections();
}
const nameOf = (id) => payroll.value.slips.find((row) => row.user.id === id)?.user.name;

/* ---- leaving ---- */

const options = reactive({ unused_days: 0, service_from: '' });
const optionsOpen = ref(false);
function openOptions() {
    Object.assign(options, { unused_days: payroll.value.options.unused_days, service_from: payroll.value.options.service_from || '' });
    optionsOpen.value = true;
}
async function saveOptions() {
    if (await act('options', () => api.put(base.value, options), 'Saved.')) optionsOpen.value = false;
}

/* ---- approval ---- */

function submit() {
    confirm.require({
        header: 'Submit for approval?',
        message: `${people.value}, ${total('net')} net. The figures and bank details stay as they are now.`,
        rejectProps: { label: 'Not yet', severity: 'secondary' },
        acceptProps: { label: 'Submit' },
        accept: () => act('submit', () => step('submit'), 'Submitted for approval.'),
    });
}
function approve() {
    confirm.require({
        header: 'Approve this payroll?',
        message: `${people.value}, ${total('net')} net.${changed.value.length ? ` ${changed.value.length} ${changed.value.length === 1 ? 'is' : 'are'} not like last time.` : ''}`,
        rejectProps: { label: 'Not yet', severity: 'secondary' },
        acceptProps: { label: 'Approve' },
        accept: async () => { if (await act('approve', () => step('approve'), 'Approved.')) office.refreshMembers(); },
    });
}
const backOpen = ref(false);
const backNote = ref('');
async function sendBack() {
    if (await act('back', () => step('send-back', { note: backNote.value.trim() || null }), 'Sent back.')) {
        backOpen.value = false;
        backNote.value = '';
        office.refreshMembers();
    }
}
function ask(key, header, message, label, done) {
    confirm.require({
        header, message,
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label, severity: 'danger' },
        accept: () => act(key, () => step(key), done),
    });
}
const reopen = () => ask('reopen', 'Open it again?', 'It becomes a draft and has to be approved again. Payslips people can already see are hidden.', 'Open again', 'It is a draft again.');
const cancel = () => ask('cancel', 'Cancel this payroll?', 'Nobody is paid from it. Loan installments and expenses in it go to the next one.', 'Cancel payroll', 'Cancelled.');

/** What is seldom done: both only while nobody was paid. */
const moreMenu = ref(null);
const moreItems = computed(() => (unpaid.value.length !== inIt.value.length ? [] : [
    ...(payroll.value.status === 'approved' && approves.value ? [{ label: 'Open again as a draft', icon: 'pi pi-undo', command: reopen }] : []),
    ...(!['paid', 'cancelled'].includes(payroll.value.status) && (final.value ? approves.value : manages.value) ? [{ label: 'Cancel payroll', icon: 'pi pi-ban', class: 'menu-danger', command: cancel }] : []),
]));

/* ---- paying ---- */

const payOpen = ref(false);
const payment = reactive({ paid_on: '', reference: '', slip: null });
function openPay(row = null) {
    Object.assign(payment, { paid_on: isoDateInZone(office.workspace.timezone), reference: '', slip: row });
    payOpen.value = true;
}
async function savePay() {
    const body = { paid_on: payment.paid_on, reference: payment.reference.trim() || null, ...(payment.slip ? { slips: [payment.slip.id] } : {}) };
    if (await act('pay', () => step('pay', body), 'Marked as paid.')) payOpen.value = false;
}

const exportMenu = ref(null);
const exporting = ref(false);
const exportItems = computed(() => [
    ...(final.value ? [
        { label: 'Payment list, Excel', icon: 'pi pi-list', command: () => save('payments', 'xlsx') },
        { label: 'Payment list, CSV', icon: 'pi pi-file', command: () => save('payments', 'csv') },
    ] : []),
    { label: 'Full payroll, Excel', icon: 'pi pi-table', command: () => save('export', 'xlsx') },
]);
async function save(kind, format) {
    exporting.value = true;
    try {
        await downloadFile(`${base.value}/${kind}`, `${kind === 'export' ? 'payroll' : 'payments'}-${payroll.value.pay_on}.${format}`, kind === 'payments' ? { format } : {});
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Export', detail: error.message, life: 5000 });
    } finally {
        exporting.value = false;
    }
}
</script>

<template>
    <UiSplit>
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load" /></template></UiNotice>
        <div v-else-if="!payroll" class="wait"><Skeleton height="32px" /><Skeleton height="96px" /><Skeleton height="320px" /></div>
        <template v-else>
            <UiBar>
                <UiSteps v-if="stopped" :steps="['Draft', 'Cancelled']" :at="1" stopped />
                <UiSteps v-else :steps="['Draft', 'Submitted', 'Approved', 'Paid']" :at="STEPS.indexOf(payroll.status)" :finished="payroll.status === 'paid'" />
                <template #end>
                    <template v-if="moreItems.length">
                        <Button icon="pi pi-ellipsis-h" text severity="secondary" aria-label="More for this payroll" aria-haspopup="menu" :loading="busy === 'reopen' || busy === 'cancel'" @click="moreMenu.toggle($event)" />
                        <Menu ref="moreMenu" :model="moreItems" popup />
                    </template>
                    <template v-if="office.can('payroll.export') && !stopped">
                        <Button label="Export" icon="pi pi-download" severity="secondary" :loading="exporting" aria-haspopup="menu" @click="exportMenu.toggle($event)" />
                        <Menu ref="exportMenu" :model="exportItems" popup />
                    </template>
                    <template v-if="canEdit">
                        <Button label="Add a line" severity="secondary" aria-label="Add to or take off pay" @click="openEntry()" />
                        <Button label="Submit for approval" :disabled="!inIt.length || blocking.length > 0" :loading="busy === 'submit'" @click="submit" />
                    </template>
                    <template v-if="payroll.status === 'submitted'">
                        <Button v-if="payroll.can.send_back" label="Send back" severity="secondary" @click="backOpen = true" />
                        <Button v-if="payroll.can.approve" label="Approve" :loading="busy === 'approve'" @click="approve" />
                    </template>
                    <Button v-if="payroll.status === 'approved' && manages" label="Mark as paid" @click="openPay()" />
                </template>
            </UiBar>

            <UiStats><UiStat v-for="item in stats" :key="item.label" v-bind="item" /></UiStats>

            <UiNotice v-if="payroll.note && draft" tone="warn" icon="pi pi-comment"><strong>Sent back:</strong> {{ payroll.note }}</UiNotice>
            <UiNotice v-if="payroll.status === 'submitted' && approves && !payroll.can.approve">You submitted this one, so someone else approves it. The owner can allow one person to do both in Settings.</UiNotice>
            <UiNotice v-if="payroll.options?.paid_until" tone="warn">Another payroll covers them up to {{ shortDay(payroll.options.paid_until) }}, after their last day. If it is still a draft, leave them out of it and make this again. Otherwise take the difference off here.</UiNotice>
            <UiNotice v-if="checks.length && !final && !stopped" tone="warn">
                <div class="checks">
                    <strong>{{ checks.length }} to check{{ checksFor }}</strong>
                    <Button v-for="item in checks.slice(0, MOST_CHECKS)" :key="item.key" :label="item.says" size="small" severity="secondary" :icon="item.blocks ? 'pi pi-times-circle' : undefined" :class="{ blocks: item.blocks }" @click="open(item.slip)" />
                    <Button v-if="checks.length > MOST_CHECKS" :label="`${checks.length - MOST_CHECKS} more`" size="small" severity="secondary" @click="view = 'problems'" />
                    <span v-if="blocking.length" class="danger-text">It cannot be submitted until {{ blocking.length === 1 ? 'the red one is' : 'the red ones are' }} solved.</span>
                </div>
            </UiNotice>

            <div v-if="canEdit && (payroll.currencies.length || settlement || corrections.length)" class="setup">
                <UiPanel v-if="payroll.currencies.length" title="Exchange rates">
                    <form class="rates" @submit.prevent="saveRates">
                        <div v-for="code in payroll.currencies" :key="code" class="field">
                            <label :for="`rate-${code}`">1 {{ code }} is</label>
                            <InputNumber v-model="rates[code]" :input-id="`rate-${code}`" :min="0" :max-fraction-digits="8" :suffix="` ${payroll.currency}`" fluid />
                        </div>
                        <Button type="submit" label="Use these" severity="secondary" :loading="busy === 'rates'" />
                    </form>
                </UiPanel>
                <UiPanel v-if="settlement" title="Unused leave and years worked">
                    <template #actions><Button label="Change" size="small" severity="secondary" @click="openOptions" /></template>
                    <p>{{ payroll.options.unused_days }} days to pay out, worked here since {{ shortDay(payroll.options.service_from) }}</p>
                </UiPanel>
                <UiPanel v-if="corrections.length" flush>
                    <template #title><h2>Changed after it was paid</h2><p>Attendance, leave or a salary of the last payroll changed since. Add the difference here, or leave it.</p></template>
                    <div class="rows">
                        <div v-for="row in corrections" :key="row.payslip_id" class="correction">
                            <span class="two-lines"><strong>{{ nameOf(row.user_id) }}</strong><small>{{ row.label }}</small></span>
                            <span>{{ payMoney(row.amount, row.currency) }}</span>
                            <Button label="Add" size="small" severity="secondary" :aria-label="`Add the correction for ${nameOf(row.user_id)}`" :loading="busy === `correct-${row.payslip_id}`" @click="addCorrection(row)" />
                        </div>
                    </div>
                </UiPanel>
            </div>

            <UiBar>
                <UiSegment v-if="views.length > 1" v-model="view" :options="views" aria-label="Which people" />
                <UiSearch v-if="payroll.slips.length > 8" v-model="search" placeholder="Find a person" />
                <span v-if="busy === 'recalculate'" class="muted" role="status">Working it out…</span>
                <template #end>
                    <div class="payday"><label for="payroll-day">Payday</label><DateField v-if="canEdit" v-model="payOn" input-id="payroll-day" required /><span v-else>{{ shortDay(payroll.pay_on) }}</span></div>
                </template>
            </UiBar>

            <div class="table-wrap">
                <DataTable
                    :value="rows"
                    data-key="id"
                    paginator
                    :rows="50"
                    :always-show-paginator="false"
                    removable-sort
                    size="small"
                    class="opens"
                    :table-style="{ minWidth: before ? '680px' : '590px' }"
                    :row-class="(row) => ({ 'is-open': row.id === slip?.id, 'is-out': row.status === 'left_out' })"
                    @row-click="open($event.data)"
                >
                    <Column field="name" header="Name" sortable>
                        <template #body="{ data: row }">
                            <button type="button" class="who" :aria-label="`Open the payslip of ${row.name}`" @click.stop="open(row)">
                                <PersonAvatar :person="row.user" />
                                <span class="words"><span>{{ row.name }}</span><small v-if="noteOf(row)">{{ noteOf(row) }}</small></span>
                                <UiState v-if="row.status === 'left_out'">Left out</UiState>
                                <UiState v-else-if="row.paid_on && payroll.status !== 'paid'" tone="in">Paid</UiState>
                                <UiState v-else-if="row.status === 'held'" tone="warn">Held back</UiState>
                                <template v-if="row.status !== 'left_out' && !final">
                                    <i v-if="row.problems.some((problem) => problem.blocks)" class="pi pi-times-circle blocks" role="img" aria-label="Has a problem" v-tooltip.top="'Has to be solved first'" />
                                    <i v-else-if="row.problems.length" class="pi pi-exclamation-triangle checks-mark" role="img" aria-label="Something to check" v-tooltip.top="'Something to check'" />
                                    <i v-if="row.changes.length" class="pi pi-pencil muted" role="img" aria-label="Not like last time" v-tooltip.top="'Not like last time'" />
                                </template>
                            </button>
                        </template>
                        <template v-if="everyone" #footer>Total</template>
                    </Column>
                    <Column v-for="column in [{ key: 'basic', header: 'Basic' }, { key: 'additions', header: 'Additions' }, { key: 'deductions', header: 'Deductions' }]" :key="column.key" :field="column.key" :header="column.header" sortable class="num" header-class="num" footer-class="num">
                        <template #body="{ data: row }"><span :class="{ muted: !row[column.key] }">{{ cell(row, column.key) }}</span></template>
                        <template v-if="everyone" #footer>{{ oneCurrency ? figure(sum(column.key)) : '' }}</template>
                    </Column>
                    <Column field="net" header="Net pay" sortable class="num" header-class="num" footer-class="num">
                        <template #body="{ data: row }"><strong>{{ cell(row, 'net') }}</strong></template>
                        <template v-if="everyone" #footer>{{ payroll.totals ? figure(payroll.totals.net) : 'Needs a rate' }}</template>
                    </Column>
                    <Column v-if="before" field="since" :header="`Since ${beforeName}`" class="num" header-class="num" footer-class="num">
                        <template #body="{ data: row }"><span class="muted">{{ typeof row.since === 'number' ? signed(row.since, row.currency === payroll.currency ? figure(row.since) : payMoney(row.since, row.currency)) : row.since }}</span></template>
                        <template v-if="everyone" #footer>{{ totalSince === null ? '' : signed(totalSince, figure(totalSince)) }}</template>
                    </Column>
                    <template #empty><UiEmpty icon="pi pi-users">{{ payroll.slips.length ? 'Nobody by that name.' : 'Nobody has a salary on this schedule in this period.' }}</UiEmpty></template>
                </DataTable>
            </div>
            <p v-if="history" class="fine history">{{ history }}.</p>
        </template>

        <template v-if="slip" #peek>
            <SlipPeek
                :key="slip.id"
                :slip="slip"
                :editable="canEdit"
                :final="final"
                :payable="final && manages && !slip.paid_on && slip.status !== 'left_out'"
                :busy="busy"
                @close="open(null)"
                @status="(status) => act('slip', () => api.put(`${base}/slips/${slip.id}`, { status }))"
                @agree="agreeing = $event"
                @withdraw="withdraw"
                @remove="removeEntry"
                @add="openEntry(slip.user.id)"
                @pdf="openPdf(slip)"
                @salary="openSalary(slip)"
                @pay="openPay(slip)"
            />
        </template>
    </UiSplit>

    <EntryDialog v-if="payroll" v-model:visible="entryOpen" :payroll="payroll" :person="entryFor" :busy="busy === 'entry'" @save="saveEntry" />
    <AgreeDialog v-if="slip" v-model:target="agreeing" :currency="slip.currency" :busy="busy" @save="saveAgree" />

    <Dialog v-model:visible="backOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Send it back">
        <form class="form-stack" @submit.prevent="sendBack">
            <div class="field"><label for="back-note">What should change (optional)</label><Textarea id="back-note" v-model="backNote" rows="3" maxlength="500" auto-resize fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="backOpen = false" />
                <Button type="submit" label="Send back" :loading="busy === 'back'" />
            </div>
        </form>
    </Dialog>

    <Dialog v-model:visible="payOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Mark as paid">
        <form class="form-stack" @submit.prevent="savePay">
            <p>SmackChat does not send money. Pay from your bank first, then note it here for {{ payment.slip ? payment.slip.user.name : 'everyone who is not held back' }}. This cannot be undone.</p>
            <div class="field"><label for="pay-day">Paid on</label><DateField v-model="payment.paid_on" input-id="pay-day" required /></div>
            <div class="field"><label for="pay-reference">Reference (optional)</label><InputText id="pay-reference" v-model="payment.reference" maxlength="120" placeholder="Bank transfer number" fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="payOpen = false" />
                <Button type="submit" label="Mark as paid" :loading="busy === 'pay'" />
            </div>
        </form>
    </Dialog>

    <Dialog v-model:visible="optionsOpen" modal :style="{ width: '26rem' }" class="smack-dialog" header="Leave and years">
        <form class="form-stack" @submit.prevent="saveOptions">
            <div class="field"><label for="option-days">Unused days of leave to pay out</label><InputNumber v-model="options.unused_days" input-id="option-days" :min="0" :max="1000" :step="0.5" :max-fraction-digits="1" show-buttons fluid /></div>
            <div class="field"><label for="option-since">Worked here since</label><DateField v-model="options.service_from" input-id="option-since" required /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="optionsOpen = false" />
                <Button type="submit" label="Save" :loading="busy === 'options'" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.wait {
    display: grid;
    gap: 16px;
    padding: 14px var(--edge);
}

.checks {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.checks > strong { margin-right: 4px; }
.checks > .p-button { max-width: 100%; }
.blocks,
.checks .blocks.p-button.p-component :deep(.p-button-icon) { color: var(--danger); }
.checks-mark { color: var(--warn); }

.setup {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding: 0 var(--edge) 16px;
}

.stat-strip + .setup { padding-top: 16px; }

.rates {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 12px;
}

.rates .field { width: 11rem; }

.correction {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 9px 16px;
}

.payday {
    display: flex;
    align-items: center;
    gap: 8px;
}

.payday label { color: var(--muted); }
.payday :deep(.p-datepicker) { width: 9.5rem; }

/* What a filter is about stands under the name, whole. */
.words {
    display: grid;
    min-width: 0;
}

.words small {
    padding-bottom: 3px;
    color: var(--muted);
    line-height: 1.4;
}

.table-wrap :deep(tr.is-out > td) { color: var(--muted); }
.history { padding: 12px var(--edge) 0; }
</style>
