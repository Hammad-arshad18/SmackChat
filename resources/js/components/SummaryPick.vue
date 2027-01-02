<script setup>
/** Which part of a conversation to sum up. A long one is read by the day, so it is quick and nothing is left out. */
import { computed, ref, watch } from 'vue';
import DateField from '@/components/DateField.vue';
import { recapDays, recapHas } from '@/lib/recap';
import { formatDay } from '@/time';

const props = defineProps({
    label: { type: String, default: '' },
    // `YYYY-MM-DD`, by the clock the days of this conversation go by.
    today: { type: String, required: true },
    // There is something this person has not read, or had not when they came.
    hasNew: { type: Boolean, default: false },
    // The day of the last message, when it is known.
    newest: { type: String, default: '' },
    // What is counted: messages or check-outs.
    things: { type: String, default: 'messages' },
    note: { type: String, default: '' },
});
const visible = defineModel('visible', { type: Boolean, default: false });
const emit = defineEmits(['pick']);

const date = ref('');
watch(visible, (open) => { if (open) date.value = ''; });
const ready = computed(() => Boolean(date.value) && date.value <= props.today);
const has = (choice) => recapHas(choice, props.today, props.newest);
const span = (choice) => {
    if (!has(choice)) return `No ${props.things} since ${formatDay(props.newest)}`;
    const { from, to } = recapDays(choice, props.today);

    return from === to ? formatDay(from) : `${formatDay(from)} to ${formatDay(to)}`;
};
const choices = computed(() => [
    { value: 'new', label: 'New since you last read', says: props.hasNew ? 'From the line that says New' : 'Nothing is marked as new here', off: !props.hasNew },
    // A quiet conversation is mostly asked about the day it was last used.
    ...(props.newest && !has('yesterday') ? [{ value: 'date', date: props.newest, label: `Last day with ${props.things}`, says: formatDay(props.newest) }] : []),
    ...[['today', 'Today'], ['yesterday', 'Yesterday'], ['week', 'Last 7 days']].map(([value, label]) => ({ value, label, says: span(value), off: !has(value) })),
]);

function pick(choice, day = '') {
    visible.value = false;
    emit('pick', choice, day);
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '26rem' }" class="smack-dialog">
        <template #header>
            <div class="dialog-title">
                <span class="dialog-icon"><i class="pi pi-sparkles" aria-hidden="true" /></span>
                <div><strong>Summarize {{ label }}</strong><small>{{ note }}</small></div>
            </div>
        </template>
        <div class="recap-choices">
            <button v-for="choice in choices" :key="choice.value" type="button" :disabled="choice.off" @click="pick(choice.value, choice.date)">
                <span><strong>{{ choice.label }}</strong><small>{{ choice.says }}</small></span>
                <i v-if="!choice.off" class="pi pi-chevron-right" aria-hidden="true" />
            </button>
        </div>
        <form class="recap-day" @submit.prevent="ready && pick('date', date)">
            <div class="field">
                <label for="summary-day">Another day</label>
                <DateField v-model="date" input-id="summary-day" />
            </div>
            <Button type="submit" label="Summarize" :disabled="!ready" />
        </form>
        <p v-if="date > today" class="fine recap-late" role="alert">That day is still to come.</p>
    </Dialog>
</template>
