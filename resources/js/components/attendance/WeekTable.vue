<script setup>
/** The working week, a line for each day: whether the office is open, from when to when, and what is expected. */
import { minutesLabel, wallClockLabel } from '@/time';

defineProps({
    // Of the form, so the table follows while someone types.
    start: { type: String, default: '09:00' },
    end: { type: String, default: '17:00' },
    expected: { type: Number, default: 0 },
    // Someone who only reads it has no switches.
    disabled: { type: Boolean, default: false },
    // 1 for Monday to 7, by the company's clock.
    today: { type: Number, default: 0 },
    // Today is a holiday: open or not, nobody is expected.
    holiday: { type: String, default: '' },
});
const days = defineModel({ type: Array, required: true });

const NAMES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

function set(day, open) {
    days.value = [...days.value.filter((one) => one !== day), ...(open ? [day] : [])].sort((a, b) => a - b);
}
</script>

<template>
    <table class="plain-table" aria-label="Days the office is open">
        <thead><tr><th scope="col">Day</th><th v-if="!disabled" scope="col">Open</th><th scope="col">Hours</th><th scope="col" class="num expected">Expected</th></tr></thead>
        <tbody>
            <tr v-for="(name, index) in NAMES" :key="name" :class="{ today: today === index + 1, closed: !days.includes(index + 1) }">
                <th scope="row">{{ name }}<small v-if="today === index + 1">Today</small></th>
                <td v-if="!disabled"><ToggleSwitch :model-value="days.includes(index + 1)" :aria-label="`Open on ${name}`" @update:model-value="(open) => set(index + 1, open)" /></td>
                <td>{{ today === index + 1 && holiday ? holiday : days.includes(index + 1) ? `${wallClockLabel(start)} to ${wallClockLabel(end)}` : 'Closed' }}</td>
                <td class="num expected">{{ days.includes(index + 1) && !(today === index + 1 && holiday) ? minutesLabel(expected) : '' }}</td>
            </tr>
        </tbody>
    </table>
</template>

<style scoped>
.plain-table :is(th, td):first-child { padding-left: 16px; }
.plain-table :is(th, td):last-child { padding-right: 16px; }
.today > th { color: var(--ink); font-weight: 600; }
.today small { margin-left: 8px; color: var(--primary); font-size: var(--type-sm); font-weight: 500; }
td { white-space: nowrap; }
.closed > :is(th, td) { color: var(--muted); }

@media (max-width: 480px) {
    .expected { display: none; }
}
</style>
