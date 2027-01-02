<script setup>
/** What can be done with a candidate as a person: another opening, their details, their page once they work here, and deleting them. */
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import CandidateForm from '@/components/recruitment/CandidateForm.vue';
import UiActions from '@/components/ui/UiActions.vue';
import { candidateFileItem, useRecruitmentOptions } from '@/recruitment';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

const props = defineProps({ candidate: { type: Object, required: true }, beside: { type: Boolean, default: false } });
/** `changed` has the candidate as they are now, or nothing when they have to be looked up again. */
const emit = defineEmits(['changed', 'deleted']);
const office = useOfficeStore();
const ui = useUiStore();
const router = useRouter();
const confirm = useConfirm();
const { options, loadOptions } = useRecruitmentOptions(office);
const { busy, send } = useChange(() => props.candidate.name, () => emit('changed', null), { counts: false });
const deleting = useChange(() => props.candidate.name, (data) => (data ? emit('deleted') : emit('changed', null)), { counts: false });
const base = computed(() => `/workspaces/${office.slug}/recruitment`);
const editing = ref(false);
const considering = ref(false);
const opening = ref(null);
/** Openings they are not considered for yet. */
const free = computed(() => (options.value?.openings ?? []).filter((row) => !props.candidate.applications.some((application) => application.opening.ref === row.ref)));
if (props.candidate.can.edit && !options.value) loadOptions();

async function consider() {
    if (await send('apply', () => api.post(`${base.value}/applications`, { candidate: props.candidate.ref, opening: opening.value }), 'Added to the opening.')) considering.value = false;
}
function remove() {
    confirm.require({
        header: `Delete ${props.candidate.name}?`,
        message: 'Their profile, files, applications, interviews and everything written about them are deleted for good.',
        rejectProps: { label: 'Keep them', severity: 'secondary' },
        acceptProps: { label: 'Delete candidate', severity: 'danger' },
        accept: () => deleting.send('delete', () => api.delete(`${base.value}/candidates/${props.candidate.ref}`)),
    });
}
const actions = computed(() => {
    const { can, person, files } = props.candidate;
    const cv = files.findLast((file) => file.kind === 'cv');

    return [
        // On their page the files are beside it already.
        props.beside && cv && { key: 'cv', label: 'Open CV', icon: 'pi pi-file', run: () => ui.openMediaPreview({ items: [candidateFileItem(office, props.candidate.ref, cv)], index: 0 }) },
        can.edit && { key: 'edit', label: 'Edit details', icon: 'pi pi-pencil', run: () => { editing.value = true; } },
        can.edit && free.value.length && { key: 'apply', label: 'Add to an opening', icon: 'pi pi-briefcase', run: () => { opening.value = null; considering.value = true; } },
        person && office.can('employees.view') && { key: 'person', label: 'Employee page', icon: 'pi pi-id-card', run: () => router.push(`/w/${office.slug}/members/${person}`) },
        can.delete && { key: 'delete', label: 'Delete candidate', icon: 'pi pi-trash', danger: true, run: remove },
    ].filter(Boolean);
});
</script>

<template>
    <UiActions :actions="actions" :of="candidate.name" :busy="deleting.busy.value || busy" :beside="beside" />
    <CandidateForm v-model:visible="editing" :candidate="candidate" @saved="(row) => emit('changed', row)" />
    <Dialog v-model:visible="considering" modal :style="{ width: '28rem' }" class="smack-dialog" :header="candidate.applications.length ? 'Consider for another opening' : 'Consider for an opening'">
        <form class="form-stack" @submit.prevent="consider">
            <div class="field"><label id="consider-opening">Opening</label><Select v-model="opening" :options="free" option-label="title" option-value="ref" filter placeholder="Choose an opening" aria-labelledby="consider-opening" fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="considering = false" />
                <Button label="Add" type="submit" :loading="busy === 'apply'" :disabled="!opening" />
            </div>
        </form>
    </Dialog>
</template>
