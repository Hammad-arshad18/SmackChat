<script setup>
import { dayRows } from '@/lib/payroll';

/** The dates behind a deduction, one to a line and read downwards. */
defineProps({ line: { type: Object, required: true } });
</script>

<template>
    <ol class="day-grid">
        <li v-for="row in dayRows(line)" :key="row.key"><span>{{ row.date }}</span><strong v-if="row.amount">{{ row.amount }}</strong></li>
    </ol>
</template>

<style scoped>
/* Down one column, then the next, as in a calendar list. */
.day-grid {
    columns: 7.3rem;
    column-gap: 22px;
    column-rule: 1px solid var(--line);
    margin: 6px 0 4px;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    list-style: none;
}

li {
    display: flex;
    justify-content: space-between;
    gap: 8px;
    padding: 3px 0;
    break-inside: avoid;
    color: var(--muted-strong);
    white-space: nowrap;
}

strong { font-weight: 500; }
</style>
