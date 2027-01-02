<script setup>
import { ref, useId } from 'vue';
import { scheduleChoices, scheduleLabel, toLocalField } from '@/lib/feed';

/** Asks when a post should go out: one of the usual times, or a day and a time of the person's own. */
const props = defineProps({
    /** The time that is set now, if any. */
    at: { type: Date, default: null },
});
/** `pick` hands over the moment, which is still to come. */
const emit = defineEmits(['pick']);

const id = useId();
const choices = scheduleChoices();
const typed = ref(toLocalField(props.at || choices[1].at));
const earliest = toLocalField(new Date());
const problem = ref('');

function set() {
    const at = new Date(typed.value);
    if (Number.isNaN(at.getTime())) problem.value = 'Choose a day and a time.';
    else if (at <= new Date()) problem.value = 'Choose a time that is still to come.';
    else emit('pick', at);
}
</script>

<template>
    <form class="schedule-time" @submit.prevent="set">
        <h3>When should it be posted?</h3>
        <div class="usual">
            <button v-for="choice in choices" :key="choice.label" type="button" class="row-link" @click="emit('pick', choice.at)">
                <span>{{ choice.label }}</span><span class="muted">{{ scheduleLabel(choice.at) }}</span>
            </button>
        </div>
        <div class="field">
            <label :for="id">Another time</label>
            <InputText :id="id" v-model="typed" type="datetime-local" :min="earliest" required fluid :invalid="Boolean(problem)" @update:model-value="problem = ''" />
            <small v-if="problem" class="field-error" role="alert">{{ problem }}</small>
        </div>
        <Button label="Set this time" type="submit" severity="secondary" />
    </form>
</template>

<style scoped>
.schedule-time {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    width: min(290px, calc(100vw - 48px));
}

.usual { margin: 0 -8px; }

.usual .row-link {
    justify-content: space-between;
    padding: 6px 8px;
    border-radius: var(--radius-sm);
}
</style>
