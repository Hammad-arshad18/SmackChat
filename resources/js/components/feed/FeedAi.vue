<script setup>
import { computed, onMounted, ref } from 'vue';
import { ai, initAiCapabilities, isDownloadRequired, prepareModel, rewriteDraftLocally, writeDraftLocally } from '@/ai';
import { factsAbout, knownNames } from '@/aiFacts';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { POST_AI_ACTIONS, POST_AI_IDEAS } from '@/lib/feed';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';

/**
 * Help with the words of a post, from the company's own AI or from the one on this device. What it
 * writes goes into the editor, where the person reads it and can take it back. Nothing is posted from here.
 */
const props = defineProps({
    /** The words that are there now, as plain lines. */
    text: { type: String, default: '' },
});
/** `write` hands over the new text. `undo` asks for what was there before. `close` puts the panel away. */
const emit = defineEmits(['write', 'undo', 'close']);

const office = useOfficeStore();
const feed = useFeedStore();
const PLACE = 'smack.feedAi';
const field = ref(null);
const wish = ref('');
const busy = ref('');
const problem = ref('');
const changed = ref(false);
/** Figures, links or names that were in the text and are not any more. */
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
const writer = computed(() => engines.value.find((row) => row.value === engine.value)?.label || 'The AI');
const privacy = computed(() => (engine.value === 'device'
    ? 'Runs on this device. Nothing leaves it.'
    : `Your text goes to ${office.workspace.assistant.company}, without the names of your colleagues.`));

onMounted(() => initAiCapabilities().catch(() => {}));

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

    return action === 'write'
        ? writeDraftLocally(wish.value.trim(), { kind: 'post', current: props.text, about: await factsAbout(wish.value), names: knownNames() })
        : rewriteDraftLocally(props.text, { tone: 'as-is', length: 'as-is', action: 'rewrite', names: knownNames(), ...POST_AI_ACTIONS.find((row) => row.value === action).device }, { onLost: (words) => { lost.value = words; } });
}
async function withCompany(action) {
    const { data } = await api.post(feed.path('/assist'), { action, text: props.text || null, wish: (action === 'write' && wish.value.trim()) || null }, { timeout: 90000 });

    return data.text;
}
async function run(action) {
    if (busy.value || (action === 'write' && !wish.value.trim())) return;
    busy.value = action;
    problem.value = '';
    lost.value = [];
    needsDownload.value = null;
    try {
        const text = await (engine.value === 'device' ? onDevice(action) : withCompany(action));
        if (text === null) return;
        if (!String(text).trim()) throw new Error('The AI wrote nothing. Say it in other words.');
        emit('write', String(text).trim());
        changed.value = true;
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
    emit('undo');
    changed.value = false;
}

defineExpose({ available: computed(() => engines.value.length > 0), focus: () => field.value?.focus() });
</script>

<template>
    <section v-if="engines.length" class="feed-ai" aria-label="Write with AI" @keydown.esc.stop="emit('close')">
        <form class="feed-ai-ask" @submit.prevent="run('write')">
            <i class="pi pi-sparkles" aria-hidden="true" />
            <input
                ref="field"
                v-model="wish"
                type="text"
                maxlength="1000"
                :placeholder="text ? 'Say how to change it' : 'What is the post about?'"
                :aria-label="text ? 'How the post should be written instead' : 'What the post should be about'"
                :disabled="!!busy"
            >
            <button type="submit" class="feed-ai-go" :disabled="!!busy || !wish.trim()" :aria-label="text ? 'Rewrite the post' : 'Write the post'" :title="text ? 'Rewrite' : 'Write'">
                <i :class="busy === 'write' ? 'pi pi-spin pi-spinner' : 'pi pi-arrow-up'" aria-hidden="true" />
            </button>
        </form>

        <p v-if="busy" class="feed-ai-note" role="status"><span class="feed-ai-writing">{{ writer }} is writing<i /><i /><i /></span></p>
        <div v-else-if="text" class="feed-ai-chips" role="group" aria-label="Change what you wrote">
            <button v-for="action in POST_AI_ACTIONS" :key="action.value" type="button" @click="run(action.value)">{{ action.label }}</button>
        </div>
        <div v-else class="feed-ai-chips ideas" role="group" aria-label="Ideas for a post">
            <button v-for="idea in POST_AI_IDEAS" :key="idea.label" type="button" @click="suggest(idea)">{{ idea.label }}</button>
        </div>

        <div v-if="needsDownload" class="feed-ai-note">
            <span v-if="ai.modelState === 'downloading'">{{ ai.downloadLabel }}<ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" /></span>
            <template v-else><span>The AI for this device has to be downloaded once ({{ ai.modelSizeHint }}).</span><button type="button" class="feed-ai-link" @click="download">Download</button></template>
        </div>
        <p v-if="problem" class="feed-ai-note bad" role="alert"><i class="pi pi-exclamation-circle" aria-hidden="true" /> <span>{{ problem }}</span></p>
        <div v-if="changed && !busy" class="feed-ai-note new" role="status">
            <span><i class="pi pi-check" aria-hidden="true" /> {{ lost.length ? `Missing now: ${lost.join(', ')}. Read it before you post.` : 'The text is new. Read it before you post.' }}</span>
            <button type="button" class="feed-ai-link" @click="undo">Undo</button>
        </div>

        <footer class="feed-ai-foot">
            <div v-if="engines.length > 1" class="feed-ai-engines" role="radiogroup" aria-label="Which AI">
                <button v-for="row in engines" :key="row.value" type="button" role="radio" :aria-checked="engine === row.value" :class="{ on: engine === row.value }" :disabled="!!busy" @click="choose(row.value)">{{ row.label }}</button>
            </div>
            <span v-else class="feed-ai-engine">{{ engines[0].label }}</span>
            <span class="feed-ai-privacy">{{ privacy }}</span>
            <button type="button" class="feed-ai-close" aria-label="Close the AI" title="Close" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
        </footer>
    </section>
</template>
