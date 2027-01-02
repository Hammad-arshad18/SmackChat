<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import DropZone from '@/components/employees/DropZone.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiState from '@/components/ui/UiState.vue';
import { HEIC_ACCEPT, withoutHeic } from '@/lib/heic';
import { categoryLabel, DOCUMENT_CATEGORIES } from '@/lib/documents';
import { EMPLOYEE_FIELDS, expiryOf, shownValue } from '@/lib/employees';
import { differentPeople, foundAnything, IDENTITY_KINDS, mergeDetails, readFacts } from '@/lib/identity';
import { createReader, SCAN_TYPES, scanProblem } from '@/lib/scan';

/**
 * Reads a passport, ID or visa on this device and offers what it found. Nothing is saved here:
 * the details go into the form, where the person checks them and saves.
 */
const props = defineProps({
    /** The employee's address in the API, for the copies. */
    base: { type: String, required: true },
    /** What the form says now, by field. */
    current: { type: Object, required: true },
    /** The fields this person may change. */
    fields: { type: Array, required: true },
    /** The kinds of document they may add to the record. */
    categories: { type: Array, required: true },
    /** What this person adds is not in the record until someone approves it. */
    waits: { type: Boolean, default: false },
});
const emit = defineEmits(['fill', 'added']);
const visible = defineModel('visible', { type: Boolean, default: false });

const MAX_FILES = 6;
const MAX_BYTES = 10 * 1024 * 1024;
const ACCEPT = `${SCAN_TYPES.map((type) => `.${type}`).join(',')},${HEIC_ACCEPT}`;
const STATES = {
    waiting: { icon: 'pi pi-spin pi-spinner', text: 'Waiting' },
    reading: { icon: 'pi pi-spin pi-spinner', text: 'Reading. The first time takes a little longer.' },
    read: { icon: 'pi pi-check', text: 'Read' },
    failed: { icon: 'pi pi-exclamation-triangle' },
};
const KINDS = DOCUMENT_CATEGORIES.filter((item) => IDENTITY_KINDS.includes(item.value));

const items = ref([]);
const skipped = ref(new Set());
const keep = ref(false);
const saving = ref(false);
const problem = ref('');
let reader = null;
let working = false;
/** Goes up when the dialog closes, so what was still being read then is dropped. */
let run = 0;
let lastKey = 0;

const reading = computed(() => items.value.some((item) => item.state === 'waiting' || item.state === 'reading'));
/** Two sides of a card, or a passport and a visa, say the same name: read together they confirm each other. */
const readItems = computed(() => {
    const read = items.value.filter((item) => item.state === 'read' && item.kind);

    return read.map((item) => ({ kind: item.kind, facts: readFacts(item.text, undefined, read.filter((other) => other !== item).map((other) => other.text).join('\n')) }));
});
const found = computed(() => {
    const details = mergeDetails(readItems.value);

    return EMPLOYEE_FIELDS.filter((field) => details[field.key]).map((field) => ({
        field,
        ...details[field.key],
        shown: shownValue(field, details[field.key].value),
        before: shownValue(field, props.current[field.key]),
        same: String(props.current[field.key] || '').trim() === details[field.key].value,
        locked: !props.fields.includes(field.key),
    }));
});
const offered = computed(() => found.value.filter((row) => !row.locked && !row.same));
const lockedRows = computed(() => found.value.filter((row) => row.locked && !row.same));
const chosen = computed(() => offered.value.filter((row) => !skipped.value.has(row.field.key)));
const mixed = computed(() => differentPeople(readItems.value));
const canKeep = computed(() => props.categories.length > 0);
const untyped = computed(() => copies.value.some((item) => !item.kind));
const progress = computed(() => {
    if (!items.value.length) return '';

    return reading.value ? 'Reading the documents.' : `Finished reading. ${found.value.length} details found.`;
});
const copies = computed(() => (keep.value ? items.value.filter((item) => !item.kept) : []));
const ready = computed(() => !reading.value && (chosen.value.length > 0 || copies.value.length > 0) && !untyped.value);
const action = computed(() => {
    if (!chosen.value.length) return copies.value.length ? 'Keep the copy' : 'Fill in details';

    return chosen.value.length === 1 ? 'Fill in 1 detail' : `Fill in ${chosen.value.length} details`;
});

watch(visible, (open) => open || stop());
onBeforeUnmount(stop);

/** The reader holds the picture and a lot of memory, so nothing of it stays behind. */
function stop() {
    run += 1;
    working = false;
    reader?.close();
    reader = null;
    items.value = [];
    skipped.value = new Set();
    keep.value = false;
    problem.value = '';
}

/** An iPhone's HEIC photo is read, and kept, as a JPEG. */
async function add(chosen) {
    problem.value = '';
    const started = run;
    const files = await withoutHeic(chosen, { onProblem: (file, why) => { problem.value = `${file.name}: ${why}`; } });
    // Closed or started over while a photo was converted.
    if (started !== run) return;
    for (const file of files) {
        const extension = file.name.split('.').pop().toLowerCase();
        if (!SCAN_TYPES.includes(extension)) problem.value = `${file.name}: use a photo (JPG, PNG, WebP) or a PDF.`;
        else if (file.size > MAX_BYTES) problem.value = `${file.name} is larger than 10 MB.`;
        else if (items.value.length >= MAX_FILES) problem.value = `Up to ${MAX_FILES} files at a time.`;
        else items.value.push({ key: lastKey += 1, file, state: 'waiting', kind: null, text: '', problem: '', kept: false });
    }
    work();
}

/** One file after the other: each takes the whole reader. */
async function work() {
    if (working) return;
    working = true;
    const mine = run;
    for (let item = nextItem(); item && mine === run; item = nextItem()) await readItem(item);
    if (mine === run) working = false;
}

const nextItem = () => items.value.find((item) => item.state === 'waiting');

async function readItem(item) {
    item.state = 'reading';
    const mine = reader ??= createReader();
    try {
        item.text = await mine.read(item.file);
        const facts = readFacts(item.text);
        item.kind = facts.kind;
        item.state = foundAnything(facts) ? 'read' : 'failed';
        if (item.state === 'failed') item.problem = 'No details found. Try a sharper photo of the whole page, without glare.';
    } catch (error) {
        item.state = 'failed';
        item.problem = scanProblem(error);
        // It may be the reader that broke, so the next file gets a new one.
        mine.close();
        if (reader === mine) reader = null;
    }
}

function remove(item) {
    items.value = items.value.filter((other) => other !== item);
}

function choose(key, on) {
    if (on) skipped.value.delete(key);
    else skipped.value.add(key);
}

async function apply() {
    saving.value = true;
    problem.value = '';
    // Closing the dialog clears its lists while a copy may still be on its way.
    const values = Object.fromEntries(chosen.value.map((row) => [row.field.key, row.value]));
    try {
        for (const item of copies.value) await keepCopy(item);
        emit('fill', values, items.value.filter((item) => item.kept).length);
        visible.value = false;
    } catch (error) {
        problem.value = `The copy was not saved. ${errorText(error)}`;
    } finally {
        saving.value = false;
    }
}

async function keepCopy(item) {
    const body = new FormData();
    body.append('file', item.file);
    // Its kind and not the file's name: that can hold a number, and the name is in the audit log.
    body.append('name', categoryLabel(item.kind));
    body.append('category', item.kind);
    const expires = readFacts(item.text).expires_on?.value;
    if (expires) body.append('expires_on', expires);
    const { data } = await api.post(`${props.base}/documents`, body);
    item.kept = true;
    emit('added', data.document);
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :closable="!saving" :close-on-escape="!saving" :style="{ width: '36rem' }" class="smack-dialog">
        <template #header="{ headerId }">
            <div :id="headerId" class="dialog-title"><div><strong>Fill in from a document</strong><small>It is read on this device. Nothing is saved until you say so.</small></div></div>
        </template>

        <div class="form-stack">
            <DropZone :accept="ACCEPT" name="Passport, ID or visa" icon="pi pi-camera" :label="items.length ? 'Add another side or document' : 'Add a passport, ID or visa'" hint="A photo or PDF, from any country. For a card, add both sides." :small="items.length > 0" :disabled="saving" @files="add" />

            <p class="sr-only" role="status">{{ progress }}</p>
            <ul v-if="items.length" class="files">
                <li v-for="item in items" :key="item.key" :class="item.state">
                    <i :class="STATES[item.state].icon" aria-hidden="true" />
                    <span class="says"><strong>{{ item.file.name }}</strong><small>{{ item.problem || STATES[item.state].text }}</small></span>
                    <Select
                        v-if="item.state === 'read' || (item.state === 'failed' && keep)"
                        v-model="item.kind"
                        :options="KINDS"
                        option-label="label"
                        option-value="value"
                        placeholder="What is it?"
                        size="small"
                        :invalid="keep && !item.kind"
                        :aria-label="`Type of ${item.file.name}`"
                    />
                    <Button icon="pi pi-times" text size="small" severity="secondary" :disabled="saving || item.state === 'reading'" :aria-label="`Remove ${item.file.name}`" @click="remove(item)" />
                </li>
            </ul>

            <UiNotice v-if="mixed" tone="warn">These documents have different dates of birth. Check that they all belong to the same person.</UiNotice>

            <section v-if="found.length" class="found">
                <h3>What it says</h3>
                <ul v-if="offered.length">
                    <li v-for="row in offered" :key="row.field.key" :class="{ unsure: !row.sure }">
                        <Checkbox binary :model-value="!skipped.has(row.field.key)" :input-id="`scan-${row.field.key}`" :disabled="saving" @update:model-value="choose(row.field.key, $event)" />
                        <label :for="`scan-${row.field.key}`">
                            <span class="what">{{ row.field.label }}</span>
                            <span class="value">
                                <strong>{{ row.shown }}</strong>
                                <small v-if="row.before">Replaces {{ row.before }}</small>
                                <small v-if="!row.sure">Could be misread. Compare it with the document.</small>
                            </span>
                        </label>
                        <span class="states">
                            <UiState v-if="!row.sure" tone="warn">Check this</UiState>
                            <UiState v-if="row.field.expires && expiryOf(row.value)" :tone="expiryOf(row.value).severity">{{ expiryOf(row.value).label }}</UiState>
                        </span>
                    </li>
                </ul>
                <p v-else class="muted nothing">{{ lockedRows.length ? 'There is nothing new here that you can change.' : 'All of this is already filled in.' }}</p>
                <p v-if="lockedRows.length" class="fine kept">
                    <i class="pi pi-lock" aria-hidden="true" />
                    <span>Not filled in, because only the people who look after employee details can change it: {{ lockedRows.map((row) => `${row.field.label.toLowerCase()} (${row.shown})`).join(', ') }}.</span>
                </p>
            </section>

            <div v-if="items.length && canKeep" class="switch-row">
                <div>
                    <strong id="scan-keep">Keep a copy in Documents</strong>
                    <small>{{ waits ? 'It waits for approval. Until then you can open it and take it back under Documents.' : 'It is stored with this person’s record.' }}</small>
                </div>
                <ToggleSwitch v-model="keep" aria-labelledby="scan-keep" :disabled="saving" />
            </div>

            <p v-if="untyped && !reading" class="fine">Choose what each file is to keep a copy of it.</p>
            <UiNotice v-if="problem" tone="danger" role="alert">{{ problem }}</UiNotice>
        </div>
        <template #footer>
            <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="visible = false" />
            <Button :label="action" :loading="saving" :disabled="!ready" @click="apply" />
        </template>
    </Dialog>
</template>

<style scoped>
.files,
.found {
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 46px;
    padding: 7px 14px;
}

li + li { border-top: 1px solid var(--line-soft); }
.files .pi { flex: none; color: var(--muted); }
.files .read > .pi { color: var(--success); }
.files .failed > .pi { color: var(--warn); }

.says {
    display: grid;
    flex: 1 1 80px;
    min-width: 0;
}

.says strong {
    overflow: hidden;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
}

small { color: var(--muted); font-size: var(--type-sm); }

.found h3 {
    padding: 10px 14px;
    border-bottom: 1px solid var(--line);
    font-size: var(--type-base);
}

/* What it is on the left, what was read beside it, and at the end what to do about it. */
.found li.unsure { background: var(--warn-soft); }
.found li.unsure + li,
.found li + li.unsure { border-top-color: var(--warn-line); }

.found label {
    display: flex;
    flex: 1;
    gap: 2px 12px;
    min-width: 0;
    cursor: pointer;
}

.what { flex: none; width: 138px; color: var(--muted); }

.value {
    display: grid;
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

.value strong { font-weight: 500; }

.states {
    display: grid;
    flex: none;
    justify-items: start;
    font-size: var(--type-sm);
}

.nothing { padding: 12px 14px; }

.kept {
    display: flex;
    gap: 8px;
    padding: 10px 14px;
    border-top: 1px solid var(--line-soft);
}

.kept .pi { flex: none; margin-top: 2px; font-size: 14px; }

@media (max-width: 560px) {
    .found label { flex-direction: column; }
    .what { width: auto; }
}
</style>
