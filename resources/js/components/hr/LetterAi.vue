<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { ai, initAiCapabilities, isDownloadRequired, prepareModel, writeLetterLocally } from '@/ai';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { LETTER_ACTIONS, lostIn } from '@/lib/hr';
import { useOfficeStore } from '@/stores/office';

/**
 * Help with the text of a letter or a template, from the AI on this device or from the company's own.
 * The person reads what it wrote and can take it back; nothing is sent or issued from here.
 */
const body = defineModel({ type: String, required: true });
const props = defineProps({
    name: { type: String, default: '' },
    /** What the chosen template asks for. It stands in the field until someone writes their own. */
    prompt: { type: String, default: '' },
    /** The text with the answers in it. */
    text: { type: String, default: null },
    /** Whose letter it is. Without one it is a template. */
    userId: { type: Number, default: null },
    /** One that was asked for. */
    letter: { type: String, default: null },
    addressed: { type: String, default: '' },
    /** Names the AI on the device must not touch. */
    keep: { type: Array, default: () => [] },
    template: { type: Boolean, default: false },
});
const emit = defineEmits(['busy']);
const office = useOfficeStore();
const PLACE = 'smack.letterAi';
const wish = ref(props.prompt);
watch(() => props.prompt, (next, old) => { if (!wish.value.trim() || wish.value === old) wish.value = next; });
/** What the AI works on. Answers are part of it, so it can put them into sentences. */
const given = () => props.text ?? body.value;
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
const ready = computed(() => props.template || props.userId || props.letter);
const privacy = computed(() => (engine.value === 'device'
    ? 'Nothing leaves this device.'
    : `Sent to ${office.workspace.assistant.company} without the name, pay and ID numbers. SmackChat puts them back.`));

onMounted(() => initAiCapabilities().catch(() => {}));
watch(busy, (value) => emit('busy', Boolean(value)));
function choose(value) {
    chosen.value = value;
    localStorage.setItem(PLACE, value);
    problem.value = '';
    needsDownload.value = null;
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
    const task = action === 'write' ? 'Write the whole letter.' : LETTER_ACTIONS.find((row) => row.value === action).task;

    return { body: await writeLetterLocally({ name: props.name, body: given(), task, wish: action === 'write' ? wish.value.trim() : '', keep: props.keep, places: props.template ? ['name', 'job_title', 'company', 'start_date'] : [] }) };
}
async function withCompany(action) {
    return (await api.post(`/workspaces/${office.slug}/hr/letters/assist`, {
        action, body: given(), wish: (action === 'write' && wish.value.trim()) || null, name: props.name.trim() || null,
        ...(props.letter ? { letter: props.letter } : { user_id: props.userId, addressed_to: props.addressed.trim() || null }),
    }, { timeout: 120000 })).data;
}
async function run(action) {
    if (busy.value || (action === 'write' && !wish.value.trim())) return;
    busy.value = action;
    problem.value = '';
    lost.value = [];
    needsDownload.value = null;
    const old = body.value;
    const source = given();
    try {
        const answer = await (engine.value === 'device' ? onDevice(action) : withCompany(action));
        if (!answer) return;
        if (!answer.body?.trim()) throw new Error('The AI wrote nothing. Say it in other words.');
        before.value = old;
        body.value = answer.body;
        // A letter that is written anew may leave things out on purpose.
        lost.value = action === 'write' ? [] : lostIn(source, answer.body);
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
    body.value = before.value;
    before.value = null;
    lost.value = [];
}
</script>

<template>
    <section v-if="engines.length" class="letter-ai" aria-label="Help with the text">
        <header>
            <strong>Let AI write it</strong>
            <SelectButton v-if="engines.length > 1" :model-value="engine" :options="engines" option-label="label" option-value="value" :allow-empty="false" size="small" :disabled="!!busy" aria-label="Which AI" @update:model-value="choose" />
            <span v-else class="fine">{{ engines[0].label }}</span>
        </header>
        <div class="field">
            <label :for="template ? 'wish-template' : 'wish'">What the letter should say</label>
            <Textarea :id="template ? 'wish-template' : 'wish'" v-model="wish" rows="2" auto-resize maxlength="1000" :placeholder="template ? 'Such as: a letter that confirms a promotion' : 'Choose a letter, or say it in your own words'" fluid />
        </div>
        <div class="hr-places letter-does">
            <Button :label="before === null ? 'Write the letter' : 'Write it again'" icon="pi pi-sparkles" type="button" size="small" :loading="busy === 'write'" :disabled="!ready || !!busy || !wish.trim()" @click="run('write')" />
            <template v-if="body.trim()">
            <button v-for="action in LETTER_ACTIONS" :key="action.value" type="button" :disabled="!ready || !!busy" @click="run(action.value)"><i v-if="busy === action.value" class="pi pi-spin pi-spinner" aria-hidden="true" />{{ action.label }}</button>
            </template>
        </div>
        <div v-if="needsDownload" class="letter-ai-note">
            <span v-if="ai.modelState === 'downloading'">{{ ai.downloadLabel }}<ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" /></span>
            <template v-else><span>The AI for this device has to be downloaded once ({{ ai.modelSizeHint }}).</span><Button label="Download" type="button" size="small" severity="secondary" outlined @click="download" /></template>
        </div>
        <p v-if="problem" class="letter-ai-note bad" role="alert">{{ problem }}</p>
        <div v-if="before !== null && !busy" class="letter-ai-note" role="status">
            <span>{{ lost.length ? `Check the text. No longer in it: ${lost.slice(0, 6).join(', ')}.` : 'The text is new. Read it before you use it.' }}</span>
            <Button label="Undo" type="button" size="small" severity="secondary" text @click="undo" />
        </div>
        <p class="fine">{{ !ready ? 'Choose a person first.' : privacy }}</p>
    </section>
</template>
