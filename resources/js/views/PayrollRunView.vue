<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import DeductionDays from '@/components/payroll/DeductionDays.vue';
import SlipLines from '@/components/payroll/SlipLines.vue';
import { downloadFile } from '@/download';
import { ADJUSTMENT_STATUS, adjustmentTitle, changeText, payMoney, problemText, STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone, minutesLabel } from '@/time';
import { shortDay } from '@/lib/employees';

/** One payroll, from a draft to paid. */
const office = useOfficeStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();

const payroll = ref(null);
const failed = ref('');
const busy = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll/runs/${route.params.payroll}`);
const manages = computed(() => office.can('payroll.manage'));
const approves = computed(() => office.can('payroll.approve'));
const draft = computed(() => payroll.value.status === 'draft');
const canEdit = computed(() => manages.value && draft.value);
const final = computed(() => ['approved', 'paid'].includes(payroll.value.status));

const quiet = () => { if (!busy.value) load(); };
onMounted(async () => {
    window.addEventListener('smack-payroll', quiet);
    await load();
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

const total = (key) => (payroll.value.totals ? payMoney(payroll.value.totals[key], payroll.value.currency) : 'Needs a rate');
const dates = computed(() => (payroll.value.period_from === payroll.value.period_to ? shortDay(payroll.value.period_from) : `${shortDay(payroll.value.period_from)} to ${shortDay(payroll.value.period_to)}`));
const inIt = computed(() => payroll.value.slips.filter((slip) => slip.status !== 'left_out'));
const blocking = computed(() => inIt.value.filter((slip) => slip.problems.some((problem) => problem.blocks)));
const flagged = computed(() => inIt.value.filter((slip) => slip.problems.length));
const changed = computed(() => inIt.value.filter((slip) => slip.changes.length));
const unpaid = computed(() => inIt.value.filter((slip) => !slip.paid_on));
const rates = ref({});
const saveRates = () => act('rates', () => api.put(base.value, { rates: Object.fromEntries(Object.entries(rates.value).filter(([, rate]) => rate > 0)) }), 'Exchange rates saved.');
const history = computed(() => [
    payroll.value.created_by ? `Started by ${payroll.value.created_by}` : '',
    payroll.value.submitted_by ? `submitted by ${payroll.value.submitted_by}` : '',
    payroll.value.approved_by ? `approved by ${payroll.value.approved_by}` : '',
].filter(Boolean).join(', '));

const payOn = computed({ get: () => payroll.value.pay_on, set: (value) => { if (value && value !== payroll.value.pay_on) act('pay_on', () => api.put(base.value, { pay_on: value })); } });

/* ---- filter ---- */

const view = ref('all');
const views = computed(() => [
    { value: 'all', label: `Everyone (${payroll.value.slips.length})` },
    ...(flagged.value.length ? [{ value: 'problems', label: `To check (${flagged.value.length})` }] : []),
    ...(changed.value.length ? [{ value: 'changes', label: `Changed (${changed.value.length})` }] : []),
]);
const search = ref('');
const rows = computed(() => {
    const list = { problems: flagged.value, changes: changed.value }[view.value] || payroll.value.slips;
    const needle = search.value.trim().toLowerCase();

    return needle ? list.filter((slip) => slip.user.name.toLowerCase().includes(needle)) : list;
});

/* ---- one person ---- */

const openId = ref(null);
const slip = computed(() => payroll.value?.slips.find((row) => row.id === openId.value) || null);
const slipStatuses = [{ value: 'included', label: 'Pay' }, { value: 'held', label: 'Hold back' }, { value: 'left_out', label: 'Leave out' }];
const timeFacts = computed(() => {
    const time = slip.value?.time;
    if (!time) return [];
    const overtime = time.overtime.work + time.overtime.off + time.overtime.holiday;

    return [
        ['Worked', minutesLabel(time.worked_minutes)],
        ['Overtime', overtime ? minutesLabel(overtime) : ''],
        ['Days in', (time.present_units + time.off_units) / 2 || ''],
        ['Paid leave', time.paid_leave_units / 2 || ''],
        ['Unpaid leave', time.unpaid_units / 2 || ''],
        ['Absent', time.absent_units / 2 || ''],
        ['Late', time.late_minutes ? minutesLabel(time.late_minutes) : ''],
    ].filter(([, value]) => value !== '');
});
function openPdf(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `/workspaces/${office.slug}/payroll/payslips/${row.ref}/pdf`, name: `Payslip ${payroll.value.name} ${row.user.name}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });
}

/* ---- something added by hand ---- */

const entryOpen = ref(false);
const entry = reactive({ people: [], what: 'earning', label: '', amount: null, quantity: null, taxable: true, note: '', happened_on: '' });
const whats = computed(() => [
    { value: 'earning', label: 'Add to pay' },
    { value: 'deduction', label: 'Take off pay' },
    ...payroll.value.items.map((item) => ({ value: item.id, label: `${item.name}, by the unit` })),
]);
const entryPeople = computed(() => payroll.value.slips.filter((row) => row.user.id).map((row) => ({ value: row.user.id, label: row.user.name })));
const entryCurrency = computed(() => payroll.value.slips.find((row) => entry.people.includes(row.user.id))?.currency || payroll.value.currency);
/** One amount for people in several currencies would mean something else for each. */
const mixed = computed(() => new Set(payroll.value.slips.filter((row) => entry.people.includes(row.user.id)).map((row) => row.currency)).size > 1);
const byUnit = computed(() => typeof entry.what === 'number');
function openEntry(person = null) {
    Object.assign(entry, { people: person ? [person] : [], what: 'earning', label: '', amount: null, quantity: null, taxable: true, note: '', happened_on: '' });
    entryOpen.value = true;
}
async function saveEntry() {
    const body = {
        people: entry.people, note: entry.note.trim() || null, happened_on: entry.what === 'deduction' ? entry.happened_on || null : null,
        ...(byUnit.value ? { item_id: entry.what, quantity: entry.quantity } : { kind: entry.what, label: entry.label.trim(), amount: entry.amount, taxable: entry.taxable }),
    };
    if (await act('entry', () => api.post(`${base.value}/entries`, body), 'Added.')) entryOpen.value = false;
}
/* ---- less than the rules make ---- */

const agreeOpen = ref(false);
const agreement = reactive({ line: null, remove: false, was: 0, amount: null, reason: '' });
function openAgree(line) {
    Object.assign(agreement, { line, remove: false, was: line.agreed?.was ?? line.amount, amount: line.agreed ? line.amount : null, reason: line.agreed?.reason || '' });
    agreeOpen.value = true;
}
/** What was added by hand goes away altogether, with the same approval. By the unit it is a part of a line. */
const lineOf = (row) => slip.value.lines.find((line) => line.key === `entry-${row.id}`) || { key: `entry-${row.id}`, kind: 'deduction', label: row.label, amount: row.taken, how: row.quantity ? `${row.quantity} units` : null };
const waitsFor = (key) => slip.value.agreed.some((row) => row.line === key && row.status === 'waiting');
function openRemove(row) {
    const line = lineOf(row);
    Object.assign(agreement, { line, remove: true, was: line.agreed?.was ?? line.amount, amount: 0, reason: '' });
    agreeOpen.value = true;
}
const canRemove = (row) => row.kind !== 'deduction' || !waitsFor(`entry-${row.id}`);
/** Only the owner needs nobody. Taking more than is taken now needs nobody either; the same again does. */
const needsApproval = computed(() => !office.isOwner && (agreement.remove || agreement.amount === null || agreement.amount <= (agreement.line?.amount ?? 0)));
const newReason = computed(() => agreement.reason.trim() !== (agreement.line?.agreed?.reason || ''));
const agreeReady = computed(() => (agreement.remove ? agreement.reason.trim() : agreement.amount !== null && agreement.amount < agreement.was && agreement.reason.trim() && (newReason.value || agreement.amount !== agreement.line.amount)));
async function saveAgree(whole = false) {
    // The old reason was why less was taken, not why all of it is taken again.
    const reason = whole && !newReason.value ? null : agreement.reason.trim() || null;
    const body = { version: payroll.value.version, line: agreement.line.key, amount: whole ? null : agreement.amount, reason, ...(agreement.remove ? { remove: true } : {}) };
    const done = !whole && needsApproval.value ? 'Sent for approval. All of it is taken until then.' : agreement.remove ? 'Deduction removed.' : 'Deduction changed.';
    if (await act(whole ? 'agree-whole' : 'agree', () => api.post(`${base.value}/slips/${openId.value}/agree`, body), done)) agreeOpen.value = false;
}
const withdraw = (row) => act(`withdraw-${row.id}`, () => api.post(`${base.value}/deductions/${row.id}/withdraw`), 'Taken back.');
const momentOf = (at) => shortDay(isoDateInZone(office.workspace.timezone, new Date(at)));

const removeEntry = (row) => act(`entry-${row.id}`, () => api.delete(`${base.value}/entries/${row.id}`), 'Removed.');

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
        message: `${inIt.value.length} ${inIt.value.length === 1 ? 'person' : 'people'}, ${total('net')} net. The figures and bank details stay as they are now.`,
        rejectProps: { label: 'Not yet', severity: 'secondary', text: true },
        acceptProps: { label: 'Submit' },
        accept: () => act('submit', () => step('submit'), 'Submitted for approval.'),
    });
}
function approve() {
    confirm.require({
        header: 'Approve this payroll?',
        message: `${inIt.value.length} ${inIt.value.length === 1 ? 'person' : 'people'}, ${total('net')} net.${changed.value.length ? ` ${changed.value.length} ${changed.value.length === 1 ? 'is' : 'are'} not like last time.` : ''}`,
        rejectProps: { label: 'Not yet', severity: 'secondary', text: true },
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
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label, severity: 'danger' },
        accept: () => act(key, () => step(key), done),
    });
}
const reopen = () => ask('reopen', 'Open it again?', 'It becomes a draft and has to be approved again. Payslips people can already see are hidden.', 'Open again', 'It is a draft again.');
const cancel = () => ask('cancel', 'Cancel this payroll?', 'Nobody is paid from it. Loan installments and expenses in it go to the next one.', 'Cancel payroll', 'Cancelled.');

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
    <div class="page payroll-page">
        <Button label="Payrolls" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push({ path: `/w/${office.slug}/payroll`, query: { tab: 'runs' } })" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!payroll" height="18rem" border-radius="22px" />
        <template v-else>
            <header class="page-head">
                <div>
                    <p class="eyebrow">{{ payroll.kind === 'settlement' ? 'Final settlement' : payroll.schedule || 'Extra payment' }} <span class="dot-sep">·</span> {{ dates }}</p>
                    <h1 class="display-title">{{ payroll.kind === 'settlement' ? payroll.slips[0]?.user.name : payroll.name }}</h1>
                    <p class="lede"><Tag :value="STATUS[payroll.status].label" :severity="STATUS[payroll.status].severity" /> {{ history }}</p>
                </div>
                <div class="page-tools">
                    <Button v-if="office.can('payroll.export') && payroll.status !== 'cancelled'" label="Export" icon="pi pi-download" severity="secondary" outlined size="small" :loading="exporting" aria-haspopup="true" @click="exportMenu.toggle($event)" />
                    <Menu ref="exportMenu" :model="exportItems" popup />
                    <template v-if="canEdit">
                        <Button label="Add" icon="pi pi-plus" severity="secondary" outlined size="small" aria-label="Add to or take off pay" @click="openEntry()" />
                        <Button label="Submit" icon="pi pi-send" size="small" :disabled="!inIt.length || blocking.length > 0" :loading="busy === 'submit'" @click="submit" />
                    </template>
                    <template v-if="payroll.status === 'submitted'">
                        <Button v-if="payroll.can.send_back" label="Send back" severity="secondary" outlined size="small" @click="backOpen = true" />
                        <Button v-if="payroll.can.approve" label="Approve" icon="pi pi-check" size="small" :loading="busy === 'approve'" @click="approve" />
                    </template>
                    <Button v-if="payroll.status === 'approved' && manages" label="Mark as paid" icon="pi pi-check-circle" size="small" @click="openPay()" />
                </div>
            </header>

            <p v-if="payroll.note && draft" class="settings-note pay-note"><i class="pi pi-comment" /><span><strong>Sent back:</strong> {{ payroll.note }}</span></p>
            <p v-if="payroll.status === 'submitted' && approves && !payroll.can.approve" class="settings-note pay-note"><i class="pi pi-info-circle" /><span>You submitted this one, so someone else approves it. The owner can allow one person to do both in Settings.</span></p>
            <p v-if="payroll.options?.paid_until" class="settings-note pay-note"><i class="pi pi-exclamation-circle" /><span>Another payroll covers them up to {{ shortDay(payroll.options.paid_until) }}, after their last day. If it is still a draft, leave them out of it and make this again. Otherwise take the difference off here.</span></p>

            <div class="stat-strip">
                <div class="stat-card"><div><strong>{{ total('net') }}</strong><small>Net pay, {{ inIt.length }} {{ inIt.length === 1 ? 'person' : 'people' }}</small></div></div>
                <div class="stat-card"><div><strong>{{ total('gross') }}</strong><small>Gross pay</small></div></div>
                <div class="stat-card"><div><strong>{{ total('deductions') }}</strong><small>Deductions</small></div></div>
                <div class="stat-card"><div><strong>{{ total('cost') }}</strong><small>Company cost</small></div></div>
            </div>

            <section v-if="canEdit && (payroll.currencies.length || payroll.kind === 'settlement' || corrections.length)" class="panel pay-setup">
                <form v-if="payroll.currencies.length" class="pay-rates" @submit.prevent="saveRates">
                    <h2>Exchange rates</h2>
                    <div v-for="code in payroll.currencies" :key="code" class="pay-rate">
                        <label :for="`rate-${code}`">1 {{ code }} =</label>
                        <InputNumber v-model="rates[code]" :input-id="`rate-${code}`" :min="0" :max-fraction-digits="8" :suffix="` ${payroll.currency}`" fluid />
                    </div>
                    <Button type="submit" label="Use these" size="small" severity="secondary" outlined :loading="busy === 'rates'" />
                </form>
                <div v-if="payroll.kind === 'settlement'" class="setting">
                    <div class="setting-copy"><strong>Unused leave and years worked</strong><small>{{ payroll.options.unused_days }} days to pay out · worked here since {{ shortDay(payroll.options.service_from) }}</small></div>
                    <Button label="Change" size="small" severity="secondary" outlined @click="openOptions" />
                </div>
                <div v-if="corrections.length" class="pay-corrections">
                    <h2>Changed after it was paid</h2>
                    <p class="fine">Attendance, leave or a salary of the last payroll changed since. Add the difference here, or leave it.</p>
                    <ul class="leave-list">
                        <li v-for="row in corrections" :key="row.payslip_id">
                            <div class="setting-copy"><strong>{{ nameOf(row.user_id) }}</strong><small>{{ row.label }}</small></div>
                            <strong class="pay-amount">{{ payMoney(row.amount, row.currency) }}</strong>
                            <Button label="Add" size="small" severity="secondary" outlined :aria-label="`Add the correction for ${nameOf(row.user_id)}`" :loading="busy === `correct-${row.payslip_id}`" @click="addCorrection(row)" />
                        </li>
                    </ul>
                </div>
            </section>

            <section class="panel">
                <header class="card-head pay-list-head">
                    <SelectButton v-model="view" :options="views" option-label="label" option-value="value" :allow-empty="false" aria-label="Which people" />
                    <div class="page-tools">
                        <span v-if="busy === 'recalculate'" class="fine">Working it out…</span>
                        <InputText v-if="payroll.slips.length > 8" v-model="search" placeholder="Search people" aria-label="Search people" class="pay-search" />
                    </div>
                </header>
                <DataTable :value="rows" data-key="id" paginator :rows="25" :always-show-paginator="false" scrollable row-hover class="attendance-table pay-table" :row-class="(row) => ({ 'is-out': row.status === 'left_out' })" @row-click="openId = $event.data.id">
                    <Column header="Person">
                        <template #body="{ data: row }">
                            <button type="button" class="table-person pay-open" @click.stop="openId = row.id"><PersonAvatar :person="row.user" /><span><strong>{{ row.user.name }}</strong><small v-if="view === 'problems'">{{ row.problems.map(problemText).join(' ') }}</small><small v-else-if="view === 'changes'">{{ row.changes.map((change) => changeText(change, row.currency)).join(' · ') }}</small></span></button>
                        </template>
                    </Column>
                    <Column header="Gross pay" class="num"><template #body="{ data: row }">{{ payMoney(row.totals.gross, row.currency) }}</template></Column>
                    <Column header="Deductions" class="num"><template #body="{ data: row }">{{ payMoney(row.totals.deductions, row.currency) }}</template></Column>
                    <Column header="Net pay" class="num"><template #body="{ data: row }"><strong>{{ payMoney(row.totals.net, row.currency) }}</strong></template></Column>
                    <Column header="">
                        <template #body="{ data: row }">
                            <span class="pay-marks">
                                <Tag v-if="row.status === 'left_out'" value="Left out" severity="secondary" />
                                <Tag v-else-if="row.paid_on" value="Paid" severity="success" />
                                <Tag v-else-if="row.status === 'held'" value="Held back" severity="warn" />
                                <template v-if="row.status !== 'left_out' && !final">
                                    <i v-if="row.problems.some((problem) => problem.blocks)" class="pi pi-times-circle blocks" role="img" aria-label="Has a problem" v-tooltip.top="'Has to be solved first'" />
                                    <i v-else-if="row.problems.length" class="pi pi-exclamation-triangle checks" role="img" aria-label="Something to check" v-tooltip.top="'Something to check'" />
                                    <i v-if="row.changes.length" class="pi pi-pencil" role="img" aria-label="Not like last time" v-tooltip.top="'Not like last time'" />
                                </template>
                            </span>
                        </template>
                    </Column>
                    <template #empty><div class="table-empty"><i class="pi pi-users" /><p>{{ payroll.slips.length ? 'Nobody by that name.' : 'Nobody has a salary on this schedule in this period.' }}</p></div></template>
                </DataTable>
                <footer class="pay-foot">
                    <div class="pay-day"><label for="payroll-day">Payday</label><DateField v-if="canEdit" v-model="payOn" input-id="payroll-day" required /><strong v-else>{{ shortDay(payroll.pay_on) }}</strong></div>
                    <Button v-if="payroll.status === 'approved' && approves && unpaid.length === inIt.length" label="Open again" text size="small" severity="secondary" :loading="busy === 'reopen'" @click="reopen" />
                    <Button v-if="!['paid', 'cancelled'].includes(payroll.status) && unpaid.length === inIt.length && (final ? approves : manages)" label="Cancel payroll" text size="small" severity="danger" :loading="busy === 'cancel'" @click="cancel" />
                </footer>
            </section>
        </template>

        <Drawer :visible="!!slip" position="right" class="pay-drawer" :header="slip?.user.name" @update:visible="openId = null">
            <div v-if="slip" class="pay-person">
                <section v-if="slip.problems.length && !final" class="pay-problems">
                    <p v-for="problem in slip.problems" :key="problem.code" :class="{ blocks: problem.blocks }"><i :class="problem.blocks ? 'pi pi-times-circle' : 'pi pi-exclamation-triangle'" />{{ problemText(problem) }}</p>
                </section>
                <section v-if="slip.changes.length" class="pay-changes">
                    <h3>Not like last time</h3>
                    <p v-for="(change, index) in slip.changes" :key="index" :class="{ own: change.own }">{{ changeText(change, slip.currency) }}</p>
                </section>
                <SelectButton v-if="canEdit" :model-value="slip.status" :options="slipStatuses" option-label="label" option-value="value" :allow-empty="false" :disabled="!!busy" aria-label="What to do with this payslip" @update:model-value="act('slip', () => api.put(`${base}/slips/${slip.id}`, { status: $event }))" />
                <SlipLines :slip="slip" :editable="canEdit" @agree="openAgree" />
                <section v-if="slip.agreed.length">
                    <header><h3>Changes to deductions</h3></header>
                    <ul class="leave-list">
                        <li v-for="row in slip.agreed" :key="row.id">
                            <div class="setting-copy">
                                <strong>{{ adjustmentTitle(row) }}</strong>
                                <small v-if="row.reason">{{ row.reason }}</small>
                                <small>{{ [momentOf(row.at), row.by].filter(Boolean).join(' · ') }}</small>
                                <small v-if="row.decided_by && row.decided_by !== row.by">{{ row.status === 'declined' ? 'Declined' : 'Approved' }} {{ momentOf(row.decided_at) }} by {{ row.decided_by }}{{ row.note ? `: ${row.note}` : '' }}</small>
                            </div>
                            <Tag v-if="row.status !== 'approved'" :value="ADJUSTMENT_STATUS[row.status].label" :severity="ADJUSTMENT_STATUS[row.status].severity" />
                            <Button v-if="canEdit && row.status === 'waiting'" label="Take back" text size="small" severity="secondary" :aria-label="`Take back the request for ${row.label}`" :loading="busy === `withdraw-${row.id}`" @click="withdraw(row)" />
                        </li>
                    </ul>
                </section>
                <section v-if="slip.entries.length">
                    <header><h3>Added by hand</h3></header>
                    <ul class="leave-list">
                        <li v-for="row in slip.entries" :key="row.id">
                            <div class="setting-copy"><strong>{{ row.label }}</strong><small>{{ [row.quantity ? `${row.quantity} units` : payMoney(row.kind === 'deduction' ? -row.amount : row.amount, slip.currency), row.happened_on && `for ${shortDay(row.happened_on)}`, row.note, `added ${momentOf(row.at)}${row.by ? ` by ${row.by}` : ''}`].filter(Boolean).join(' · ') }}</small></div>
                            <Button v-if="canEdit && canRemove(row)" icon="pi pi-trash" text rounded size="small" severity="secondary" :aria-label="`Remove ${row.label}`" :loading="busy === `entry-${row.id}`" @click="row.kind === 'deduction' ? openRemove(row) : removeEntry(row)" />
                        </li>
                    </ul>
                </section>
                <section v-if="timeFacts.length">
                    <header><h3>Time in this period</h3></header>
                    <dl class="pay-time"><div v-for="[label, value] in timeFacts" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
                </section>
                <p v-if="slip.paid_on" class="fine">Paid {{ shortDay(slip.paid_on) }}<template v-if="slip.paid_reference">, {{ slip.paid_reference }}</template>.</p>
                <div class="pay-person-tools">
                    <Button v-if="canEdit && slip.user.id" label="Add" icon="pi pi-plus" size="small" severity="secondary" outlined @click="openEntry(slip.user.id)" />
                    <Button label="PDF" icon="pi pi-file-pdf" size="small" severity="secondary" outlined @click="openPdf(slip)" />
                    <Button v-if="slip.user.ref" label="Salary" icon="pi pi-user" size="small" severity="secondary" outlined @click="router.push({ path: `/w/${office.slug}/payroll`, query: { tab: 'people', person: slip.user.ref } })" />
                    <Button v-if="final && manages && !slip.paid_on && slip.status !== 'left_out'" label="Mark as paid" icon="pi pi-check" size="small" @click="openPay(slip)" />
                </div>
            </div>
        </Drawer>

        <Dialog v-model:visible="entryOpen" modal :style="{ width: '30rem' }" class="smack-dialog" header="Add to this payroll">
            <form v-if="payroll" class="form-stack" @submit.prevent="saveEntry">
                <div class="field"><label for="entry-people">For</label><MultiSelect v-model="entry.people" input-id="entry-people" :options="entryPeople" option-label="label" option-value="value" filter placeholder="Choose people" :max-selected-labels="3" fluid /></div>
                <div class="field"><label for="entry-what">What</label><Select v-model="entry.what" input-id="entry-what" :options="whats" option-label="label" option-value="value" fluid /></div>
                <div v-if="byUnit" class="field"><label for="entry-quantity">Units</label><InputNumber v-model="entry.quantity" input-id="entry-quantity" :min="0" :max="99999" :max-fraction-digits="2" fluid /></div>
                <template v-else>
                    <div class="form-grid two">
                        <div class="field"><label for="entry-label">Name</label><InputText id="entry-label" v-model="entry.label" maxlength="80" :placeholder="entry.what === 'earning' ? 'Bonus' : 'Damage'" fluid /></div>
                        <div class="field"><label for="entry-amount">Amount{{ entry.people.length > 1 ? ' each' : '' }}</label><MoneyField v-model="entry.amount" input-id="entry-amount" :currency="entryCurrency" /></div>
                    </div>
                    <p v-if="mixed" class="fine pay-warning">These people are paid in different currencies. Add it for each currency on its own.</p>
                    <div class="switch-row">
                        <div><strong id="entry-taxable">{{ entry.what === 'earning' ? 'Taxed' : 'Taken off before tax' }}</strong><small>With the taxes set up as pay items.</small></div>
                        <ToggleSwitch v-model="entry.taxable" aria-labelledby="entry-taxable" />
                    </div>
                </template>
                <div v-if="entry.what === 'deduction'" class="field"><label for="entry-day">Day it is for (optional)</label><DateField v-model="entry.happened_on" input-id="entry-day" /></div>
                <div class="field"><label for="entry-note">{{ entry.what === 'deduction' ? 'Why (optional)' : 'Note (optional)' }}</label><InputText id="entry-note" v-model="entry.note" maxlength="300" placeholder="Shown on the payslip" fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="entryOpen = false" />
                    <Button type="submit" label="Add" :disabled="!entry.people.length || (!byUnit && (!entry.label.trim() || mixed))" :loading="busy === 'entry'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="agreeOpen" modal :style="{ width: '30rem' }" class="smack-dialog" :header="agreement.remove ? 'Remove a deduction' : 'Change a deduction'">
            <form v-if="agreement.line && slip" class="form-stack" @submit.prevent="saveAgree()">
                <div class="setting-copy">
                    <strong>{{ agreement.line.label }}: {{ payMoney(agreement.was, slip.currency) }}</strong>
                    <DeductionDays v-if="agreement.line.kind !== 'repayment' && (agreement.line.how || agreement.line.days?.length)" :key="agreement.line.key" :line="agreement.line" />
                </div>
                <div v-if="!agreement.remove" class="field"><label for="agree-amount">Take this instead</label><MoneyField v-model="agreement.amount" input-id="agree-amount" :currency="slip.currency" /><small v-if="agreement.amount >= agreement.was" class="fine pay-warning">Enter less than {{ payMoney(agreement.was, slip.currency) }}. To take more, use Add.</small></div>
                <div class="field"><label for="agree-reason">Why</label><Textarea id="agree-reason" v-model="agreement.reason" rows="2" maxlength="300" auto-resize :placeholder="agreement.remove ? 'Kept with this payroll' : 'Shown on the payslip'" fluid /></div>
                <p v-if="needsApproval" class="fine">The owner, an admin or someone the owner chose has to approve this. Until then all of it is taken, and the payroll cannot be submitted.</p>
                <p class="fine">{{ agreement.line.kind === 'repayment' ? 'What is not taken stays on the loan.' : 'The amount it was, the reason and your name are kept with this payroll.' }}</p>
                <div class="dialog-actions">
                    <Button v-if="agreement.line.agreed && !agreement.remove" label="Take all of it" text severity="secondary" type="button" :loading="busy === 'agree-whole'" @click="saveAgree(true)" />
                    <Button label="Cancel" text severity="secondary" type="button" @click="agreeOpen = false" />
                    <Button type="submit" :label="needsApproval ? 'Ask for approval' : agreement.remove ? 'Remove' : 'Save'" :disabled="!agreeReady" :loading="busy === 'agree'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="backOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Send it back">
            <form class="form-stack" @submit.prevent="sendBack">
                <div class="field"><label for="back-note">What should change (optional)</label><Textarea id="back-note" v-model="backNote" rows="3" maxlength="500" auto-resize fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="backOpen = false" />
                    <Button type="submit" label="Send back" :loading="busy === 'back'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="payOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Mark as paid">
            <form class="form-stack" @submit.prevent="savePay">
                <p class="fine">SmackChat does not send money. Pay from your bank first, then note it here for {{ payment.slip ? payment.slip.user.name : 'everyone who is not held back' }}. This cannot be undone.</p>
                <div class="field"><label for="pay-day">Paid on</label><DateField v-model="payment.paid_on" input-id="pay-day" required /></div>
                <div class="field"><label for="pay-reference">Reference (optional)</label><InputText id="pay-reference" v-model="payment.reference" maxlength="120" placeholder="Bank transfer number" fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="payOpen = false" />
                    <Button type="submit" label="Mark as paid" :loading="busy === 'pay'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="optionsOpen" modal :style="{ width: '26rem' }" class="smack-dialog" header="Leave and years">
            <form class="form-stack" @submit.prevent="saveOptions">
                <div class="field"><label for="option-days">Unused days of leave to pay out</label><InputNumber v-model="options.unused_days" input-id="option-days" :min="0" :max="1000" :step="0.5" :max-fraction-digits="1" show-buttons fluid /></div>
                <div class="field"><label for="option-since">Worked here since</label><DateField v-model="options.service_from" input-id="option-since" required /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="optionsOpen = false" />
                    <Button type="submit" label="Save" :loading="busy === 'options'" />
                </div>
            </form>
        </Dialog>
    </div>
</template>
