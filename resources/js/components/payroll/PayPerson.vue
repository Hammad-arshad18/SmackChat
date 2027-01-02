<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import SlipRow from '@/components/payroll/SlipRow.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiState from '@/components/ui/UiState.vue';
import { BASES, currencies, itemSummary, labelOf, LOAN_KINDS, PAY_METHODS, payMoney, REQUEST_STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';
import { shortDay } from '@/lib/employees';

/**
 * One person: what they earn from when, where it is paid, their loans and payslips. Shown beside the
 * list in Payroll and on their own page under People. `row` is `{ user, member }`. Its parts keep
 * `--pay-side` from the edges: set it where they reach the edges of a panel.
 */
const props = defineProps({ row: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const ui = useUiStore();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();

const data = ref(null);
const setup = ref(null);
const failed = ref('');
const busy = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);
const manages = computed(() => office.can('payroll.manage'));
const today = computed(() => isoDateInZone(office.workspace.timezone));
const allCurrencies = currencies();

onMounted(async () => {
    try {
        const [person, settings] = await Promise.all([api.get(`${base.value}/people/${props.row.user.id}`), api.get(`${base.value}/settings`)]);
        data.value = person.data;
        setup.value = settings.data;
    } catch (error) {
        failed.value = errorText(error);
    }
    window.addEventListener('smack-payroll', refresh);
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', refresh));

/** Someone else changed something in payroll. What is being typed in a dialog stays. */
async function refresh() {
    if (!data.value || busy.value) return;
    try {
        const { data: next } = await api.get(`${base.value}/people/${props.row.user.id}`);
        if (!busy.value) data.value = next;
    } catch {
        // What is shown still stands. The next change asks again.
    }
}

async function act(key, action, done) {
    busy.value = key;
    try {
        const answer = await action();
        if (answer.data.terms) data.value = answer.data;
        else data.value = (await api.get(`${base.value}/people/${props.row.user.id}`)).data;
        toast.add({ severity: 'success', summary: props.row.user.name, detail: done, life: 2600 });
        emit('changed');

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: props.row.user.name, detail: errorText(error), life: 5000 });

        return false;
    } finally {
        busy.value = '';
    }
}

/* ---- salary ---- */

const current = computed(() => data.value.terms.find((term) => term.effective_from <= today.value) || data.value.terms.at(-1));
const termsOpen = ref(false);
const form = reactive({ effective_from: '', pay_schedule_id: null, currency: '', basis: 'monthly', amount: null, earns_overtime: true, follows_attendance: true, note: '' });
const own = ref([]);
const activeItems = computed(() => setup.value.items.filter((item) => item.active));

function openTerms(term = null) {
    const from = term || current.value;
    Object.assign(form, {
        effective_from: term?.effective_from || (current.value ? today.value : data.value.hired_on || `${today.value.slice(0, 7)}-01`),
        pay_schedule_id: from?.pay_schedule_id ?? setup.value.schedules.find((row) => row.active)?.id ?? null,
        currency: from?.currency ?? setup.value.currency,
        basis: from?.basis ?? 'monthly',
        amount: from?.amount ?? null,
        earns_overtime: from?.earns_overtime ?? true,
        follows_attendance: from?.follows_attendance ?? true,
        note: term?.note ?? '',
    });
    own.value = activeItems.value.map((item) => {
        const mine = from?.items?.[item.id];

        return { item, on: mine ? !mine.off : item.everyone, amount: mine?.amount ?? null, percent: mine?.percent ?? null };
    });
    termsOpen.value = true;
}
const hasOwnAmount = (row) => ['fixed', 'rate'].includes(row.item.method);

async function saveTerms() {
    const items = {};
    own.value.forEach((row) => {
        if (!row.on) {
            if (row.item.everyone) items[row.item.id] = { off: true };
        } else if (row.amount !== null || row.percent !== null || !row.item.everyone) {
            items[row.item.id] = { amount: hasOwnAmount(row) ? row.amount : null, percent: row.item.method === 'percent' ? row.percent : null };
        }
    });
    if (await act('terms', () => api.post(`${base.value}/people/${props.row.user.id}/terms`, { ...form, note: form.note.trim() || null, items }), 'Salary saved.')) termsOpen.value = false;
}
function removeTerms(term) {
    confirm.require({
        header: 'Delete this salary?',
        message: `What applied before ${shortDay(term.effective_from)} counts again.`,
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => act('terms-delete', () => api.delete(`${base.value}/people/${props.row.user.id}/terms/${term.id}`), 'Salary deleted.'),
    });
}
const pay = (term) => `${payMoney(term.amount, term.currency)} ${BASES.find((basis) => basis.value === term.basis).each}`;
const termDetail = (term) => [
    setup.value.schedules.find((row) => row.id === term.pay_schedule_id)?.name,
    ...Object.entries(term.items).filter(([, mine]) => !mine.off).map(([id, mine]) => {
        const item = setup.value.items.find((row) => row.id === Number(id));

        return item && `${item.name}${mine.amount !== undefined ? ` ${payMoney(mine.amount, term.currency)}` : mine.percent !== undefined ? ` ${mine.percent}%` : ''}`;
    }),
    term.earns_overtime ? '' : 'no overtime',
    term.follows_attendance ? '' : 'not by attendance',
    term.created_by ? `set by ${term.created_by}` : '',
].filter(Boolean).join(', ');

/* ---- bank details ---- */

const accountOpen = ref(false);
const account = reactive({ method: 'bank', account_name: '', account_number: '', bank: '', branch: '', swift: '' });
function openAccount() {
    Object.keys(account).forEach((key) => { account[key] = data.value.account?.[key] || (key === 'method' ? 'bank' : key === 'account_name' ? props.row.user.name : ''); });
    accountOpen.value = true;
}
async function saveAccount() {
    if (await act('account', () => api.put(`${base.value}/people/${props.row.user.id}/account`, account), 'Bank details saved.')) accountOpen.value = false;
}
const accountText = computed(() => {
    const now = data.value.account;
    if (!now?.ready) return 'Not set yet. They would be missing from the payment list.';

    return now.method === 'bank' ? [now.account_number, now.account_name, now.bank].filter(Boolean).join(', ') : labelOf(PAY_METHODS, now.method);
});

/* ---- loans ---- */

const loanOpen = ref(false);
const loan = reactive({ kind: 'loan', amount: null, installments: 1, reason: '' });
function openLoan() {
    Object.assign(loan, { kind: 'loan', amount: null, installments: 1, reason: '' });
    loanOpen.value = true;
}
async function saveLoan() {
    if (await act('loan', () => api.post(`${base.value}/loans`, { ...loan, user_id: props.row.user.id, reason: loan.reason.trim() || null }), 'Added. Someone has to approve it.')) loanOpen.value = false;
}
const repaying = ref(null);
const repayment = reactive({ amount: null, happened_on: '' });
function openRepay(row) {
    Object.assign(repayment, { amount: row.balance, happened_on: today.value });
    repaying.value = row;
}
async function saveRepay() {
    if (await act('repay', () => api.post(`${base.value}/loans/${repaying.value.id}/repay`, repayment), 'Saved.')) repaying.value = null;
}

/* ---- leaving ---- */

const leaving = ref(false);
const lastDay = ref('');
function openLeaving() {
    lastDay.value = data.value.account?.left_on || today.value;
    leaving.value = true;
}
async function settle() {
    busy.value = 'settle';
    try {
        const { data: made } = await api.post(`${base.value}/runs`, { kind: 'settlement', user_id: props.row.user.id, last_day: lastDay.value });
        router.push(`/w/${office.slug}/payroll/${made.payroll.ref}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Final settlement', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
    }
}

/* From the last three payslips, until all are asked for. */
const allDeductions = ref(false);

function openPdf(slip) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/payslips/${slip.ref}/pdf`, name: `Payslip ${slip.name} ${props.row.user.name}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });
}
</script>

<template>
    <UiNotice v-if="failed" tone="danger" class="failed">{{ failed }}</UiNotice>
    <Skeleton v-else-if="!data || !setup" height="14rem" />
    <div v-else>
        <section class="part">
            <header><h3>Salary</h3><Button v-if="manages && row.member" :label="data.terms.length ? 'Change' : 'Set salary'" size="small" severity="secondary" @click="openTerms()" /></header>
            <div v-for="term in data.terms" :key="term.id" class="entry">
                <div>
                    <p><strong>{{ pay(term) }}</strong></p>
                    <p class="fine">From {{ shortDay(term.effective_from) }}</p>
                    <p v-if="termDetail(term)" class="fine">{{ termDetail(term) }}</p>
                    <p v-if="term.note" class="fine">{{ term.note }}</p>
                </div>
                <UiState v-if="term.id === current.id" tone="in">Now</UiState>
                <UiState v-else-if="term.effective_from > today">Later</UiState>
                <span v-if="manages" class="tools">
                    <Button icon="pi pi-pencil" text size="small" severity="secondary" :aria-label="`Edit the salary from ${shortDay(term.effective_from)}`" @click="openTerms(term)" />
                    <Button icon="pi pi-trash" text size="small" severity="secondary" :aria-label="`Delete the salary from ${shortDay(term.effective_from)}`" @click="removeTerms(term)" />
                </span>
            </div>
            <p v-if="!data.terms.length" class="muted">Without a salary they are not in any payroll.</p>
        </section>

        <section class="part">
            <header><h3>Bank details</h3><Button v-if="manages" label="Edit" size="small" severity="secondary" aria-label="Edit bank details" @click="openAccount" /></header>
            <p class="account">{{ accountText }}</p>
        </section>

        <section class="part">
            <header><h3>Advances and loans</h3><Button v-if="manages && row.member && data.terms.length" label="Add" size="small" severity="secondary" aria-label="Add a loan" @click="openLoan" /></header>
            <div v-for="item in data.loans" :key="item.id" class="entry">
                <div>
                    <p>{{ labelOf(LOAN_KINDS, item.kind) }}, {{ payMoney(item.amount, item.currency) }}</p>
                    <p class="fine">{{ item.status === 'approved' ? `${payMoney(item.balance, item.currency)} left, ${payMoney(item.installment, item.currency)} each time` : item.reason || '' }}</p>
                </div>
                <UiState v-if="item.status !== 'approved'" :tone="REQUEST_STATUS[item.status]?.tone">{{ REQUEST_STATUS[item.status]?.label || 'Cancelled' }}</UiState>
                <Button v-if="manages && item.handed_over && item.balance" label="Paid back" size="small" severity="secondary" @click="openRepay(item)" />
            </div>
            <p v-if="!data.loans.length" class="muted">None.</p>
        </section>

        <section class="part">
            <header><h3>Deductions</h3><Button v-if="data.deductions.length > 3" :label="allDeductions ? 'Show fewer' : 'Show all'" link @click="allDeductions = !allDeductions" /></header>
            <div v-for="slip in allDeductions ? data.deductions : data.deductions.slice(0, 3)" :key="slip.ref" class="taken">
                <h4>{{ slip.name }}</h4>
                <dl><SlipRow v-for="line in slip.lines" :key="line.key" :line="line" :currency="slip.currency" /></dl>
            </div>
            <p v-if="!data.deductions.length" class="muted">None in a finished payroll.</p>
        </section>

        <section class="part">
            <header><h3>Payslips</h3></header>
            <div v-for="slip in data.payslips" :key="slip.ref" class="entry">
                <div><p>{{ slip.name }}</p><p class="fine">{{ slip.paid_on ? `Paid ${shortDay(slip.paid_on)}` : 'Not paid yet' }}</p></div>
                <span>{{ payMoney(slip.net, slip.currency) }}</span>
                <Button icon="pi pi-file-pdf" text size="small" severity="secondary" :aria-label="`Open the payslip of ${slip.name}`" @click="openPdf(slip)" />
            </div>
            <p v-if="!data.payslips.length" class="muted">None yet.</p>
        </section>

        <section v-if="manages && data.terms.length" class="part">
            <header><h3>Leaving</h3><Button label="Final settlement" size="small" severity="secondary" @click="openLeaving" /></header>
            <p class="muted">Their last pay in one statement: salary up to the last day, unused leave, end-of-service pay, and open loans and expenses.</p>
        </section>
    </div>

    <Dialog v-model:visible="termsOpen" modal :style="{ width: '34rem' }" class="smack-dialog" :header="`${row.user.name}'s salary`">
        <form class="form-stack" @submit.prevent="saveTerms">
            <div class="form-grid two">
                <div class="field"><label for="terms-from">From</label><DateField v-model="form.effective_from" input-id="terms-from" required /></div>
                <div class="field"><label for="terms-schedule">Schedule</label><Select v-model="form.pay_schedule_id" input-id="terms-schedule" :options="setup.schedules.filter((item) => item.active || item.id === form.pay_schedule_id)" option-label="name" option-value="id" fluid /></div>
                <div class="field"><label for="terms-basis">Paid</label><Select v-model="form.basis" input-id="terms-basis" :options="BASES" option-label="label" option-value="value" fluid /></div>
                <div class="field"><label for="terms-currency">Currency</label><Select v-model="form.currency" input-id="terms-currency" :options="allCurrencies" option-label="label" option-value="value" filter fluid /></div>
            </div>
            <div class="field"><label for="terms-amount">Basic pay {{ BASES.find((basis) => basis.value === form.basis).each }}</label><MoneyField v-model="form.amount" input-id="terms-amount" :currency="form.currency" /></div>

            <fieldset v-if="own.length" class="own">
                <legend>Pay items</legend>
                <div v-for="line in own" :key="line.item.id" class="own-row">
                    <ToggleSwitch v-model="line.on" :input-id="`own-${line.item.id}`" />
                    <label :for="`own-${line.item.id}`">{{ line.item.name }}<small>{{ itemSummary(line.item, setup.currency, setup.items) }}</small></label>
                    <MoneyField v-if="line.on && hasOwnAmount(line)" v-model="line.amount" :currency="form.currency" placeholder="As set up" :aria-label="`Own amount for ${line.item.name}`" />
                    <InputNumber v-else-if="line.on && line.item.method === 'percent'" v-model="line.percent" :min="0" :max="1000" :max-fraction-digits="3" suffix=" %" placeholder="As set up" :aria-label="`Own percentage for ${line.item.name}`" fluid />
                </div>
            </fieldset>

            <div class="switch-row">
                <div><strong id="terms-overtime">Earns overtime</strong><small>{{ setup.rules.overtime ? 'By the rules in Settings.' : 'Overtime is off for the company, in Settings.' }}</small></div>
                <ToggleSwitch v-model="form.earns_overtime" aria-labelledby="terms-overtime" />
            </div>
            <div class="switch-row">
                <div><strong id="terms-attendance">Pay follows attendance</strong><small>Off for someone who does not check in. Absence and lateness then take nothing off.</small></div>
                <ToggleSwitch v-model="form.follows_attendance" aria-labelledby="terms-attendance" />
            </div>
            <div class="field"><label for="terms-note">Note (optional)</label><InputText id="terms-note" v-model="form.note" maxlength="500" placeholder="Yearly raise" fluid /></div>
            <p v-if="data.terms.some((term) => term.effective_from === form.effective_from)" class="fine">This replaces the salary from {{ shortDay(form.effective_from) }}.</p>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="termsOpen = false" />
                <Button type="submit" label="Save salary" :disabled="!form.effective_from || !form.pay_schedule_id" :loading="busy === 'terms'" />
            </div>
        </form>
    </Dialog>

    <Dialog v-model:visible="accountOpen" modal :style="{ width: '30rem' }" class="smack-dialog" :header="`Where ${row.user.name} is paid`">
        <form class="form-stack" @submit.prevent="saveAccount">
            <UiSegment v-model="account.method" :options="PAY_METHODS" aria-label="How they are paid" />
            <template v-if="account.method === 'bank'">
                <div class="field"><label for="account-name">Account name</label><InputText id="account-name" v-model="account.account_name" maxlength="120" autocomplete="off" fluid /></div>
                <div class="field"><label for="account-number">Account number or IBAN</label><InputText id="account-number" v-model="account.account_number" maxlength="60" autocomplete="off" fluid /></div>
                <div class="form-grid two">
                    <div class="field"><label for="account-bank">Bank</label><InputText id="account-bank" v-model="account.bank" maxlength="120" autocomplete="off" fluid /></div>
                    <div class="field"><label for="account-swift">SWIFT or BIC</label><InputText id="account-swift" v-model="account.swift" maxlength="20" autocomplete="off" fluid /></div>
                </div>
                <div class="field"><label for="account-branch">Branch (optional)</label><InputText id="account-branch" v-model="account.branch" maxlength="120" autocomplete="off" fluid /></div>
            </template>
            <p class="settings-note"><i class="pi pi-shield" aria-hidden="true" /><span>Asked for by message or email? Call the person first. Whoever approves the next payroll is shown that this changed. A payroll that was already submitted keeps the details it had.</span></p>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="accountOpen = false" />
                <Button type="submit" label="Save" :loading="busy === 'account'" />
            </div>
        </form>
    </Dialog>

    <Dialog v-model:visible="loanOpen" modal :style="{ width: '28rem' }" class="smack-dialog" :header="`Add a loan for ${row.user.name}`">
        <form class="form-stack" @submit.prevent="saveLoan">
            <UiSegment v-model="loan.kind" :options="LOAN_KINDS" aria-label="Kind" />
            <div class="form-grid two">
                <div class="field"><label for="person-loan-amount">Amount</label><MoneyField v-model="loan.amount" input-id="person-loan-amount" :currency="current.currency" /></div>
                <div class="field"><label for="person-loan-parts">Installments</label><InputNumber v-model="loan.installments" input-id="person-loan-parts" :min="1" :max="setup.rules.loan_installments" show-buttons fluid /></div>
            </div>
            <div class="field"><label for="person-loan-reason">Reason (optional)</label><InputText id="person-loan-reason" v-model="loan.reason" maxlength="500" fluid /></div>
            <p class="fine">For a loan they already have, enter what is left of it, and choose “Handed over already” when it is approved.</p>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="loanOpen = false" />
                <Button type="submit" label="Add" :loading="busy === 'loan'" />
            </div>
        </form>
    </Dialog>

    <Dialog :visible="!!repaying" modal :style="{ width: '26rem' }" class="smack-dialog" header="Paid back outside of payroll" @update:visible="repaying = null">
        <form v-if="repaying" class="form-stack" @submit.prevent="saveRepay">
            <div class="field"><label for="repay-amount">Amount</label><MoneyField v-model="repayment.amount" input-id="repay-amount" :currency="repaying.currency" /></div>
            <div class="field"><label for="repay-day">On</label><DateField v-model="repayment.happened_on" input-id="repay-day" required /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="repaying = null" />
                <Button type="submit" label="Save" :loading="busy === 'repay'" />
            </div>
        </form>
    </Dialog>

    <Dialog v-model:visible="leaving" modal :style="{ width: '26rem' }" class="smack-dialog" header="Final settlement">
        <form class="form-stack" @submit.prevent="settle">
            <div class="field"><label for="last-day">Last working day</label><DateField v-model="lastDay" input-id="last-day" required /></div>
            <p class="fine">This makes a draft that you check first. It does not remove {{ row.user.name }} from the workspace.</p>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="leaving = false" />
                <Button type="submit" label="Make the draft" :loading="busy === 'settle'" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.part {
    padding: 14px var(--pay-side, 0px);
    border-top: 1px solid var(--line);
}

.failed { margin: 0 var(--pay-side, 0px); }

.part > header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-height: var(--control-sm);
    margin-bottom: 4px;
}

.part h3 { font-size: var(--type-base); }

.entry {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 7px 0;
}

.entry > div {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

.entry > .state { margin-top: 1px; }

.tools {
    display: flex;
    margin: -4px -8px 0 0;
}

.account { overflow-wrap: anywhere; }
.taken + .taken { margin-top: 10px; }

.taken h4 {
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

.taken dl { margin: 0; }

/* The pay items of one person, in the dialog of their salary. */
.own {
    margin: 0;
    padding: 0;
    border: 0;
}

.own legend {
    margin-bottom: 4px;
    padding: 0;
    color: var(--muted-strong);
    font-weight: 500;
}

.own-row {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) minmax(0, 9rem);
    align-items: center;
    gap: 10px;
    min-height: 48px;
    padding: 7px 0;
    border-top: 1px solid var(--line-soft);
}

.own-row small {
    display: block;
    color: var(--muted);
}

@media (max-width: 640px) {
    .own-row { grid-template-columns: auto minmax(0, 1fr); }
    .own-row > :nth-child(3) { grid-column: 2; }
}
</style>
