<script setup>
/**
 * One payslip beside the list of a payroll: its lines, what to check, what was added or agreed on by
 * hand, and the hours behind it. The page does what the buttons ask for.
 */
import { computed } from 'vue';
import SlipLines from '@/components/payroll/SlipLines.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { shortDay } from '@/lib/employees';
import { ADJUSTMENT_STATUS, adjustmentTitle, changeText, payMoney, problemText } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone, minutesLabel } from '@/time';

const props = defineProps({
    slip: { type: Object, required: true },
    // It is a draft and the viewer prepares payroll.
    editable: { type: Boolean, default: false },
    // Approved or paid: nothing is checked any more.
    final: { type: Boolean, default: false },
    payable: { type: Boolean, default: false },
    // What is being saved right now.
    busy: { type: String, default: '' },
});
const emit = defineEmits(['close', 'status', 'agree', 'withdraw', 'remove', 'add', 'pdf', 'salary', 'pay']);
const office = useOfficeStore();

const statuses = [{ value: 'included', label: 'Pay' }, { value: 'held', label: 'Hold back' }, { value: 'left_out', label: 'Leave out' }];
const momentOf = (at) => shortDay(isoDateInZone(office.workspace.timezone, new Date(at)));
const waitsFor = (key) => props.slip.agreed.some((row) => row.line === key && row.status === 'waiting');
const canRemove = (row) => row.kind !== 'deduction' || !waitsFor(`entry-${row.id}`);
const time = computed(() => {
    const now = props.slip.time;
    if (!now) return [];
    const overtime = now.overtime.work + now.overtime.off + now.overtime.holiday;

    return [
        { label: 'Worked', value: minutesLabel(now.worked_minutes) },
        { label: 'Overtime', value: overtime ? minutesLabel(overtime) : '' },
        { label: 'Days in', value: (now.present_units + now.off_units) / 2 || '' },
        { label: 'Paid leave', value: now.paid_leave_units / 2 || '' },
        { label: 'Unpaid leave', value: now.unpaid_units / 2 || '' },
        { label: 'Absent', value: now.absent_units / 2 || '' },
        { label: 'Late', value: now.late_minutes ? minutesLabel(now.late_minutes) : '' },
    ];
});
</script>

<template>
    <UiPeek title="Payslip" @close="emit('close')">
        <div class="peek-part first">
            <div class="record-head"><PersonAvatar :person="slip.user" size="large" /><div><h2>{{ slip.user.name }}</h2><p v-if="slip.user.title">{{ slip.user.title }}</p></div></div>
            <UiNotice v-if="slip.problems.length && !final" :tone="slip.problems.some((problem) => problem.blocks) ? 'danger' : 'warn'" class="look">
                <p v-for="problem in slip.problems" :key="problem.code">{{ problemText(problem) }}</p>
            </UiNotice>
        </div>

        <SlipLines :slip="slip" :editable="editable" @agree="emit('agree', { line: $event, remove: false })">
            <UiSegment v-if="editable" size="sm" class="what" :model-value="slip.status" :options="statuses" :disabled="Boolean(busy)" aria-label="What to do with this payslip" @update:model-value="emit('status', $event)" />
            <p v-if="slip.paid_on" class="paid"><UiState tone="in">Paid {{ shortDay(slip.paid_on) }}<template v-if="slip.paid_reference">, {{ slip.paid_reference }}</template></UiState></p>
        </SlipLines>

        <div class="peek-part peek-actions">
            <Button v-if="payable" label="Mark as paid" severity="secondary" @click="emit('pay')" />
            <Button v-if="editable && slip.user.id" label="Add a line" severity="secondary" @click="emit('add')" />
            <Button label="Preview PDF" severity="secondary" @click="emit('pdf')" />
        </div>

        <section v-if="slip.changes.length" class="peek-part">
            <h3>Not like last time</h3>
            <p v-for="(change, index) in slip.changes" :key="index" class="note" :class="{ 'danger-text': change.own }">{{ changeText(change, slip.currency) }}</p>
        </section>

        <section v-if="slip.agreed.length" class="peek-part">
            <h3>Changes to deductions</h3>
            <div v-for="row in slip.agreed" :key="row.id" class="note">
                <p>{{ adjustmentTitle(row) }}</p>
                <p v-if="row.reason" class="fine">{{ row.reason }}</p>
                <p class="fine">Asked {{ momentOf(row.at) }}<template v-if="row.by"> by {{ row.by }}</template></p>
                <p v-if="row.decided_by && row.decided_by !== row.by" class="fine">{{ row.status === 'declined' ? 'Declined' : 'Approved' }} {{ momentOf(row.decided_at) }} by {{ row.decided_by }}{{ row.note ? `: ${row.note}` : '' }}</p>
                <p v-if="row.status !== 'approved'" class="state-line">
                    <UiState :tone="ADJUSTMENT_STATUS[row.status].tone">{{ ADJUSTMENT_STATUS[row.status].label }}</UiState>
                    <Button v-if="editable && row.status === 'waiting'" label="Take back" size="small" severity="secondary" :aria-label="`Take back the request for ${row.label}`" :loading="busy === `withdraw-${row.id}`" @click="emit('withdraw', row)" />
                </p>
            </div>
        </section>

        <section v-if="slip.entries.length" class="peek-part">
            <h3>Added by hand</h3>
            <div v-for="row in slip.entries" :key="row.id" class="note entry">
                <div>
                    <p>{{ row.label }}, {{ row.quantity ? `${row.quantity} units` : payMoney(row.kind === 'deduction' ? -row.amount : row.amount, slip.currency) }}</p>
                    <p class="fine">{{ [row.happened_on && `For ${shortDay(row.happened_on)}`, `added ${momentOf(row.at)}${row.by ? ` by ${row.by}` : ''}`].filter(Boolean).join(', ').replace(/^a/, 'A') }}</p>
                    <p v-if="row.note" class="fine">{{ row.note }}</p>
                </div>
                <Button v-if="editable && canRemove(row)" icon="pi pi-trash" text size="small" severity="secondary" :aria-label="`Remove ${row.label}`" :loading="busy === `entry-${row.id}`" @click="emit('remove', row)" />
            </div>
        </section>

        <section v-if="time.length" class="peek-part">
            <h3>Time in this period</h3>
            <UiFacts :items="time" />
        </section>
        <div v-if="slip.user.ref" class="peek-part"><button type="button" class="text-link" @click="emit('salary')">Salary and bank details<i class="pi pi-arrow-right" aria-hidden="true" /></button></div>
    </UiPeek>
</template>

<style scoped>
.look { margin-top: 14px; }
.what { margin-top: 12px; }
.paid { margin-top: 8px; }

.note {
    padding: 5px 0;
    overflow-wrap: anywhere;
}

.entry {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px;
}

.state-line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding-top: 4px;
}
</style>
