<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import MoneyField from '@/components/MoneyField.vue';
import SlipLines from '@/components/payroll/SlipLines.vue';
import { currencies, labelOf, LOAN_KINDS, payMoney, REQUEST_STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';
import { shortDay } from '@/lib/employees';

/** One's own pay: payslips, and asking for an advance or money back. */
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
/** An iPhone's HEIC photo of a receipt is kept as a JPEG. */
async function pickReceipt(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    claim.receipt = file || null;
}
const confirm = useConfirm();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);
const allCurrencies = currencies();

const quiet = () => load(true);
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load(silent = false) {
    try {
        data.value = (await api.get(`${base.value}/mine`)).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
        else if (!silent) toast.add({ severity: 'error', summary: 'Payroll', detail: errorText(error), life: 4000 });
    }
}

async function act(key, action, done) {
    busy.value = key;
    try {
        await action();
        toast.add({ severity: 'success', summary: 'Payroll', detail: done, life: 2600 });
        await load(true);

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Payroll', detail: errorText(error), life: 5000 });

        return false;
    } finally {
        busy.value = '';
    }
}

/* ---- payslips ---- */

const slip = ref(null);
async function openSlip(row) {
    busy.value = `slip-${row.ref}`;
    try {
        slip.value = (await api.get(`${base.value}/payslips/${row.ref}`)).data.payslip;
        row.seen = true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Payslip', detail: errorText(error), life: 4000 });
    } finally {
        busy.value = '';
    }
}
function openPdf(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/payslips/${row.ref}/pdf`, name: `Payslip ${row.name}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });
}

/* ---- an advance or a loan ---- */

const loanOpen = ref(false);
const loan = reactive({ kind: 'advance', amount: null, installments: 1, reason: '' });
function openLoan() {
    Object.assign(loan, { kind: 'advance', amount: null, installments: 1, reason: '' });
    loanOpen.value = true;
}
const eachTime = computed(() => (loan.amount && loan.installments > 1 ? `${payMoney(Math.ceil(loan.amount / loan.installments), data.value.currency)} from each payslip.` : 'Taken back from the payslip after it.'));
async function sendLoan() {
    if (await act('loan', () => api.post(`${base.value}/loans`, { ...loan, reason: loan.reason.trim() || null }), 'Your request is sent.')) loanOpen.value = false;
}
function cancelLoan(row) {
    confirm.require({
        header: 'Withdraw this request?',
        message: `Your request for ${payMoney(row.amount, row.currency)} will not be decided on.`,
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Withdraw', severity: 'danger' },
        accept: () => act(`loan-${row.id}`, () => api.post(`${base.value}/loans/${row.id}/cancel`), 'The request is withdrawn.'),
    });
}
const loanDetail = (row) => [
    row.status === 'approved' && row.handed_over ? (row.balance ? `${payMoney(row.balance, row.currency)} left` : 'All returned') : '',
    row.status === 'approved' && !row.handed_over ? 'Comes with your next payslip' : '',
    row.installments > 1 ? `${row.installments} installments` : '',
    row.note ? `${row.decided_by || 'Answer'}: ${row.note}` : row.reason,
].filter(Boolean).join(' · ');

/* ---- an expense ---- */

const claimOpen = ref(false);
const claim = reactive({ category: '', spent_on: '', currency: '', amount: null, description: '', receipt: null });
const receiptInput = ref(null);
function openClaim() {
    Object.assign(claim, { category: data.value.expense_categories[0], spent_on: isoDateInZone(office.workspace.timezone), currency: data.value.currency, amount: null, description: '', receipt: null });
    claimOpen.value = true;
}
async function sendClaim() {
    const body = new FormData();
    Object.entries(claim).forEach(([key, value]) => { if (value !== null && value !== '') body.append(key, value); });
    if (await act('claim', () => api.post(`${base.value}/expenses`, body), 'Your expense is sent.')) claimOpen.value = false;
}
function withdrawClaim(row) {
    confirm.require({
        header: 'Delete this expense?',
        message: 'The receipt is deleted with it.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => act(`claim-${row.id}`, () => api.delete(`${base.value}/expenses/${row.id}`), 'The expense is deleted.'),
    });
}
function openReceipt(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/expenses/${row.id}/receipt`, name: `Receipt.${row.receipt.extension}`, extension: row.receipt.extension, kind: row.receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load()" /></section>
    <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />
    <div v-else class="pay-mine">
        <section class="panel">
            <header class="card-head"><div><p class="card-kicker">You</p><h2>Your payslips</h2></div></header>
            <ul v-if="data.payslips.length" class="leave-list">
                <li v-for="row in data.payslips" :key="row.ref">
                    <div class="setting-copy">
                        <strong>{{ row.name }} <Tag v-if="!row.seen" value="New" severity="info" /></strong>
                        <small>{{ row.paid_on ? `Paid ${shortDay(row.paid_on)}` : `Payday ${shortDay(row.pay_on)}` }}</small>
                    </div>
                    <strong class="pay-amount">{{ payMoney(row.net, row.currency) }}</strong>
                    <Button label="Open" size="small" severity="secondary" outlined :aria-label="`Open the payslip of ${row.name}`" :loading="busy === `slip-${row.ref}`" @click="openSlip(row)" />
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-wallet" /><p>No payslips yet. You get a notification when one is ready.</p></div>
        </section>

        <section v-if="data.can_claim || data.expenses.length" class="panel">
            <header class="card-head">
                <div><p class="card-kicker">Money back</p><h2>Expenses</h2></div>
                <Button v-if="data.can_claim" label="Add expense" icon="pi pi-plus" size="small" @click="openClaim" />
            </header>
            <ul v-if="data.expenses.length" class="leave-list">
                <li v-for="row in data.expenses" :key="row.id">
                    <div class="setting-copy">
                        <strong>{{ row.category }}</strong>
                        <small>{{ [shortDay(row.spent_on), row.note ? `${row.decided_by}: ${row.note}` : row.description].filter(Boolean).join(' · ') }}</small>
                    </div>
                    <strong class="pay-amount">{{ payMoney(row.amount, row.currency) }}</strong>
                    <Tag :value="REQUEST_STATUS[row.status].label" :severity="REQUEST_STATUS[row.status].severity" />
                    <Button v-if="row.receipt" icon="pi pi-paperclip" size="small" severity="secondary" text rounded aria-label="Open the receipt" @click="openReceipt(row)" />
                    <Button v-if="row.status === 'pending'" icon="pi pi-trash" size="small" severity="secondary" text rounded :aria-label="`Delete ${row.category}`" @click="withdrawClaim(row)" />
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-receipt" /><p>Paid for something for the company? Send it with the receipt and get it back with your next payslip.</p></div>
        </section>

        <section v-if="data.can_ask || data.loans.length" class="panel">
            <header class="card-head">
                <div><p class="card-kicker">Ahead of payday</p><h2>Advances and loans</h2></div>
                <Button v-if="data.can_ask" label="Ask" icon="pi pi-plus" size="small" aria-label="Ask for an advance or a loan" @click="openLoan" />
            </header>
            <ul v-if="data.loans.length" class="leave-list">
                <li v-for="row in data.loans" :key="row.id">
                    <div class="setting-copy"><strong>{{ labelOf(LOAN_KINDS, row.kind) }}</strong><small>{{ loanDetail(row) }}</small></div>
                    <strong class="pay-amount">{{ payMoney(row.amount, row.currency) }}</strong>
                    <Tag :value="REQUEST_STATUS[row.status].label" :severity="REQUEST_STATUS[row.status].severity" />
                    <Button v-if="row.status === 'pending'" label="Withdraw" size="small" severity="secondary" text @click="cancelLoan(row)" />
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-money-bill" /><p>Nothing open.</p></div>
        </section>

        <Dialog :visible="!!slip" modal :style="{ width: '34rem' }" class="smack-dialog" :header="slip ? `Payslip ${slip.name}` : ''" @update:visible="slip = null">
            <SlipLines v-if="slip" :slip="slip" />
            <template #footer>
                <Button label="Open as PDF" icon="pi pi-file-pdf" severity="secondary" outlined @click="openPdf(slip)" />
                <Button label="Close" @click="slip = null" />
            </template>
        </Dialog>

        <Dialog v-model:visible="loanOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Ask for money ahead of payday">
            <form class="form-stack" @submit.prevent="sendLoan">
                <SelectButton v-model="loan.kind" :options="LOAN_KINDS" option-label="label" option-value="value" :allow-empty="false" aria-label="Kind" />
                <div class="form-grid two">
                    <div class="field"><label for="loan-amount">Amount</label><MoneyField v-model="loan.amount" input-id="loan-amount" :currency="data.currency" /></div>
                    <div class="field"><label for="loan-installments">Give back in</label><InputNumber v-model="loan.installments" input-id="loan-installments" :min="1" :max="data.loan_installments" :suffix="loan.installments === 1 ? ' part' : ' parts'" show-buttons fluid /></div>
                </div>
                <p class="fine">{{ eachTime }}<template v-if="data.loan_max"> At most {{ payMoney(data.loan_max, data.currency) }}.</template></p>
                <div class="field"><label for="loan-reason">Reason (optional)</label><Textarea id="loan-reason" v-model="loan.reason" rows="2" maxlength="500" auto-resize fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="loanOpen = false" />
                    <Button type="submit" label="Send request" :loading="busy === 'loan'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="claimOpen" modal :style="{ width: '30rem' }" class="smack-dialog" header="Add an expense">
            <form class="form-stack" @submit.prevent="sendClaim">
                <div class="form-grid two">
                    <div class="field"><label for="claim-category">Category</label><Select v-model="claim.category" input-id="claim-category" :options="data.expense_categories" fluid /></div>
                    <div class="field"><label for="claim-date">Date</label><DateField v-model="claim.spent_on" input-id="claim-date" required /></div>
                    <div class="field"><label for="claim-amount">Amount</label><MoneyField v-model="claim.amount" input-id="claim-amount" :currency="claim.currency" /></div>
                    <div class="field"><label for="claim-currency">Currency</label><Select v-model="claim.currency" input-id="claim-currency" :options="allCurrencies" option-label="label" option-value="value" filter fluid /></div>
                </div>
                <div class="field"><label for="claim-description">What for (optional)</label><InputText id="claim-description" v-model="claim.description" maxlength="500" placeholder="Taxi to the client" fluid /></div>
                <div class="field">
                    <span class="form-label">Receipt{{ data.receipt_required ? '' : ' (optional)' }}</span>
                    <input ref="receiptInput" type="file" :accept="`.pdf,.jpg,.jpeg,.png,.webp,${HEIC_ACCEPT}`" aria-label="Receipt" hidden @change="pickReceipt">
                    <div class="receipt-pick">
                        <Button :label="claim.receipt ? 'Choose another' : 'Add photo or PDF'" icon="pi pi-camera" size="small" severity="secondary" outlined type="button" @click="receiptInput?.click()" />
                        <span v-if="claim.receipt" class="fine">{{ claim.receipt.name }}</span>
                    </div>
                </div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="claimOpen = false" />
                    <Button type="submit" label="Send expense" :disabled="data.receipt_required && !claim.receipt" :loading="busy === 'claim'" />
                </div>
            </form>
        </Dialog>
    </div>
</template>
