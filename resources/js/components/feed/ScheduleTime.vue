<script setup>
import { ref } from 'vue';
import { scheduleChoices, scheduleLabel, toLocalField } from '@/lib/feed';

/** Asks when a post should go out: one of the usual times, or a day and a time of the person's own. */
const props = defineProps({
    /** The time that is set now, if any. */
    at: { type: Date, default: null },
});
/** `pick` hands over the moment, which is still to come. */
const emit = defineEmits(['pick']);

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
    <form class="feed-when" @submit.prevent="set">
        <strong>When should it be posted?</strong>
        <div class="feed-when-quick">
            <button v-for="choice in choices" :key="choice.label" type="button" @click="emit('pick', choice.at)">
                <span>{{ choice.label }}</span><small>{{ scheduleLabel(choice.at) }}</small>
            </button>
        </div>
        <label class="feed-when-own">
            <span>Another time</span>
            <input v-model="typed" type="datetime-local" :min="earliest" required @input="problem = ''">
        </label>
        <p v-if="problem" class="feed-when-problem" role="alert">{{ problem }}</p>
        <Button label="Set this time" type="submit" size="small" />
    </form>
</template>
