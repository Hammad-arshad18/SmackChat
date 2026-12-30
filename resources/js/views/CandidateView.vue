<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import ApplicationCard from '@/components/recruitment/ApplicationCard.vue';
import CandidateForm from '@/components/recruitment/CandidateForm.vue';
import { readCv } from '@/lib/cv';
import { sourceLabel } from '@/lib/recruitment';
import { candidateFileItem, CV_ACCEPT, uploadCandidateFile, useRecruitmentOptions, useRecruitmentRefresh } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** One candidate: who they are, their CV, and each opening they are considered for. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const { options, loadOptions } = useRecruitmentOptions(office);
const candidate = ref(null);
const failed = ref('');
const busy = ref('');
const editing = ref(false);
const picker = ref(null);
/** Whether the file being chosen is the CV, or another paper that only recruiters see. */
const kind = ref('cv');
function pick(what) {
    kind.value = what;
    picker.value.click();
}
const adding = ref(null);
const base = computed(() => `/workspaces/${office.slug}/recruitment/candidates/${route.params.candidate}`);
const facts = computed(() => [
    ['Email', candidate.value.email],
    ['Phone', candidate.value.phone],
    ['Current job', candidate.value.headline],
    ['Lives in', candidate.value.location],
    ['Came from', sourceLabel(candidate.value.source)],
].filter(([, value]) => value));
/** Openings they are not considered for yet. */
const free = computed(() => (options.value?.openings ?? []).filter((opening) => !candidate.value.applications.some((application) => application.opening.ref === opening.ref)));

useRecruitmentRefresh(load);
watch(() => route.params.candidate, (next) => {
    if (!next) return;
    candidate.value = null;
    load();
});
async function load() {
    const wanted = route.params.candidate;
    try {
        const { data } = await api.get(base.value);
        if (wanted === route.params.candidate) {
            candidate.value = data.candidate;
            failed.value = '';
            if (data.candidate.can.edit && !options.value) loadOptions();
        }

        return true;
    } catch (error) {
        if (wanted === route.params.candidate && !candidate.value) failed.value = errorText(error);

        return false;
    }
}
/** A change of one application answers with that application, which shows at once. The rest of the page looks again: a hire changes what can be done with the candidate. */
function changed(row) {
    if (row) candidate.value = { ...candidate.value, applications: candidate.value.applications.map((application) => (application.ref === row.ref ? row : application)) };
    load();
}
async function work(key, send, done) {
    const wanted = route.params.candidate;
    busy.value = key;
    try {
        const { data } = await send();
        if (data.candidate && wanted === route.params.candidate) candidate.value = data.candidate;
        if (done) toast.add({ severity: 'success', summary: candidate.value?.name ?? 'Candidate', detail: done, life: 2400 });

        return data;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Candidate', detail: errorText(error), life: 5000 });
        load();

        return null;
    } finally {
        busy.value = '';
    }
}
async function upload(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    busy.value = 'file';
    const text = kind.value === 'cv' ? await readCv(file) : '';
    work('file', () => uploadCandidateFile(office, route.params.candidate, file, text, kind.value), kind.value === 'cv' ? 'The CV is added.' : 'The file is added.');
}
const open = (file) => ui.openMediaPreview({ items: [candidateFileItem(office, route.params.candidate, file)], index: 0 });
function removeFile(file) {
    confirm.require({
        header: `Delete ${file.name}?`,
        message: 'The file is deleted for good.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => work('file', () => api.delete(`${base.value}/files/${file.ref}`), 'The file is deleted.'),
    });
}
async function consider() {
    const data = await work('apply', () => api.post(`/workspaces/${office.slug}/recruitment/applications`, { candidate: candidate.value.ref, opening: adding.value }), 'Added to the opening.');
    if (data) {
        adding.value = null;
        load();
    }
}
function remove() {
    confirm.require({
        header: `Delete ${candidate.value.name}?`,
        message: 'Their profile, files, applications, interviews and everything written about them are deleted for good.',
        rejectProps: { label: 'Keep them', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete candidate', severity: 'danger' },
        accept: async () => {
            if (await work('delete', () => api.delete(base.value), '')) router.replace({ path: `/w/${office.slug}/recruitment`, query: { tab: 'candidates' } });
        },
    });
}
</script>

<template>
    <div class="page asset-page asset-one">
        <Button label="Candidates" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push({ path: `/w/${office.slug}/recruitment`, query: { tab: 'candidates' } })" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!candidate" height="16rem" border-radius="22px" />
        <template v-else>
            <section class="panel asset-head">
                <div class="asset-title"><PersonAvatar :name="candidate.name" size="large" /><h1>{{ candidate.name }}</h1></div>
                <div class="asset-actions">
                    <Button v-if="candidate.can.edit" label="Edit details" icon="pi pi-pencil" size="small" severity="secondary" outlined @click="editing = true" />
                    <Button v-if="candidate.person && office.can('employees.view')" label="Employee page" icon="pi pi-id-card" size="small" severity="secondary" outlined @click="router.push(`/w/${office.slug}/members/${candidate.person}`)" />
                    <Button v-if="candidate.can.delete" label="Delete candidate" size="small" severity="danger" text :loading="busy === 'delete'" @click="remove" />
                </div>
            </section>
            <div class="asset-columns">
                <div class="asset-side">
                    <ApplicationCard v-for="application in candidate.applications" :key="application.ref" :application="application" @changed="changed" />
                    <section v-if="!candidate.applications.length" class="panel"><div class="empty-mini"><i class="pi pi-briefcase" /><p>In the pool, and not considered for an opening right now.</p></div></section>
                    <section v-if="candidate.can.edit && free.length" class="panel">
                        <header class="card-head"><h2>Consider for another opening</h2></header>
                        <form class="recruit-note" @submit.prevent="consider">
                            <Select v-model="adding" :options="free" option-label="title" option-value="ref" filter placeholder="Choose an opening" aria-label="Opening" fluid />
                            <Button label="Add" type="submit" size="small" :loading="busy === 'apply'" :disabled="!adding" />
                        </form>
                    </section>
                </div>
                <div class="asset-side">
                    <section class="panel">
                        <header class="card-head"><h2>CV and files</h2>
                            <template v-if="candidate.can.edit">
                                <input ref="picker" type="file" class="sr-only" :accept="`${CV_ACCEPT},${HEIC_ACCEPT}`" aria-label="Choose a file" @change="upload">
                                <span class="asset-actions">
                                    <Button label="Add CV" icon="pi pi-upload" size="small" severity="secondary" outlined :loading="busy === 'file'" @click="pick('cv')" />
                                    <Button label="Other file" size="small" severity="secondary" text :disabled="busy === 'file'" @click="pick('other')" />
                                </span>
                            </template>
                        </header>
                        <ul v-if="candidate.files.length" class="asset-list">
                            <li v-for="file in candidate.files" :key="file.ref">
                                <span class="stat-icon"><i class="pi pi-file" aria-hidden="true" /></span>
                                <div class="setting-copy"><strong><button type="button" class="text-link" @click="open(file)">{{ file.name }}</button></strong><small>{{ file.kind === 'cv' ? (file.readable ? 'CV · can be read as text' : 'CV · no text in it') : file.kind === 'offer' ? 'Offer letter · for people who see offer amounts' : 'Only recruiters see it' }}</small></div>
                                <Button v-if="candidate.can.edit" icon="pi pi-trash" text rounded size="small" severity="secondary" :aria-label="`Delete ${file.name}`" @click="removeFile(file)" />
                            </li>
                        </ul>
                        <div v-else class="empty-mini"><i class="pi pi-file" /><p>No CV yet.</p></div>
                        <p v-if="candidate.can.edit" class="fine">Interviewers open the CV, and it goes into their documents if they are hired. Other files, such as a reference, stay with the recruiters.</p>
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>Details</h2></header>
                        <div v-if="facts.length" class="detail-rows"><div v-for="[name, value] in facts" :key="name"><span>{{ name }}</span><strong>{{ value }}</strong></div></div>
                        <p v-if="candidate.link"><a :href="candidate.link" target="_blank" rel="noopener noreferrer" class="text-link">{{ candidate.link }}</a></p>
                        <p v-if="candidate.notes" class="leave-reason asset-note">{{ candidate.notes }}</p>
                        <p v-if="!facts.length && !candidate.link && !candidate.notes" class="fine">Nothing but the name yet.</p>
                    </section>
                </div>
            </div>
        </template>
        <CandidateForm v-if="candidate" v-model:visible="editing" :candidate="candidate" @saved="(row) => { candidate = row; }" />
    </div>
</template>
