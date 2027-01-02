<script setup>
/**
 * What there is to know of one request, in the parts of a side panel: an item of `GET /approvals`, or a
 * loan or an expense of the Payroll page as `{ kind, data }`. It shows only what the server sent, so a
 * reason is here for whoever may read it.
 */
import { computed } from 'vue';
import DeductionDays from '@/components/payroll/DeductionDays.vue';
import SupplyItems from '@/components/supplies/SupplyItems.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { categoryLabel, documentPreview } from '@/lib/documents';
import { shortDay } from '@/lib/employees';
import { sizeLabel } from '@/lib/files';
import { daysLabel, leaveDates } from '@/lib/leave';
import { labelOf, LOAN_KINDS, payMoney, periodText } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';

const props = defineProps({
    item: { type: Object, required: true },
    // Waiting, or as what it was decided: the words of the list.
    state: { type: String, default: '' },
});
const office = useOfficeStore();
const ui = useUiStore();
const data = computed(() => props.item.data);

const dayOf = (iso) => (iso ? shortDay(isoDateInZone(office.workspace.timezone, new Date(iso))) : '');
const days = (count) => (count ? daysLabel(count) : '');
const money = (amount) => (amount === null || amount === undefined ? '' : payMoney(amount, data.value.currency));

const FACTS = {
    leave: (row) => [
        { label: 'Type', value: row.type },
        { label: 'Dates', value: leaveDates(row.start_date, row.end_date, row.half) },
        { label: 'Asks for', value: row.days === undefined ? '' : daysLabel(row.days) },
        { label: 'Has left', value: row.available_days === undefined ? '' : row.available_days === null ? 'No limit' : daysLabel(row.available_days) },
        { label: 'Over the quota', value: days(row.over_days) },
        { label: 'Paid', value: days(row.paid_days) },
        { label: 'Unpaid', value: days(row.unpaid_days) },
        { label: 'Reason', value: row.reason },
        { label: 'Note', value: row.note },
    ],
    loan: (row) => [
        { label: 'Amount', value: money(row.amount) },
        { label: 'Given back', value: row.installments > 1 ? `In ${row.installments} installments of ${money(row.installment)}` : 'In one go' },
        { label: 'Taken back from', value: shortDay(row.starts_on) },
        { label: 'Still open', value: row.status === 'approved' ? (row.balance ? money(row.balance) : 'Nothing, all returned') : '' },
        { label: 'Reason', value: row.reason },
        { label: 'Asked', value: dayOf(row.asked_at) },
        { label: 'Decided by', value: row.decided_by },
        { label: 'Note', value: row.note },
    ],
    expense: (row) => [
        { label: 'Category', value: row.category },
        { label: 'Amount', value: money(row.amount) },
        { label: 'Date', value: shortDay(row.spent_on) },
        { label: 'What for', value: row.description },
        { label: 'Asked', value: dayOf(row.asked_at) },
        { label: 'Decided by', value: row.decided_by },
        { label: 'Note', value: row.note },
    ],
    deduction: (row) => [
        { label: 'Payroll', value: row.payroll },
        { label: 'Deduction', value: row.label },
        { label: 'Worked out from', value: row.days.length ? '' : row.how },
        { label: 'By the rules', value: row.was === null ? 'Not there any more' : money(row.was) },
        { label: 'Taken now', value: row.taken === row.was ? '' : money(row.taken) },
        { label: 'If you approve', value: row.status === 'waiting' ? (row.removes ? 'Removed' : money(row.amount)) : '' },
        { label: 'Asked for', value: row.status === 'waiting' ? '' : row.removes ? 'To remove it' : money(row.amount) },
        { label: 'Reason', value: row.reason },
        { label: 'Asked by', value: row.asked_by },
        { label: 'Note', value: row.note },
    ],
    payroll: (row) => [
        { label: 'Period', value: periodText(row, true) },
        { label: 'Payday', value: shortDay(row.pay_on) },
        { label: 'People', value: row.people },
        { label: 'Net pay', value: row.totals ? money(row.totals.net) : 'Needs a rate' },
        { label: 'Gross pay', value: row.totals && money(row.totals.gross) },
        { label: 'Company cost', value: row.totals && money(row.totals.cost) },
        { label: 'Submitted by', value: row.submitted_by },
    ],
    supplies: (row) => [
        { label: 'Number', value: row.number },
        { label: 'Department', value: row.department },
        { label: 'Asked', value: shortDay(row.requested_on) },
        { label: 'Approved by', value: row.decision?.approved ? row.decision.by : '' },
        { label: 'Declined by', value: row.decision && !row.decision.approved ? row.decision.by : '' },
        { label: 'Note', value: row.decision?.note },
        { label: 'Money', value: row.money ? `${payMoney(row.money.amount, row.money.currency)}, released by ${row.money.by}` : '' },
        { label: 'Issued', value: row.issued ? `${dayOf(row.issued.at)} by ${row.issued.by}` : '' },
    ],
    letter: (row) => [
        { label: 'Letter', value: row.name },
        { label: 'For', value: row.addressed_to },
        { label: 'What for', value: row.purpose },
        { label: 'Number', value: row.number },
        { label: 'Asked', value: dayOf(row.asked_at) },
        { label: 'Signed by', value: row.signed_by },
        { label: 'Note', value: row.decision_note },
    ],
    document: (row) => [
        { label: 'Document', value: row.name },
        { label: 'Kind', value: categoryLabel(row.category) },
        { label: 'File', value: `${row.extension.toUpperCase()}, ${sizeLabel(row.size)}` },
        { label: 'Expires', value: row.expires_on ? shortDay(row.expires_on) : 'No date' },
        { label: 'Added by', value: row.uploaded_by || 'Someone who left' },
        { label: 'Added', value: dayOf(row.uploaded_at) },
    ],
};
const facts = computed(() => [...FACTS[props.item.kind](data.value), { label: 'State', value: props.state }]);

function openReceipt() {
    const { id, receipt } = data.value;
    ui.openMediaPreview({ items: [{ private: true, path: `/workspaces/${office.slug}/payroll/expenses/${id}/receipt`, name: `Receipt.${receipt.extension}`, extension: receipt.extension, kind: receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
const openDocument = () => ui.openMediaPreview({ items: [documentPreview(`/workspaces/${office.slug}/employees/${data.value.user.id}`, data.value)], index: 0 });
</script>

<template>
    <section class="peek-part">
        <UiFacts :items="facts" />
        <UiNotice v-if="data.worked_days" tone="warn">They have worked on {{ daysLabel(data.worked_days) }} of this. Those hours become overtime.</UiNotice>
        <p v-if="item.kind === 'deduction' && data.loan" class="fine">What is not taken stays on the loan.</p>
        <template v-if="item.kind === 'expense'">
            <Button v-if="data.receipt" label="Open the receipt" icon="pi pi-paperclip" severity="secondary" @click="openReceipt" />
            <p v-else class="fine">There is no receipt.</p>
        </template>
        <Button v-if="item.kind === 'document' && data.can.open" label="Open the document" icon="pi pi-file" severity="secondary" @click="openDocument" />
    </section>
    <section v-if="item.kind === 'deduction' && data.days.length" class="peek-part"><h3>Days</h3><DeductionDays :line="data" opened /></section>
    <section v-if="item.kind === 'supplies'" class="peek-part"><h3>Items</h3><SupplyItems :items="data.items" /></section>
</template>

<style scoped>
.peek-part > :is(.notice, .p-button, .fine) { margin-top: 8px; }
.peek-part :deep(.state) { white-space: nowrap; }
</style>
