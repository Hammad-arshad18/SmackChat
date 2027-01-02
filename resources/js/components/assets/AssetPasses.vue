<script setup>
/** Every gate pass an asset was on: what for, where to, with whom, and how it came back. */
import { computed } from 'vue';
import { GONE, outcomeLabel, passReason, passStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

defineProps({ passes: { type: Array, required: true } });
const office = useOfficeStore();
const today = computed(() => isoDateInZone(office.workspace.timezone));

/** How it went for this asset. Others on the same gate pass can still be out. */
const stateOf = (pass) => (pass.outcome
    ? { label: outcomeLabel(pass.outcome, pass.reason), severity: { back: 'success', fixed: 'success', not_fixed: 'warn' }[pass.outcome] ?? 'secondary' }
    : passStatus(pass, today.value));

function when(pass) {
    const left = `Left on ${shortDay(pass.issued_on)} with ${pass.carried_by}`;
    if (pass.settled_on) return `${left}, ${GONE.includes(pass.outcome) ? 'settled' : 'back'} on ${shortDay(pass.settled_on)}`;

    return pass.status === 'out' && pass.expected_on ? `${left}, expected back on ${shortDay(pass.expected_on)}` : left;
}
</script>

<template>
    <ul v-if="passes.length" class="asset-list">
        <li v-for="pass in passes" :key="pass.ref">
            <div class="setting-copy">
                <strong><RouterLink :to="`/w/${office.slug}/assets/passes/${pass.ref}`">{{ pass.number }}</RouterLink> · {{ passReason(pass.reason) }}, {{ pass.destination }}</strong>
                <small>{{ when(pass) }}. Made by {{ pass.issued_by }}<template v-if="pass.cost !== null">. Cost {{ payMoney(pass.cost, pass.currency) }}</template></small>
                <small v-if="pass.note" class="asset-said">{{ pass.note }}</small>
                <small v-if="pass.outcome_note" class="asset-said">{{ pass.outcome_note }}</small>
            </div>
            <Tag :value="stateOf(pass).label" :severity="stateOf(pass).severity" />
        </li>
    </ul>
    <p v-else class="fine">It was never on a gate pass.</p>
</template>
