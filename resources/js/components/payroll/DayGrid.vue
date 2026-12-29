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
