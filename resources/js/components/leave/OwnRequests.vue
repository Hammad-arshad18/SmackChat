<script setup>
/** Someone's own requests as a table: the dates, what was asked for, and how far each one is. */
import UiState from '@/components/ui/UiState.vue';
import { daysLabel, LEAVE_STATUS, LEAVE_TONES, leaveDates, leaveProgress, payLabel } from '@/lib/leave';

const props = defineProps({
    // As the API has them.
    rows: { type: Array, required: true },
    // The company's date.
    today: { type: String, required: true },
    // The name of whoever decides.
    approver: { type: String, default: '' },
    // The one that is open beside the list.
    openId: { type: Number, default: null },
});
defineEmits(['open', 'cancel']);
const dates = (row) => leaveDates(row.start_date, row.end_date, row.half);
/** The dates have no year on them. */
const yearOf = (row) => (row.start_date.slice(0, 4) === props.today.slice(0, 4) ? '' : row.start_date.slice(0, 4));
const pay = (row) => (row.status === 'approved' ? payLabel(row.paid_days, row.unpaid_days).replace(/^h/, 'H') : '');
</script>

<template>
    <div class="table-wrap">
        <DataTable :value="rows" data-key="id" class="opens" :row-class="(row) => ({ 'is-open': row.id === openId })" @row-click="$emit('open', $event.data.id)">
            <Column header="Dates"><template #body="{ data: row }"><button type="button" class="who" :aria-label="`${row.type}, ${dates(row)}`" @click.stop="$emit('open', row.id)"><span class="two-lines"><strong>{{ dates(row) }} <span v-if="yearOf(row)" class="year">{{ yearOf(row) }}</span></strong><small class="narrow">{{ row.type }}, {{ daysLabel(row.days) }}</small></span></button></template></Column>
            <Column field="type" header="Type" class="roomy" header-class="roomy" />
            <Column header="Days" class="num roomy" header-class="num roomy"><template #body="{ data: row }">{{ row.days }}</template></Column>
            <Column header="Pay" class="roomy" header-class="roomy"><template #body="{ data: row }">{{ pay(row) }}</template></Column>
            <Column header="Status"><template #body="{ data: row }"><span class="two-lines"><UiState :tone="LEAVE_TONES[row.status]">{{ LEAVE_STATUS[row.status].label }}</UiState><small>{{ leaveProgress(row, today, approver) }}</small></span></template></Column>
            <Column header="" class="num roomy" header-class="roomy"><template #body="{ data: row }"><Button v-if="row.can_cancel" :aria-label="`${row.status === 'pending' ? 'Withdraw' : 'Cancel'} ${dates(row)}`" :label="row.status === 'pending' ? 'Withdraw' : 'Cancel'" size="small" severity="secondary" @click.stop="$emit('cancel', row)" /></template></Column>
        </DataTable>
    </div>
</template>

<style scoped>
.narrow { display: none; }
.year { color: var(--muted); font-weight: 400; }

@media (max-width: 700px) {
    :deep(.roomy) { display: none; }
    .who:has(.two-lines) { min-width: 132px; }
    .narrow { display: block; }
}
</style>
