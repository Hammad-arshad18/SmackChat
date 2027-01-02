<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { filledOptions, hasDoubles, makePoll, MAX_NEW_OPTIONS, OPTION_LENGTH, QUESTION_LENGTH } from '@/lib/ballot';

/** Writes a poll. What was filled in stays when the dialog is closed, until the poll is sent. */
const props = defineProps({ channel: { type: String, default: '' } });
const emit = defineEmits(['send']);
const visible = defineModel('visible', { type: Boolean, default: false });

const RESULTS = [
    { label: 'At any time', value: 'always' },
    { label: 'After they vote', value: 'voted' },
    { label: 'When the poll closes', value: 'closed' },
];
const HOUR = 3600000;
const CLOSING = [
    { label: 'When I close it', value: 'never' },
    { label: 'In 1 hour', value: HOUR },
    { label: 'In 24 hours', value: 24 * HOUR },
    { label: 'In 3 days', value: 72 * HOUR },
    { label: 'In 1 week', value: 168 * HOUR },
    { label: 'On a day I choose', value: 'day' },
];
const CHOICES = [
    { label: 'One option', value: false },
    { label: 'Several options', value: true },
];

let count = 0;
const field = (text = '') => ({ id: ++count, text });
const fresh = () => ({
    question: '', options: [field(), field()], several: false, most: 0, results: 'always', anonymous: false, allowAdd: false, closing: 'never', day: '', time: '17:00',
});
const form = reactive(fresh());
const list = ref(null);
const problem = ref('');

const texts = computed(() => form.options.map((option) => option.text));
const filled = computed(() => filledOptions(texts.value));
const doubled = computed(() => hasDoubles(texts.value));
const limits = computed(() => [
    { label: 'As many as they like', value: 0 },
    ...Array.from({ length: Math.max(0, filled.value.length - 2) }, (_, index) => ({ label: `Up to ${index + 2}`, value: index + 2 })),
]);
const ready = computed(() => form.question.trim() && filled.value.length >= 2 && !doubled.value && (form.closing !== 'day' || form.day));

// An option taken away can take the limit with it.
watch(limits, (choices) => {
    if (!choices.some((choice) => choice.value === form.most)) form.most = 0;
});
watch(form, () => { problem.value = ''; });

async function focusOption(index) {
    await nextTick();
    list.value?.querySelectorAll('input')[index]?.focus();
}

function addOption() {
    if (form.options.length >= MAX_NEW_OPTIONS) return;
    form.options.push(field());
    focusOption(form.options.length - 1);
}

/** Enter goes to the next option, and makes one after the last. */
function next(index) {
    if (index < form.options.length - 1) focusOption(index + 1);
    else if (form.options[index].text.trim()) addOption();
}

function removeOption(index) {
    form.options.splice(index, 1);
    focusOption(Math.max(0, index - 1));
}

function closesAt() {
    if (form.closing === 'never') return null;

    return form.closing === 'day' ? new Date(`${form.day}T${form.time || '17:00'}:00`) : new Date(Date.now() + form.closing);
}

function send() {
    if (!ready.value) return;
    const at = closesAt();
    if (at && at <= new Date()) {
        problem.value = 'Choose a closing time that is still to come.';

        return;
    }

    emit('send', makePoll({
        question: form.question,
        options: texts.value,
        maxChoices: form.several ? form.most : 1,
        anonymous: form.anonymous,
        results: form.results,
        allowAdd: form.allowAdd,
        closesAt: at?.toISOString() ?? null,
    }));
    visible.value = false;
    Object.assign(form, fresh());
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '34rem' }" class="smack-dialog">
        <template #header>
            <div class="dialog-title"><div><strong>New poll</strong><small v-if="props.channel">Everyone in {{ props.channel }} can vote</small></div></div>
        </template>
        <form class="form-stack" @submit.prevent="send">
            <div class="field">
                <label for="poll-question">Question</label>
                <Textarea id="poll-question" v-model="form.question" rows="2" :maxlength="QUESTION_LENGTH" auto-resize fluid autofocus placeholder="What do you want to know?" />
            </div>

            <div class="field">
                <span id="poll-options" class="form-label">Options</span>
                <ol ref="list" class="options" aria-labelledby="poll-options">
                    <li v-for="(option, index) in form.options" :key="option.id">
                        <InputText v-model="option.text" :maxlength="OPTION_LENGTH" :placeholder="`Option ${index + 1}`" :aria-label="`Option ${index + 1}`" fluid @keydown.enter.prevent="next(index)" />
                        <Button icon="pi pi-times" text severity="secondary" type="button" :aria-label="`Remove option ${index + 1}`" :disabled="form.options.length <= 2" @click="removeOption(index)" />
                    </li>
                </ol>
                <p v-if="doubled" class="field-error" role="alert">Two options say the same.</p>
                <Button v-if="form.options.length < MAX_NEW_OPTIONS" label="Add option" icon="pi pi-plus" size="small" severity="secondary" type="button" class="add" @click="addOption" />
                <p v-else class="fine">{{ MAX_NEW_OPTIONS }} options is the most a new poll can have.</p>
            </div>

            <div class="field">
                <span id="poll-several" class="form-label">Each person chooses</span>
                <div class="choice">
                    <UiSegment v-model="form.several" :options="CHOICES" aria-labelledby="poll-several" />
                    <Select v-if="form.several" v-model="form.most" :options="limits" option-label="label" option-value="value" aria-label="How many options" />
                </div>
            </div>

            <div class="form-grid two">
                <div class="field">
                    <label for="poll-results">People see the results</label>
                    <Select v-model="form.results" input-id="poll-results" :options="RESULTS" option-label="label" option-value="value" fluid />
                </div>
                <div class="field">
                    <label for="poll-closing">The poll closes</label>
                    <Select v-model="form.closing" input-id="poll-closing" :options="CLOSING" option-label="label" option-value="value" fluid />
                </div>
            </div>
            <div v-if="form.closing === 'day'" class="form-grid two">
                <div class="field"><label for="poll-day">Day</label><DateField v-model="form.day" input-id="poll-day" required /></div>
                <div class="field"><label for="poll-time">Time</label><DateField v-model="form.time" input-id="poll-time" time required /></div>
            </div>

            <div>
                <div class="switch-row">
                    <div><strong id="poll-anonymous">Anonymous</strong><small>SmackChat shows nobody who voted for what, not even you or the owner.</small></div>
                    <ToggleSwitch v-model="form.anonymous" aria-labelledby="poll-anonymous" />
                </div>
                <div class="switch-row">
                    <div><strong id="poll-add">Let people add options</strong><small>Everyone who can send messages here can add one.</small></div>
                    <ToggleSwitch v-model="form.allowAdd" aria-labelledby="poll-add" />
                </div>
            </div>

            <Message v-if="problem" severity="error" :closable="false" role="alert">{{ problem }}</Message>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="visible = false" />
                <Button type="submit" label="Send poll" :disabled="!ready" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.options {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.options li {
    display: flex;
    align-items: center;
    gap: 4px;
}

.add { justify-self: start; }

.choice {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
</style>
