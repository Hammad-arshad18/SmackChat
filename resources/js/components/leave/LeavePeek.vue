<script setup>
/**
 * One request beside the list: the dates, how it was decided, and why it was asked for. Only the person,
 * whoever decides, the owner and admins get a request at all, so the reason is theirs to read.
 */
import { computed } from 'vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { daysLabel, LEAVE_STATUS, LEAVE_TONES, leaveDates, payLabel } from '@/lib/leave';

const props = defineProps({ request: { type: Object, required: true }, mine: { type: Boolean, default: false } });
defineEmits(['close', 'review', 'cancel']);
const facts = computed(() => {
    const row = props.request;

    return [
        { label: 'Dates', value: leaveDates(row.start_date, row.end_date, row.half) },
        row.can_decide && { label: 'Asks for', value: daysLabel(row.days).replace(/^h/, 'H') },
        row.can_decide && { label: 'Has left', value: row.available_days === null ? 'No limit' : daysLabel(row.available_days) },
        row.status === 'approved' && { label: 'Pay', value: payLabel(row.paid_days, row.unpaid_days).replace(/^h/, 'H') },
        { label: 'Decided by', value: row.decided_by },
    ];
});
</script>

<template>
    <UiPeek title="Leave request" @close="$emit('close')">
        <div class="peek-part first">
            <div class="record-head"><PersonAvatar :person="request.user" size="large" /><div><h2>{{ request.user.name }}</h2><p>{{ request.type }}</p></div></div>
        </div>
        <section class="peek-part">
            <UiFacts :items="facts"><div><dt>Status</dt><dd><UiState :tone="LEAVE_TONES[request.status]">{{ LEAVE_STATUS[request.status].label }}</UiState></dd></div></UiFacts>
        </section>
        <section v-if="request.reason" class="peek-part"><h3>Reason</h3><p class="said">{{ request.reason }}</p></section>
        <section v-if="request.note" class="peek-part"><h3>Note from {{ request.decided_by || 'the approver' }}</h3><p class="said">{{ request.note }}</p></section>
        <div v-if="request.can_decide || request.can_cancel" class="peek-part peek-actions">
            <Button v-if="request.can_decide" label="Review" severity="secondary" :aria-label="`Review ${request.user.name}, ${leaveDates(request.start_date, request.end_date, request.half)}`" @click="$emit('review')" />
            <Button v-if="request.can_cancel && (mine || request.status === 'approved')" :label="request.status === 'pending' ? 'Withdraw' : 'Cancel leave'" severity="secondary" @click="$emit('cancel')" />
        </div>
    </UiPeek>
</template>

<style scoped>
.said {
    line-height: 1.5;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
