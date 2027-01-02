<script setup>
/** Who asked, from where and when. */
import { computed } from 'vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { shortDay } from '@/lib/employees';
import { stampTime } from '@/lib/supplies';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({ supply: { type: Object, required: true } });
const office = useOfficeStore();
const facts = computed(() => [
    { label: 'Requested by', value: props.supply.requested_by },
    { label: 'Department', value: props.supply.department },
    { label: 'Employee ID', value: props.supply.employee_number },
    { label: 'Date', value: shortDay(props.supply.requested_on) },
    { label: 'Cancelled', value: props.supply.cancelled_at && stampTime(props.supply.cancelled_at, office.workspace.timezone) },
]);
</script>

<template><UiFacts :items="facts" /></template>
