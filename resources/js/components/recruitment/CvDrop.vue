<script setup>
import { computed, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { readCv } from '@/lib/cv';
import { guessCandidate, SOURCES } from '@/lib/recruitment';
import { CV_ACCEPT, uploadCandidateFile, useRecruitmentOptions } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/**
 * Many CVs at once: each file is a candidate. The names and contacts are read on this device and shown to
 * be checked, and nothing is saved before the person says so.
 */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ opening: { type: Object, default: null } });
const emit = defineEmits(['done']);
const office = useOfficeStore();
const toast = useToast();
const { options, loadOptions } = useRecruitmentOptions(office);
const MOST = 30;
const MAX_BYTES = 10 * 1024 * 1024;
const TYPES = /\.(pdf|docx?|jpe?g|png|webp)$/i;
const rows = ref([]);
const source = ref(null);
const chosen = ref(null);
const reading = ref(false);
const busy = ref(false);
const over = ref(false);
const picker = ref(null);
let next = 0;
const openings = computed(() => options.value?.openings ?? []);
const left = computed(() => rows.value.filter((row) => row.state !== 'done'));
const ready = computed(() => left.value.length > 0 && left.value.every((row) => row.name.trim()));

watch(visible, (on) => {
    if (!on) return;
    loadOptions();
    rows.value = [];
    source.value = null;
    chosen.value = props.opening?.ref ?? null;
});
async function take(list) {
    const files = await withoutHeicToast(list, toast);
    const fits = files.filter((file) => TYPES.test(file.name) && file.size <= MAX_BYTES).slice(0, MOST - rows.value.length);
    if (fits.length < files.length) toast.add({ severity: 'warn', summary: 'Some files were left out', detail: `Use PDF, Word or picture files up to 10 MB, ${MOST} at a time.`, life: 5000 });
    reading.value = true;
    for (const file of fits) {
        const text = await readCv(file);
        rows.value.push({ id: ++next, file, text, ...guessCandidate(text, file.name), state: 'new', problem: '', ref: '' });
    }
    reading.value = false;
}
function dropped(event) {
    over.value = false;
    take([...event.dataTransfer.files]);
}
function picked(event) {
    take([...event.target.files]);
    event.target.value = '';
}
const remove = (row) => { rows.value = rows.value.filter((item) => item.id !== row.id); };

/** One after the other: each is a candidate and then a file, and a company's storage takes its time. */
async function save() {
    busy.value = true;
    const base = `/workspaces/${office.slug}/recruitment/candidates`;
    for (const row of left.value) {
        row.state = 'saving';
        row.problem = '';
        try {
            // Once the candidate is there, trying again is only the file: a second candidate would be someone twice.
            row.ref ||= (await api.post(base, { name: row.name.trim(), email: row.email.trim() || null, phone: row.phone.trim() || null, source: source.value, opening: chosen.value || undefined })).data.candidate.ref;
            await uploadCandidateFile(office, row.ref, row.file, row.text);
            row.state = 'done';
        } catch (error) {
            row.state = 'failed';
            row.problem = errorText(error);
        }
    }
    busy.value = false;
    const added = rows.value.filter((row) => row.state === 'done').length;
    if (added) emit('done');
    if (!left.value.length) {
        toast.add({ severity: 'success', summary: 'Candidates', detail: added === 1 ? '1 candidate was added.' : `${added} candidates were added.`, life: 2600 });
        visible.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '52rem' }" class="smack-dialog" :closable="!busy">
        <template #header><div class="dialog-title"><div><strong>Add CVs</strong><small>{{ opening ? `Each file becomes a candidate for ${opening.title}.` : 'Each file becomes a candidate.' }}</small></div></div></template>
        <div class="form-stack">
            <div :class="['drop', { over }]" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="dropped">
                <input ref="picker" type="file" multiple class="sr-only" :accept="`${CV_ACCEPT},${HEIC_ACCEPT}`" aria-label="Choose CVs" @change="picked">
                <i class="pi pi-upload" aria-hidden="true" />
                <p>Drop CVs here, or <button type="button" class="text-link" @click="picker.click()">choose files</button></p>
                <small>PDF, Word or pictures, up to 10 MB each. A PDF is read on this device to find the name, email and phone.</small>
            </div>
            <p v-if="reading" class="fine">Reading the files…</p>
            <template v-if="rows.length">
                <div class="form-grid two">
                    <div v-if="!opening" class="field"><label id="drop-opening">Consider them for (optional)</label><Select v-model="chosen" :options="openings" option-label="title" option-value="ref" show-clear filter aria-labelledby="drop-opening" placeholder="Only add to the pool" fluid /></div>
                    <div class="field"><label id="drop-source">Where they came from (optional)</label><Select v-model="source" :options="SOURCES" option-label="label" option-value="value" show-clear aria-labelledby="drop-source" fluid /></div>
                </div>
                <ul class="files">
                    <li v-for="row in rows" :key="row.id" :class="row.state">
                        <div class="file"><i :class="['pi', row.state === 'done' ? 'pi-check-circle' : row.state === 'failed' ? 'pi-exclamation-circle' : 'pi-file']" aria-hidden="true" /><span>{{ row.file.name }}</span>
                            <Button v-if="row.state !== 'done' && !busy" icon="pi pi-times" text size="small" severity="secondary" :aria-label="`Leave out ${row.file.name}`" @click="remove(row)" />
                        </div>
                        <div v-if="row.state !== 'done'" class="fields">
                            <InputText v-model="row.name" maxlength="120" placeholder="Name" :aria-label="`Name in ${row.file.name}`" :disabled="busy || Boolean(row.ref)" :invalid="!row.name.trim()" fluid />
                            <InputText v-model="row.email" type="email" maxlength="190" placeholder="Email" :aria-label="`Email in ${row.file.name}`" :disabled="busy || Boolean(row.ref)" fluid />
                            <InputText v-model="row.phone" maxlength="40" placeholder="Phone" :aria-label="`Phone in ${row.file.name}`" :disabled="busy || Boolean(row.ref)" fluid />
                        </div>
                        <small v-if="row.problem" class="danger-text">{{ row.ref ? 'They were added, but not the file: ' : '' }}{{ row.problem }}</small>
                    </li>
                </ul>
                <p class="fine">Check each name and email: they were read from the file and can be wrong. Someone whose email is in the pool already keeps their profile and gets the new CV.</p>
            </template>
            <div class="dialog-actions">
                <Button label="Close" type="button" severity="secondary" :disabled="busy" @click="visible = false" />
                <Button :label="left.length === 1 ? 'Add 1 candidate' : left.length ? `Add ${left.length} candidates` : 'Add candidates'" :loading="busy" :disabled="!ready || reading" @click="save" />
            </div>
        </div>
    </Dialog>
</template>

<style scoped>
.drop {
    position: relative;
    display: grid;
    justify-items: center;
    gap: 4px;
    padding: 24px 18px;
    border: 1px dashed var(--line-field);
    border-radius: var(--radius-md);
    color: var(--muted);
    text-align: center;
}

.drop.over {
    border-color: var(--primary);
    background: var(--primary-soft);
}

.drop .pi { font-size: 18px; }
.drop p { color: var(--text); }
.drop small { max-width: 30rem; }

.files {
    margin: 0;
    padding: 0;
    border-top: 1px solid var(--line);
    list-style: none;
}

.files > li {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    padding: 10px 0;
    border-bottom: 1px solid var(--line-soft);
}

.file {
    display: flex;
    align-items: center;
    gap: 8px;
    min-height: var(--control-sm);
}

.file > .pi { color: var(--muted); }
.done .file > .pi { color: var(--success); }
.failed .file > .pi { color: var(--danger); }

.file > span {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.fields {
    display: grid;
    grid-template-columns: minmax(0, 1.1fr) minmax(0, 1.3fr) minmax(0, 0.9fr);
    gap: 8px;
}

@media (max-width: 640px) {
    .fields { grid-template-columns: minmax(0, 1fr); }
}
</style>
