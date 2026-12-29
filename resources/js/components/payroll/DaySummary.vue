<script setup>
import { computed } from 'vue';
import { DAYS_INLINE, dayRows, daySummary } from '@/lib/payroll';

/** How many days a deduction is for. A few are named right here; more open below. */
const props = defineProps({ line: { type: Object, required: true } });
const open = defineModel('open', { type: Boolean, default: false });
const rows = computed(() => dayRows(props.line));
const few = computed(() => rows.value.map((row) => [row.date, row.amount].filter(Boolean).join(' · ')).join(', '));
</script>

<template>
    <small v-if="!rows.length" class="day-few">{{ line.how }}</small>
    <small v-else-if="rows.length <= DAYS_INLINE" class="day-few">{{ few }}</small>
    <button v-else type="button" class="day-toggle" :aria-expanded="open" :aria-label="`${daySummary(line)}. ${open ? 'Hide' : 'Show'} the dates of ${line.label}`" @click="open = !open">
        {{ daySummary(line) }}<i class="pi pi-chevron-down" aria-hidden="true" />
    </button>
</template>
