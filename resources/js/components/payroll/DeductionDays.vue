<script setup>
import { ref } from 'vue';
import DayGrid from '@/components/payroll/DayGrid.vue';
import DaySummary from '@/components/payroll/DaySummary.vue';
import { DAYS_INLINE } from '@/lib/payroll';

/** The summary and the dates in one, where nothing stands beside them. */
const props = defineProps({ line: { type: Object, required: true }, opened: { type: Boolean, default: false } });
const open = ref(props.opened);
</script>

<template>
    <div class="deduction-days">
        <DaySummary v-model:open="open" :line="line" />
        <DayGrid v-if="open && line.days?.length > DAYS_INLINE" :line="line" />
    </div>
</template>
