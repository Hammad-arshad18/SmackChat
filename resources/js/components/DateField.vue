<script setup>
import { computed } from 'vue';
import { dateFromDay, dateFromTime, isoDate, timeFromDate } from '@/time';

/**
 * PrimeVue's date picker for the values the API speaks: a day as `YYYY-MM-DD`, or
 * with `time` a clock as `HH:mm`, and '' when empty. The picker's own string mode
 * is not used: it writes the shown format and reads a day as midnight in UTC.
 */
const props = defineProps({
    inputId: { type: String, required: true },
    time: { type: Boolean, default: false },
    required: { type: Boolean, default: false },
});
const model = defineModel({ type: String, default: '' });

const picked = computed({
    get: () => {
        if (!model.value) return null;

        return props.time ? dateFromTime(model.value) : dateFromDay(model.value);
    },
    set: (date) => {
        if (!date) model.value = '';
        else model.value = props.time ? timeFromDate(date) : isoDate(date);
    },
});
</script>

<template>
    <DatePicker
        v-model="picked"
        :input-id="inputId"
        :time-only="time"
        date-format="dd/mm/yy"
        hour-format="24"
        :placeholder="time ? 'hh:mm' : 'dd/mm/yyyy'"
        :required="required"
        :show-clear="!required"
        show-icon
        :icon="time ? 'pi pi-clock' : undefined"
        icon-display="input"
        fluid
    />
</template>
