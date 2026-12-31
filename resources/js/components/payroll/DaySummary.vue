<script setup>
import { computed } from 'vue';
import { DAYS_INLINE, dayRows, daySummary } from '@/lib/payroll';

/** How many days a deduction is for. A few are named right here; more open below. */
const props = defineProps({ line: { type: Object, required: true } });
const open = defineModel('open', { type: Boolean, default: false });
const rows = computed(() => dayRows(props.line));
const few = computed(() => rows.value.map((row) => (row.amount ? `${row.date} (${row.amount.toLowerCase()})` : row.date)).join(', '));
</script>

<template>
    <small v-if="!rows.length">{{ line.how }}</small>
    <small v-else-if="rows.length <= DAYS_INLINE">{{ few }}</small>
    <button v-else type="button" class="toggle" :aria-expanded="open" :aria-label="`${daySummary(line)}. ${open ? 'Hide' : 'Show'} the dates of ${line.label}`" @click="open = !open">
        {{ daySummary(line) }}<i class="pi pi-chevron-down" aria-hidden="true" />
    </button>
</template>

<style scoped>
small {
    display: block;
    color: var(--muted);
}

.toggle {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 1px 0;
    border: 0;
    background: none;
    color: var(--muted);
    font: inherit;
    font-size: var(--type-sm);
    cursor: pointer;
}

.toggle:hover { color: var(--ink); }

.toggle .pi {
    font-size: 12px;
    transition: transform var(--motion-fast) ease;
}

.toggle[aria-expanded='true'] .pi { transform: rotate(180deg); }
.reduce-motion .toggle .pi { transition: none; }

@media (pointer: coarse) {
    .toggle { min-height: 32px; }
}
</style>
