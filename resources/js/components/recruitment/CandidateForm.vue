<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { readCv } from '@/lib/cv';
import { guessCandidate, SOURCES } from '@/lib/recruitment';
import { CV_ACCEPT, uploadCandidateFile, useRecruitmentOptions } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/**
 * One candidate: a new one, with `candidate` the details of one that is there. A CV that is chosen is read
 * on this device to fill in the name and the contacts, which the person checks before saving.
 */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ candidate: { type: Object, default: null }, opening: { type: Object, default: null } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const toast = useToast();
const { options, loadOptions } = useRecruitmentOptions(office);
const busy = ref(false);
const reading = ref(false);
const picker = ref(null);
const cv = ref(null);
const FIELDS = ['name', 'email', 'phone', 'headline', 'location', 'link', 'notes'];
const form = reactive({ name: '', email: '', phone: '', headline: '', location: '', link: '', notes: '', source: null, opening: null });
const openings = computed(() => options.value?.openings ?? []);

watch(visible, (on) => {
    if (!on) return;
    loadOptions();
    cv.value = null;
    FIELDS.forEach((key) => { form[key] = props.candidate?.[key] ?? ''; });
    form.source = props.candidate?.source ?? null;
    form.opening = props.opening?.ref ?? null;
});
/** Only what is still empty is filled in: what someone typed stays. */
async function chose(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    reading.value = true;
    const text = await readCv(file);
    reading.value = false;
    cv.value = { file, text };
    const found = guessCandidate(text, file.name);
    ['name', 'email', 'phone'].forEach((key) => { if (!form[key].trim()) form[key] = found[key]; });
}
async function save() {
    busy.value = true;
    const body = { ...Object.fromEntries(FIELDS.map((key) => [key, form[key].trim() || null])), source: form.source };
    const base = `/workspaces/${office.slug}/recruitment/candidates`;
    try {
        let { data } = props.candidate ? await api.put(`${base}/${props.candidate.ref}`, body) : await api.post(base, { ...body, opening: form.opening || undefined });
        if (cv.value) {
            try {
                data = { ...data, ...(await uploadCandidateFile(office, data.candidate.ref, cv.value.file, cv.value.text)).data };
            } catch (error) {
                toast.add({ severity: 'error', summary: 'The CV was not added', detail: errorText(error), life: 6000 });
            }
        }
        toast.add({ severity: data.known ? 'info' : 'success', summary: data.candidate.name, detail: data.known ? 'Someone with this email was in the pool already. This is their profile.' : 'Saved.', life: data.known ? 5000 : 2200 });
        visible.value = false;
        emit('saved', data.candidate);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Candidate', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '38rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>{{ candidate ? candidate.name : 'Add a candidate' }}</strong><small>{{ candidate ? 'Their details' : opening ? `For ${opening.title}` : 'One profile for each person, whatever they apply for.' }}</small></div></div></template>
        <form class="form-stack" @submit.prevent="save">
            <div v-if="!candidate" class="cv-pick">
                <input ref="picker" type="file" class="sr-only" :accept="`${CV_ACCEPT},${HEIC_ACCEPT}`" aria-label="Choose a CV" @change="chose">
                <Button :label="cv ? 'Choose another CV' : 'Choose their CV'" icon="pi pi-file" type="button" size="small" severity="secondary" :loading="reading" @click="picker.click()" />
                <span class="fine">{{ cv ? cv.file.name : 'A PDF is read here to fill in the name and contacts. Check them.' }}</span>
            </div>
            <div class="form-grid two">
                <div class="field"><label for="candidate-name">Name</label><InputText id="candidate-name" v-model="form.name" maxlength="120" autocomplete="off" fluid /></div>
                <div class="field"><label for="candidate-email">Email</label><InputText id="candidate-email" v-model="form.email" type="email" maxlength="190" autocomplete="off" fluid /></div>
                <div class="field"><label for="candidate-phone">Phone (optional)</label><InputText id="candidate-phone" v-model="form.phone" maxlength="40" autocomplete="off" fluid /></div>
                <div class="field"><label id="candidate-source">Where they came from (optional)</label><Select v-model="form.source" :options="SOURCES" option-label="label" option-value="value" show-clear aria-labelledby="candidate-source" fluid /></div>
                <div class="field"><label for="candidate-headline">Current job (optional)</label><InputText id="candidate-headline" v-model="form.headline" maxlength="160" placeholder="Designer at Acme" autocomplete="off" fluid /></div>
                <div class="field"><label for="candidate-location">Where they live (optional)</label><InputText id="candidate-location" v-model="form.location" maxlength="120" autocomplete="off" fluid /></div>
            </div>
            <div class="field"><label for="candidate-link">LinkedIn or portfolio (optional)</label><InputText id="candidate-link" v-model="form.link" type="url" maxlength="300" placeholder="https://" autocomplete="off" fluid /></div>
            <div v-if="!candidate && !opening && openings.length" class="field"><label id="candidate-opening">Consider for (optional)</label><Select v-model="form.opening" :options="openings" option-label="title" option-value="ref" show-clear filter aria-labelledby="candidate-opening" placeholder="Only add to the pool" fluid /></div>
            <div class="field"><label for="candidate-notes">Notes (optional)</label><Textarea id="candidate-notes" v-model="form.notes" rows="2" maxlength="4000" auto-resize fluid /><p class="fine">Only people who recruit see them. Interviewers do not.</p></div>
            <p v-if="!form.email.trim()" class="fine">Without an email they cannot be invited to interviews by email, or hired.</p>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="visible = false" />
                <Button :label="candidate ? 'Save' : 'Add'" type="submit" :loading="busy" :disabled="!form.name.trim() || reading" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.cv-pick {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    padding: 12px;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
}

.cv-pick .fine {
    flex: 1 1 12rem;
    overflow-wrap: anywhere;
}
</style>
