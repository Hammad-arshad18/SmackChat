<script setup>
/** Every gate pass an asset was on: what for, where to, with whom, and how it came back. */
import { computed } from 'vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiState from '@/components/ui/UiState.vue';
import { GONE, outcomeLabel, passReason, passStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { toneOf } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

defineProps({ passes: { type: Array, required: true } });
const office = useOfficeStore();
const today = computed(() => isoDateInZone(office.workspace.timezone));

/** How it went for this asset. Others on the same gate pass can still be out. */
function stateOf(pass) {
    if (!pass.outcome) {
        const { label, severity } = passStatus(pass, today.value);

        return { label, tone: toneOf(severity) };
    }

    return { label: outcomeLabel(pass.outcome, pass.reason), tone: { back: 'in', fixed: 'in', not_fixed: 'warn' }[pass.outcome] ?? 'off' };
}
function when(pass) {
    const left = `Left on ${shortDay(pass.issued_on)} with ${pass.carried_by}`;
    if (pass.settled_on) return `${left}, ${GONE.includes(pass.outcome) ? 'settled' : 'back'} on ${shortDay(pass.settled_on)}`;

    return pass.status === 'out' && pass.expected_on ? `${left}, expected back on ${shortDay(pass.expected_on)}` : left;
}
</script>

<template>
    <ul v-if="passes.length" class="track">
        <li v-for="pass in passes" :key="pass.ref">
            <div class="track-head">
                <strong><RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${pass.ref}`">{{ pass.number }}</RouterLink> {{ passReason(pass.reason) }}, {{ pass.destination }}</strong>
                <UiState :tone="stateOf(pass).tone">{{ stateOf(pass).label }}</UiState>
            </div>
            <p class="track-sub">{{ when(pass) }}. Made by {{ pass.issued_by }}<template v-if="pass.cost !== null">. Cost {{ payMoney(pass.cost, pass.currency) }}</template></p>
            <p v-if="pass.note" class="track-note">{{ pass.note }}</p>
            <p v-if="pass.outcome_note" class="track-note">{{ pass.outcome_note }}</p>
        </li>
    </ul>
    <UiEmpty v-else icon="pi pi-sign-out">It was never on a gate pass.</UiEmpty>
</template>
