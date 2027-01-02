<script setup>
/** The approval with its signature, or that it was declined, and what came after it. */
import { computed } from 'vue';
import UiTimeline from '@/components/ui/UiTimeline.vue';
import { payMoney } from '@/lib/payroll';
import { stampTime } from '@/lib/supplies';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({ supply: { type: Object, required: true } });
const office = useOfficeStore();
const at = (iso) => stampTime(iso, office.workspace.timezone);
const decision = computed(() => props.supply.decision);
/** What comes after an approval, done or not. */
const steps = computed(() => {
    const { money, issued, received, cashier, status } = props.supply;
    if (!decision.value?.approved || status === 'cancelled') return [];
    const line = (id, label, done) => ({ id, title: `${label}${done?.amount ? `: ${payMoney(done.amount, done.currency)}` : ''}`, text: done?.words, sub: done ? `${done.by}, ${at(done.at)}` : 'Not yet', open: !done, done: Boolean(done) });

    return [...(cashier ? [line('money', 'Money released', money)] : []), line('issued', 'Items issued', issued), line('received', 'Received', received)];
});
</script>

<template>
    <p v-if="!decision && supply.approver">Sent to {{ supply.approver }} for approval.</p>
    <p v-else-if="!decision" class="muted">Nobody decided on it.</p>
    <div v-else-if="decision.approved" class="signature">
        <small>Digitally approved by</small>
        <strong>{{ decision.by }}</strong>
        <span v-if="decision.title">{{ decision.title }}</span>
        <span>{{ at(decision.at) }}</span>
        <small class="code-line">Verification code <b>{{ decision.code }}</b></small>
    </div>
    <p v-else>Declined by {{ decision.by }}, {{ at(decision.at) }}</p>
    <p v-if="decision?.note" class="note">{{ decision.note }}</p>
    <UiTimeline v-if="steps.length" class="after" :items="steps" />
</template>

<style scoped>
.signature {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    padding: 12px 14px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    overflow-wrap: anywhere;
}

.signature strong { font-size: var(--type-md); }
.signature small { color: var(--muted); }
.signature b { color: var(--text); }

.code-line {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid var(--line-soft);
}

.note {
    margin-top: 10px;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.after { margin-top: 16px; }
</style>
