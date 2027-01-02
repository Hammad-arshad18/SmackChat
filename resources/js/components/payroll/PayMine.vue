<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import MoneyField from '@/components/MoneyField.vue';
import SlipLines from '@/components/payroll/SlipLines.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { currencies, labelOf, LOAN_KINDS, payMoney, REQUEST_STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';
import { shortDay } from '@/lib/employees';

/** One's own pay: the last payslip and the ones before it, and asking for an advance or money back. */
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

const last = computed(() => data.value.payslips[0]);
const earlier = computed(() => data.value.payslips.slice(1));
const when = (row) => (row.paid_on ? `Paid ${shortDay(row.paid_on)}` : `Payday ${shortDay(row.pay_on)}`);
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
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Withdraw', severity: 'danger' },
        accept: () => act(`loan-${row.id}`, () => api.post(`${base.value}/loans/${row.id}/cancel`), 'The request is withdrawn.'),
    });
}
const loanDetail = (row) => [
    row.status === 'approved' && row.handed_over ? (row.balance ? `${payMoney(row.balance, row.currency)} left` : 'All returned') : '',
    row.status === 'approved' && !row.handed_over ? 'Comes with your next payslip' : '',
    row.installments > 1 ? `${row.installments} installments` : '',
    row.note ? `${row.decided_by || 'Answer'}: ${row.note}` : row.reason,
].filter(Boolean).join(', ');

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
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => act(`claim-${row.id}`, () => api.delete(`${base.value}/expenses/${row.id}`), 'The expense is deleted.'),
    });
}
function openReceipt(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/expenses/${row.id}/receipt`, name: `Receipt.${row.receipt.extension}`, extension: row.receipt.extension, kind: row.receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
</script>

<template>
    <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load()" /></template></UiNotice>
    <Skeleton v-else-if="!data" height="16rem" />
    <div v-else class="mine-pay">
        <Teleport to="#pay-do" defer>
            <Button v-if="data.can_ask" label="Ask for an advance" severity="secondary" aria-label="Ask for an advance or a loan" @click="openLoan" />
            <Button v-if="data.can_claim" label="Add an expense" icon="pi pi-plus" @click="openClaim" />
        </Teleport>

        <UiPanel v-if="last" class="last">
            <div class="last-pay">
                <p class="muted">{{ last.name }}</p>
                <p class="net">{{ payMoney(last.net, last.currency) }}</p>
                <p class="muted">Net pay, gross {{ payMoney(last.gross, last.currency) }}</p>
            </div>
            <div class="last-do">
                <UiState :tone="last.paid_on ? 'in' : 'off'">{{ when(last) }}</UiState>
                <Tag v-if="!last.seen" value="New" severity="info" />
                <Button label="Open payslip" severity="secondary" :aria-label="`Open the payslip of ${last.name}`" :loading="busy === `slip-${last.ref}`" @click="openSlip(last)" />
                <Button icon="pi pi-file-pdf" text severity="secondary" :aria-label="`Open the payslip of ${last.name} as PDF`" v-tooltip.bottom="'Open as PDF'" @click="openPdf(last)" />
            </div>
        </UiPanel>
        <UiPanel v-else flush title="Payslips"><UiEmpty icon="pi pi-wallet">No payslips yet. You get a notification when one is ready.</UiEmpty></UiPanel>

        <UiPanel v-if="earlier.length" flush title="Earlier payslips">
            <DataTable :value="earlier" data-key="ref" paginator :rows="12" :always-show-paginator="false" size="small" class="opens" :row-class="(row) => ({ 'is-open': row.ref === slip?.ref })" @row-click="openSlip($event.data)">
                <Column header="Payslip"><template #body="{ data: row }"><button type="button" class="who" :aria-label="`Open the payslip of ${row.name}`" @click.stop="openSlip(row)"><span>{{ row.name }}<small class="small-paid">{{ when(row) }}</small></span><Tag v-if="!row.seen" value="New" severity="info" /></button></template></Column>
                <Column header="Paid" class="paid"><template #body="{ data: row }"><span class="muted">{{ row.paid_on ? shortDay(row.paid_on) : `Payday ${shortDay(row.pay_on)}` }}</span></template></Column>
                <Column header="Net pay" class="num" header-class="num"><template #body="{ data: row }">{{ payMoney(row.net, row.currency) }}</template></Column>
            </DataTable>
        </UiPanel>

        <UiPanel v-if="data.can_claim || data.expenses.length" flush title="Expenses">
            <div v-if="data.expenses.length" class="rows">
                <div v-for="row in data.expenses" :key="row.id" class="ask">
                    <span class="two-lines"><strong>{{ row.category }}</strong><small>{{ [shortDay(row.spent_on), row.note ? `${row.decided_by}: ${row.note}` : row.description].filter(Boolean).join(', ') }}</small></span>
                    <Button v-if="row.receipt" icon="pi pi-paperclip" size="small" severity="secondary" text aria-label="Open the receipt" @click="openReceipt(row)" />
                    <Button v-if="row.status === 'pending'" icon="pi pi-trash" size="small" severity="secondary" text :aria-label="`Delete ${row.category}`" @click="withdrawClaim(row)" />
                    <UiState :tone="REQUEST_STATUS[row.status].tone">{{ REQUEST_STATUS[row.status].label }}</UiState>
                    <span class="sum">{{ payMoney(row.amount, row.currency) }}</span>
                </div>
            </div>
            <UiEmpty v-else icon="pi pi-receipt">Paid for something for the company? Send it with the receipt and get it back with your next payslip.</UiEmpty>
        </UiPanel>

        <UiPanel v-if="data.can_ask || data.loans.length" flush title="Advances and loans">
            <div v-if="data.loans.length" class="rows">
                <div v-for="row in data.loans" :key="row.id" class="ask">
                    <span class="two-lines"><strong>{{ labelOf(LOAN_KINDS, row.kind) }}</strong><small>{{ loanDetail(row) }}</small></span>
                    <Button v-if="row.status === 'pending'" label="Withdraw" size="small" severity="secondary" @click="cancelLoan(row)" />
                    <UiState :tone="REQUEST_STATUS[row.status].tone">{{ REQUEST_STATUS[row.status].label }}</UiState>
                    <span class="sum">{{ payMoney(row.amount, row.currency) }}</span>
                </div>
            </div>
            <UiEmpty v-else icon="pi pi-money-bill">Nothing open.</UiEmpty>
        </UiPanel>
    </div>

    <Teleport v-if="slip" to="#pay-peek" defer>
        <UiPeek :key="slip.ref" title="Payslip" @close="slip = null">
            <div class="peek-part first"><div class="record-head"><div><h2>{{ slip.name }}</h2><p>{{ when(slip) }}</p></div></div></div>
            <SlipLines :slip="slip" />
            <div class="peek-part peek-actions"><Button label="Open as PDF" icon="pi pi-file-pdf" severity="secondary" @click="openPdf(slip)" /></div>
        </UiPeek>
    </Teleport>

    <Dialog v-model:visible="loanOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Ask for money ahead of payday">
        <form class="form-stack" @submit.prevent="sendLoan">
            <UiSegment v-model="loan.kind" :options="LOAN_KINDS" aria-label="Kind" />
            <div class="form-grid two">
                <div class="field"><label for="loan-amount">Amount</label><MoneyField v-model="loan.amount" input-id="loan-amount" :currency="data.currency" /></div>
                <div class="field"><label for="loan-installments">Give back in</label><InputNumber v-model="loan.installments" input-id="loan-installments" :min="1" :max="data.loan_installments" :suffix="loan.installments === 1 ? ' part' : ' parts'" show-buttons fluid /></div>
            </div>
            <p class="fine">{{ eachTime }}<template v-if="data.loan_max"> At most {{ payMoney(data.loan_max, data.currency) }}.</template></p>
            <div class="field"><label for="loan-reason">Reason (optional)</label><Textarea id="loan-reason" v-model="loan.reason" rows="2" maxlength="500" auto-resize fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="loanOpen = false" />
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
                <div class="pick-receipt">
                    <Button :label="claim.receipt ? 'Choose another' : 'Add photo or PDF'" icon="pi pi-camera" severity="secondary" type="button" @click="receiptInput?.click()" />
                    <span v-if="claim.receipt" class="fine">{{ claim.receipt.name }}</span>
                </div>
            </div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="claimOpen = false" />
                <Button type="submit" label="Send expense" :disabled="data.receipt_required && !claim.receipt" :loading="busy === 'claim'" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.mine-pay {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
    max-width: 928px;
    padding: 2px var(--edge) 0;
}

.last {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px 24px;
    padding: 18px 20px;
}

.net {
    color: var(--ink);
    font-size: var(--type-3xl);
    font-weight: 600;
    line-height: 1.3;
    letter-spacing: -0.02em;
}

.last-do {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.last-do .state { margin-right: 8px; }

.mine-pay :deep(.p-datatable.p-component :is(th, td):first-child) { padding-left: 16px; }
.mine-pay :deep(.p-datatable.p-component :is(th, td):last-child) { padding-right: 16px; }

.ask {
    display: flex;
    align-items: center;
    gap: 8px 10px;
    padding: 9px 16px;
}

.ask .state { min-width: 82px; }

.sum {
    flex: none;
    min-width: 108px;
    text-align: right;
}

.pick-receipt {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.small-paid {
    display: none;
    color: var(--muted);
}

@media (max-width: 640px) {
    .last-do .state { flex: 1 0 100%; }
    .mine-pay :deep(.paid) { display: none; }
    .small-paid { display: block; }
    .ask { flex-wrap: wrap; }
    .ask .two-lines { flex: 1 0 100%; }
    .ask .two-lines small { white-space: normal; }
    .sum { min-width: 0; margin-left: auto; }
}
</style>
