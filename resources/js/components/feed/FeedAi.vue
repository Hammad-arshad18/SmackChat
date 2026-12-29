<script setup>
import { computed, onMounted, ref } from 'vue';
import { ai, initAiCapabilities, isDownloadRequired, prepareModel, rewriteDraftLocally, writeDraftLocally } from '@/ai';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { POST_AI_ACTIONS } from '@/lib/feed';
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
/** `write` hands over the new text. `undo` asks for what was there before. */
const emit = defineEmits(['write', 'undo']);

const office = useOfficeStore();
const feed = useFeedStore();
const PLACE = 'smack.feedAi';
const wish = ref('');
const busy = ref('');
const problem = ref('');
const changed = ref(false);
const needsDownload = ref(null);

const company = computed(() => office.workspace.assistant?.enabled);
const device = computed(() => ai.engine !== 'unavailable');
const engines = computed(() => [
    ...(company.value ? [{ value: 'company', label: ASSISTANT }] : []),
    ...(device.value ? [{ value: 'device', label: 'On this device' }] : []),
]);
const chosen = ref(localStorage.getItem(PLACE) || 'company');
const engine = computed(() => (engines.value.some((row) => row.value === chosen.value) ? chosen.value : engines.value[0]?.value));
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
        ? writeDraftLocally(wish.value.trim(), { tone: 'neutral', length: 'medium' })
        : rewriteDraftLocally(props.text, { tone: 'as-is', length: 'as-is', action: 'rewrite', ...POST_AI_ACTIONS.find((row) => row.value === action).device });
}
async function withCompany(action) {
    const { data } = await api.post(feed.path('/assist'), { action, text: props.text || null, wish: (action === 'write' && wish.value.trim()) || null }, { timeout: 90000 });

    return data.text;
}
async function run(action) {
    if (busy.value || (action === 'write' && !wish.value.trim())) return;
    busy.value = action;
    problem.value = '';
    needsDownload.value = null;
    try {
        const text = await (engine.value === 'device' ? onDevice(action) : withCompany(action));
        if (text === null) return;
        if (!String(text).trim()) throw new Error('The AI wrote nothing. Say it in other words.');
        emit('write', String(text).trim());
        changed.value = true;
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

defineExpose({ available: computed(() => engines.value.length > 0) });
</script>

<template>
    <section v-if="engines.length" class="feed-ai" aria-label="Write with AI">
        <header>
            <strong><i class="pi pi-sparkles" aria-hidden="true" /> Write with AI</strong>
            <SelectButton v-if="engines.length > 1" :model-value="engine" :options="engines" option-label="label" option-value="value" :allow-empty="false" size="small" :disabled="!!busy" aria-label="Which AI" @update:model-value="choose" />
            <span v-else class="feed-ai-engine">{{ engines[0].label }}</span>
        </header>
        <form class="feed-ai-ask" @submit.prevent="run('write')">
            <InputText v-model="wish" maxlength="1000" placeholder="What is the post about? Such as: welcome our new designer" aria-label="What the post should be about" fluid />
            <Button :label="text ? 'Rewrite' : 'Write'" type="submit" size="small" :loading="busy === 'write'" :disabled="!!busy || !wish.trim()" />
        </form>
        <div v-if="text" class="feed-ai-actions">
            <button v-for="action in POST_AI_ACTIONS" :key="action.value" type="button" :disabled="!!busy" @click="run(action.value)">
                <i v-if="busy === action.value" class="pi pi-spin pi-spinner" aria-hidden="true" />{{ action.label }}
            </button>
        </div>
        <div v-if="needsDownload" class="feed-ai-note">
            <span v-if="ai.modelState === 'downloading'">{{ ai.downloadLabel }}<ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" /></span>
            <template v-else><span>The AI for this device has to be downloaded once ({{ ai.modelSizeHint }}).</span><Button label="Download" type="button" size="small" severity="secondary" outlined @click="download" /></template>
        </div>
        <p v-if="problem" class="feed-ai-note bad" role="alert">{{ problem }}</p>
        <div v-if="changed && !busy" class="feed-ai-note" role="status">
            <span>The text is new. Read it before you post.</span>
            <Button label="Undo" type="button" size="small" severity="secondary" text @click="undo" />
        </div>
        <p class="feed-ai-privacy">{{ privacy }}</p>
    </section>
</template>
