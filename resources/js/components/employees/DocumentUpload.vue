<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import api, { errorText } from '@/api';
import { withoutHeic } from '@/lib/heic';
import { DOCUMENT_ACCEPT, DOCUMENT_CATEGORIES, DOCUMENT_SUPPORTED, DOCUMENT_TYPES, isPicture, MOST_AT_ONCE, nameOf } from '@/lib/documents';
import { sizeLabel } from '@/lib/files';
import { refusal } from '@/lib/uploads';
import { useToast } from '@/toast';

/**
 * Adds documents to someone's record, many at once: each file has its own name, type and date, and
 * is sent by itself, so one that fails can be tried again alone.
 */
const props = defineProps({
    /** `/workspaces/{slug}/employees/{id}` */
    base: { type: String, required: true },
    /** The kinds this person may add here. */
    categories: { type: Array, required: true },
    /** What they add is not in the record until someone approves it. */
    waits: { type: Boolean, default: false },
});
const emit = defineEmits(['added']);
const visible = defineModel('visible', { type: Boolean, default: false });

const AT_ONCE = 2;
const toast = useToast();
const input = ref(null);
const over = ref(false);
const rows = ref([]);
const problem = ref('');
let lastKey = 0;
/** The page mounts one of these for each person, so what is here never goes into someone else's record. */
let gone = false;
const isSending = (row) => ['queued', 'uploading'].includes(row.status);

const kinds = computed(() => DOCUMENT_CATEGORIES.filter((item) => props.categories.includes(item.value)));
const sending = computed(() => rows.value.some(isSending));
const ready = computed(() => rows.value.filter((row) => ['ready', 'failed'].includes(row.status)));
const unnamed = computed(() => ready.value.some((row) => !row.name.trim()));

watch(visible, (open) => {
    if (open) return;
    rows.value = [];
    problem.value = '';
});
onBeforeUnmount(() => { gone = true; });

// Leaving now would drop the files that have not started, without a word.
function stay() {
    if (!sending.value) return true;
    toast.add({ severity: 'warn', summary: 'Documents are still uploading', detail: 'Stay on this page until they are done.', life: 4000 });

    return false;
}
onBeforeRouteLeave(stay);
onBeforeRouteUpdate(stay);

/** An iPhone's HEIC photo is added as a JPEG. */
async function add(chosen) {
    problem.value = '';
    const files = await withoutHeic(chosen, { onProblem: (file, why) => { problem.value = `${file.name}: ${why}`; } });
    for (const file of files) {
        const why = rows.value.length >= MOST_AT_ONCE ? `Up to ${MOST_AT_ONCE} documents at a time. Add the rest after these.` : refusal(file, DOCUMENT_TYPES, DOCUMENT_SUPPORTED);
        if (why) {
            problem.value = `${file.name}: ${why}`;
            continue;
        }
        rows.value.push(reactive({
            key: lastKey += 1, file, extension: file.name.split('.').pop().toLowerCase(), name: nameOf(file.name), category: 'other',
            expires_on: '', status: 'ready', progress: 0, error: '',
        }));
    }
}

function pick(event) {
    const files = [...(event.target.files || [])];
    event.target.value = '';
    add(files);
}

function drop(event) {
    over.value = false;
    add([...(event.dataTransfer?.files || [])]);
}

const remove = (row) => { rows.value = rows.value.filter((other) => other !== row); };

function start() {
    ready.value.forEach((row) => Object.assign(row, { status: 'queued', progress: 0, error: '' }));
    next();
}

/** Two at a time: the rest wait their turn, and the server is not asked faster than it counts. */
function next() {
    if (gone) return;
    const running = rows.value.filter((row) => row.status === 'uploading').length;
    rows.value.filter((row) => row.status === 'queued').slice(0, Math.max(0, AT_ONCE - running)).forEach(send);
    if (!sending.value) finish();
}

async function send(row) {
    row.status = 'uploading';
    const body = new FormData();
    body.append('file', row.file);
    body.append('name', row.name.trim());
    body.append('category', row.category);
    if (row.expires_on) body.append('expires_on', row.expires_on);
    try {
        const { data } = await api.post(`${props.base}/documents`, body, {
            onUploadProgress: (event) => { row.progress = event.total ? Math.round((event.loaded / event.total) * 100) : 0; },
        });
        row.status = 'done';
        emit('added', data.document);
    } catch (error) {
        row.status = 'failed';
        row.error = error.response?.status === 429 ? 'Too many at once. Wait a minute, then try again.' : errorText(error, 'The upload failed.');
    } finally {
        next();
    }
}

function finish() {
    const done = rows.value.filter((row) => row.status === 'done').length;
    if (!done) return;
    // What arrived leaves the list. What failed stays, with what was typed, to be tried again.
    rows.value = rows.value.filter((row) => row.status !== 'done');
    toast.add({
        severity: 'success',
        summary: `${done} ${done === 1 ? 'document' : 'documents'} ${props.waits ? 'sent for approval' : 'added'}`,
        detail: props.waits ? 'You are told when they are decided on.' : '',
        life: 3200,
    });
    if (!rows.value.length) visible.value = false;
}

const stateOf = (row) => ({
    ready: sizeLabel(row.file.size),
    queued: 'Waiting',
    uploading: row.progress < 100 ? `${row.progress}%` : 'Checking',
    done: 'Added',
    failed: row.error,
})[row.status];
</script>

<template>
    <Dialog v-model:visible="visible" modal :closable="!sending" :close-on-escape="!sending" :style="{ width: '44rem' }" class="smack-dialog">
        <template #header="{ headerId }">
            <div :id="headerId" class="dialog-title">
                <span class="dialog-icon"><i class="pi pi-upload" /></span>
                <div><strong>Add documents</strong><small>PDF, photo, Word or Excel, up to 10 MB each.</small></div>
            </div>
        </template>

        <div class="form-stack">
            <input ref="input" type="file" multiple :accept="DOCUMENT_ACCEPT" aria-label="Documents" hidden @change="pick">
            <button
                type="button"
                class="scan-drop"
                :class="{ over, small: rows.length }"
                :disabled="sending"
                @click="input?.click()"
                @dragover.prevent="over = true"
                @dragleave="over = false"
                @drop.prevent="drop"
            >
                <i :class="rows.length ? 'pi pi-plus' : 'pi pi-upload'" />
                <span>
                    <strong>{{ rows.length ? 'Add more' : 'Choose files, or drop them here' }}</strong>
                    <small v-if="!rows.length">Several at once is fine. You name each one and say what it is.</small>
                </span>
            </button>

            <ul v-if="rows.length" class="upload-files" aria-label="Documents to add">
                <li v-for="row in rows" :key="row.key" :class="row.status">
                    <span class="stat-icon" :class="row.status === 'failed' ? 'rose' : 'blue'"><i :class="row.status === 'failed' ? 'pi pi-exclamation-triangle' : isPicture(row.extension) ? 'pi pi-image' : 'pi pi-file'" aria-hidden="true" /></span>
                    <div class="upload-file-head">
                        <strong>{{ row.file.name }}</strong>
                        <small :role="row.status === 'failed' ? 'alert' : undefined">{{ stateOf(row) }}</small>
                    </div>
                    <Button icon="pi pi-times" text rounded size="small" severity="secondary" :disabled="isSending(row)" :aria-label="`Remove ${row.file.name}`" @click="remove(row)" />
                    <div class="upload-file-fields">
                        <div class="field">
                            <label :for="`document-name-${row.key}`">Name</label>
                            <InputText :id="`document-name-${row.key}`" v-model="row.name" maxlength="120" size="small" :invalid="!row.name.trim()" :disabled="isSending(row)" fluid />
                        </div>
                        <div class="field">
                            <label :id="`document-type-${row.key}`">Type</label>
                            <Select v-model="row.category" :options="kinds" option-label="label" option-value="value" size="small" :disabled="isSending(row)" :aria-labelledby="`document-type-${row.key}`" fluid />
                        </div>
                        <div class="field">
                            <label :for="`document-expires-${row.key}`">Expires (optional)</label>
                            <DateField v-model="row.expires_on" :input-id="`document-expires-${row.key}`" :disabled="isSending(row)" />
                        </div>
                    </div>
                    <ProgressBar v-if="row.status === 'uploading'" :value="row.progress" :show-value="false" class="upload-file-bar" :aria-label="`Uploading ${row.file.name}`" />
                </li>
            </ul>

            <Message v-if="problem" severity="warn" :closable="false">{{ problem }}</Message>
            <p v-if="waits" class="fine">Someone who approves documents looks at each one first. Until then you can open it and take it back. Once approved it is in the record.</p>

            <div class="dialog-actions">
                <Button label="Close" text severity="secondary" type="button" :disabled="sending" @click="visible = false" />
                <Button :label="ready.length > 1 ? `Upload ${ready.length} documents` : 'Upload'" icon="pi pi-upload" :loading="sending" :disabled="!ready.length || unnamed" @click="start" />
            </div>
        </div>
    </Dialog>
</template>
