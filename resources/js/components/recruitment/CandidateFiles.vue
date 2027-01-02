<script setup>
/** The CV of a candidate, and other papers that only recruiters see. */
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import { readCv } from '@/lib/cv';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { candidateFileItem, CV_ACCEPT, uploadCandidateFile } from '@/recruitment';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

const props = defineProps({ candidate: { type: Object, required: true } });
/** With the candidate as they are now, or with nothing when they have to be looked up again. */
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const { busy, send } = useChange(() => props.candidate.name, (data) => emit('changed', data?.candidate ?? null), { counts: false });
const picker = ref(null);
/** Whether the file being chosen is the CV, or another paper that only recruiters see. */
const kind = ref('cv');
const reading = ref(false);
const working = computed(() => reading.value || busy.value !== '');
const about = (file) => ({ cv: file.readable ? 'CV, can be read as text' : 'CV, no text in it', offer: 'Offer letter, for people who see offer amounts' })[file.kind] ?? 'Only recruiters see it';

function pick(what) {
    kind.value = what;
    picker.value.click();
}
async function upload(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    reading.value = true;
    const text = kind.value === 'cv' ? await readCv(file) : '';
    reading.value = false;
    send('file', () => uploadCandidateFile(office, props.candidate.ref, file, text, kind.value), kind.value === 'cv' ? 'The CV is added.' : 'The file is added.');
}
const open = (file) => ui.openMediaPreview({ items: [candidateFileItem(office, props.candidate.ref, file)], index: 0 });
function remove(file) {
    confirm.require({
        header: `Delete ${file.name}?`,
        message: 'The file is deleted for good.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => send('file', () => api.delete(`/workspaces/${office.slug}/recruitment/candidates/${props.candidate.ref}/files/${file.ref}`), 'The file is deleted.'),
    });
}
</script>

<template>
    <ul v-if="candidate.files.length" class="record-files">
        <li v-for="file in candidate.files" :key="file.ref">
            <i class="pi pi-file" aria-hidden="true" />
            <span class="two-lines"><button type="button" @click="open(file)">{{ file.name }}</button><small>{{ about(file) }}</small></span>
            <Button v-if="candidate.can.edit" icon="pi pi-trash" text size="small" severity="secondary" :aria-label="`Delete ${file.name}`" @click="remove(file)" />
        </li>
    </ul>
    <p v-else class="fine">No CV yet.</p>
    <template v-if="candidate.can.edit">
        <input ref="picker" type="file" class="sr-only" :accept="`${CV_ACCEPT},${HEIC_ACCEPT}`" aria-label="Choose a file" @change="upload">
        <div class="add">
            <Button label="Add CV" icon="pi pi-upload" size="small" severity="secondary" :loading="working && kind === 'cv'" :disabled="working" @click="pick('cv')" />
            <Button label="Other file" size="small" severity="secondary" :loading="working && kind === 'other'" :disabled="working" @click="pick('other')" />
        </div>
        <p class="fine">Interviewers open the CV, and it goes into their documents if they are hired. Other files, such as a reference, stay with the recruiters.</p>
    </template>
</template>

<style scoped>
.add {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 10px 0 8px;
}

.record-files li { padding: 3px 0; }
</style>
