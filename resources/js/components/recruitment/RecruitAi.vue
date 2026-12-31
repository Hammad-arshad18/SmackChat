<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { ai, initAiCapabilities, isDownloadRequired, prepareModel, writeLetterLocally } from '@/ai';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { lostIn } from '@/lib/hr';
import { AI_KINDS, RECRUIT_AI_ACTIONS, withoutRepeats } from '@/lib/recruitment';
import { useOfficeStore } from '@/stores/office';

/**
 * Help with what a recruiter is writing, from the company's own AI or from the one on this device: what
 * a job is, what it asks for, or an email to a candidate. It stands under the field as one small button
 * until it is asked for. What it writes goes into the field, where the recruiter reads it and can take
 * it back. Nothing is saved or sent from here.
 */
const text = defineModel({ type: String, required: true });
const props = defineProps({
    /** `description`, `requirements` or `email`. */
    kind: { type: String, required: true },
    /** Of the opening: what the AI may know about the job. */
    title: { type: String, default: '' },
    department: { type: String, default: '' },
    employmentType: { type: String, default: null },
    /** The other field of the opening, so the two fit and do not repeat each other. */
    other: { type: String, default: '' },
    /** Of an email: whose it is, and what it is about (`interview`, `rejection`, `offer`). */
    application: { type: String, default: null },
    about: { type: String, default: null },
    /** Names the AI on the device must not touch. */
    keep: { type: Array, default: () => [] },
});

const office = useOfficeStore();
const PLACE = 'smack.recruitAi';
const words = computed(() => AI_KINDS[props.kind]);
const open = ref(false);
const field = ref(null);
const wish = ref('');
const busy = ref('');
const problem = ref('');
const before = ref(null);
const lost = ref([]);
const needsDownload = ref(null);

const company = computed(() => office.workspace.assistant?.enabled);
const device = computed(() => ai.engine !== 'unavailable');
const engines = computed(() => [
    ...(company.value ? [{ value: 'company', label: ASSISTANT }] : []),
    ...(device.value ? [{ value: 'device', label: 'On this device' }] : []),
]);
const chosen = ref(localStorage.getItem(PLACE) || 'company');
const engine = computed(() => (engines.value.some((row) => row.value === chosen.value) ? chosen.value : engines.value[0]?.value));
const writer = computed(() => (engine.value === 'company' ? ASSISTANT : 'The AI on this device'));
const privacy = computed(() => {
    // Chrome's own model writes well from a title. The small ones need the person's words to go on.
    if (engine.value === 'device') return `Runs on this device. Nothing leaves it.${ai.engine === 'gemini-nano' ? '' : ' It is a small model: the more you say, the better it writes.'}`;
    const where = office.workspace.assistant.company;

    return props.kind === 'email'
        ? `Goes to ${where} without the candidate's name, contacts, links and figures. SmackChat puts them back.`
        : `Goes to ${where}, without the names of your colleagues.`;
});
const filled = computed(() => text.value.trim() !== '');
/** An opening can be written from its title alone. An email needs to be told what to say. */
const fromTitle = computed(() => props.kind !== 'email' && props.title.trim() !== '');
const canWrite = computed(() => wish.value.trim() !== '' || (fromTitle.value && !filled.value));
const subject = computed(() => {
    if (props.kind === 'email') return `An email to a candidate for the job "${props.title.trim()}"`;
    const job = [props.title.trim() || 'a job', props.department.trim()].filter(Boolean).join(', ');

    return props.kind === 'description' ? `What the job is: ${job}` : `What the job asks for: ${job}`;
});

onMounted(() => initAiCapabilities().catch(() => {}));

async function show() {
    open.value = true;
    await nextTick();
    field.value?.focus();
}
function close() {
    open.value = false;
    problem.value = '';
    needsDownload.value = null;
}
function choose(value) {
    chosen.value = value;
    localStorage.setItem(PLACE, value);
    problem.value = '';
    needsDownload.value = null;
}
/** A start of a wish. The person says the rest. */
function suggest(idea) {
    wish.value = idea.wish;
    field.value?.focus();
}

async function onDevice(action) {
    if (ai.modelState !== 'ready') {
        try {
            // Chrome's own model needs no question. Another one is a large download.
            if (ai.engine !== 'gemini-nano') throw Object.assign(new Error('The model has to be downloaded first.'), { ask: true });
            await prepareModel();
        } catch (error) {
            if (!error.ask && !isDownloadRequired(error)) throw error;
            needsDownload.value = action;

            return null;
        }
    }
    const task = action === 'write' ? `Write the ${words.value.noun} anew.` : RECRUIT_AI_ACTIONS.find((row) => row.value === action).task;

    return withoutRepeats(await writeLetterLocally({
        name: subject.value, body: text.value, task, wish: action === 'write' ? wish.value.trim() : '',
        keep: [...props.keep, props.title.trim()], role: words.value.role, rules: words.value.rules,
    }));
}
async function withCompany(action) {
    const { data } = await api.post(`/workspaces/${office.slug}/recruitment/assist`, {
        kind: props.kind, action, text: text.value || null, wish: (action === 'write' && wish.value.trim()) || null,
        ...(props.kind === 'email'
            ? { application: props.application, about: props.about }
            : { title: props.title.trim() || null, department: props.department.trim() || null, employment_type: props.employmentType, other: props.other.trim() || null }),
    }, { timeout: 100000 });

    return data.text;
}
async function run(action) {
    if (busy.value || (action === 'write' && !canWrite.value)) return;
    busy.value = action;
    problem.value = '';
    lost.value = [];
    needsDownload.value = null;
    const old = text.value;
    try {
        const answer = await (engine.value === 'device' ? onDevice(action) : withCompany(action));
        if (answer === null) return;
        if (!String(answer).trim()) throw new Error('The AI wrote nothing. Say it in other words.');
        before.value = old;
        text.value = String(answer).trim();
        // What is written anew may leave things out on purpose. A change must not.
        lost.value = action === 'write' ? [] : lostIn(old, text.value);
        if (action === 'write') wish.value = '';
    } catch (error) {
        problem.value = errorText(error, 'The AI could not do this. Try again.');
    } finally {
        busy.value = '';
    }
}
async function download() {
    const action = needsDownload.value;
    problem.value = '';
    try {
        await prepareModel();
        if (ai.modelState === 'ready') await run(action);
    } catch (error) {
        problem.value = errorText(error, 'The model could not start on this device.');
    }
}
function undo() {
    text.value = before.value;
    before.value = null;
    lost.value = [];
}
</script>

<template>
    <div v-if="engines.length" class="recruit-ai">
        <Button v-if="!open" :label="filled ? 'Improve with AI' : 'Write with AI'" icon="pi pi-sparkles" type="button" size="small" severity="secondary" class="open" @click="show" />
        <section v-else class="feed-ai" :aria-label="`Write the ${words.noun} with AI`" @keydown.esc.stop="close">
            <div class="feed-ai-ask" role="group">
                <i class="pi pi-sparkles" aria-hidden="true" />
                <input
                    ref="field"
                    v-model="wish"
                    type="text"
                    maxlength="1000"
                    :placeholder="filled ? words.change : words.ask"
                    :aria-label="filled ? `How the ${words.noun} should be written instead` : words.ask"
                    :disabled="!!busy"
                    @keydown.enter.prevent="run('write')"
                >
                <button type="button" class="feed-ai-go" :disabled="!!busy || !canWrite" :aria-label="filled ? `Rewrite the ${words.noun}` : `Write the ${words.noun}`" :title="filled ? 'Rewrite' : 'Write'" @click="run('write')">
                    <i :class="busy === 'write' ? 'pi pi-spin pi-spinner' : 'pi pi-arrow-up'" aria-hidden="true" />
                </button>
            </div>

            <p v-if="busy" class="feed-ai-note" role="status"><span class="feed-ai-writing">{{ writer }} is writing<i /><i /><i /></span></p>
            <div v-else-if="filled" class="feed-ai-chips" role="group" aria-label="Change what is written">
                <button v-for="action in RECRUIT_AI_ACTIONS" :key="action.value" type="button" @click="run(action.value)">{{ action.label }}</button>
            </div>
            <div v-else-if="fromTitle || words.ideas.length" class="feed-ai-chips ideas" role="group" aria-label="Ways to start">
                <button v-if="fromTitle" type="button" @click="run('write')">{{ words.start }}</button>
                <button v-for="idea in words.ideas" :key="idea.label" type="button" @click="suggest(idea)">{{ idea.label }}</button>
            </div>
            <p v-else-if="kind !== 'email'" class="feed-ai-note">Enter the job title above, or say what the job is about.</p>

            <div v-if="needsDownload" class="feed-ai-note">
                <span v-if="ai.modelState === 'downloading'">{{ ai.downloadLabel }}<ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" /></span>
                <template v-else><span>The AI for this device has to be downloaded once ({{ ai.modelSizeHint }}).</span><button type="button" class="feed-ai-link" @click="download">Download</button></template>
            </div>
            <p v-if="problem" class="feed-ai-note bad" role="alert"><i class="pi pi-exclamation-circle" aria-hidden="true" /> <span>{{ problem }}</span></p>
            <div v-if="before !== null && !busy" class="feed-ai-note new" role="status">
                <span><i class="pi pi-check" aria-hidden="true" /> {{ lost.length ? `Check the text. No longer in it: ${lost.slice(0, 6).join(', ')}.` : `The text is new. Read it before you ${kind === 'email' ? 'send' : 'save'}.` }}</span>
                <button type="button" class="feed-ai-link" @click="undo">Undo</button>
            </div>

            <footer class="feed-ai-foot">
                <div v-if="engines.length > 1" class="feed-ai-engines" role="radiogroup" aria-label="Which AI">
                    <button v-for="row in engines" :key="row.value" type="button" role="radio" :aria-checked="engine === row.value" :class="{ on: engine === row.value }" :disabled="!!busy" @click="choose(row.value)">{{ row.label }}</button>
                </div>
                <span v-else class="feed-ai-engine">{{ engines[0].label }}</span>
                <span class="feed-ai-privacy">{{ privacy }}</span>
                <button type="button" class="feed-ai-close" aria-label="Close the AI" title="Close" @click="close"><i class="pi pi-times" aria-hidden="true" /></button>
            </footer>
        </section>
    </div>
</template>

<style scoped>
/* The panel itself has the look of the feed's AI (.feed-ai in pages/feed.css). */
.recruit-ai {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    min-width: 0;
}

.open { justify-self: start; }
</style>
