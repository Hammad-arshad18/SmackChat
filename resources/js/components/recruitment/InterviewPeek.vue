<script setup>
/**
 * An interview beside the list, for whoever takes part: when and where, the CV, and the feedback. A
 * recruiter also gets from here to the candidate, where it is moved or cancelled.
 */
import { computed, ref } from 'vue';
import api from '@/api';
import FeedbackDialog from '@/components/recruitment/FeedbackDialog.vue';
import InterviewSeats from '@/components/recruitment/InterviewSeats.vue';
import UiActions from '@/components/ui/UiActions.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { interviewTime, kindLabel } from '@/lib/recruitment';
import { candidateFileItem, downloadInterview, interviewState } from '@/recruitment';
import { toneOf, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

const props = defineProps({ interview: { type: String, required: true } });
const emit = defineEmits(['close', 'changed']);
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const giving = ref(null);
const { record, failed, load } = useRecord('smack-recruitment', () => props.interview, async (wanted) => (await api.get(`/workspaces/${office.slug}/recruitment/interviews/${wanted}`)).data.interview);
const state = computed(() => interviewState(record.value));
const isLink = computed(() => /^https?:\/\//i.test(record.value.place || ''));
const facts = computed(() => [
    { label: 'When', value: interviewTime(record.value.starts_at, office.workspace.timezone) },
    { label: 'How', value: `${kindLabel(record.value.kind)}, ${record.value.minutes} min` },
    { label: 'Where', value: isLink.value ? '' : record.value.place },
    { label: 'Job', value: record.value.opening.title },
    { label: 'Department', value: record.value.opening.department },
    { label: 'Round', value: record.value.round },
]);
const openCv = (file) => ui.openMediaPreview({ items: [candidateFileItem(office, record.value.candidate.ref, file)], index: 0 });
const calendar = () => downloadInterview(office, record.value).catch((error) => toast.add({ severity: 'error', summary: 'Calendar', detail: error.message, life: 5000 }));
const actions = computed(() => {
    const { can, mine, status, candidate } = record.value;

    return [
        can.feedback && { key: 'feedback', label: mine?.given ? 'Change my feedback' : 'Give feedback', icon: 'pi pi-comment', run: () => { giving.value = record.value; } },
        ...candidate.files.map((file) => ({ key: file.ref, label: 'Open CV', icon: 'pi pi-file', run: () => openCv(file) })),
        status !== 'cancelled' && { key: 'calendar', label: 'Add to calendar', icon: 'pi pi-calendar-plus', run: calendar },
    ].filter(Boolean);
});
/** After their own feedback they read the others'. */
function saved() {
    load();
    emit('changed');
}
</script>

<template>
    <UiPeek :title="record ? `Interview ${record.round}` : 'Interview'" :to="record?.application ? `/w/${office.slug}/recruitment/candidates/${record.candidate.ref}` : null" to-label="Open candidate" @close="emit('close')">
        <p v-if="failed" class="peek-part first">{{ failed }}</p>
        <div v-else-if="!record" class="peek-waiting" aria-busy="true"><Skeleton height="40px" /><Skeleton height="32px" /><Skeleton height="160px" /></div>
        <template v-else>
            <div class="peek-part first">
                <div class="record-head"><PersonAvatar :name="record.candidate.name" size="xlarge" /><div><h2>{{ record.candidate.name }}</h2><p v-if="record.candidate.headline">{{ record.candidate.headline }}</p></div></div>
                <UiActions :actions="actions" :of="record.candidate.name" beside />
            </div>
            <section class="peek-part">
                <h3>Interview</h3>
                <UiFacts :items="facts">
                    <div v-if="isLink"><dt>Link</dt><dd><a :href="record.place" target="_blank" rel="noopener noreferrer" class="text-link">{{ record.place }}</a></dd></div>
                    <div><dt>State</dt><dd><UiState :tone="toneOf(state.severity)">{{ state.label }}</UiState></dd></div>
                </UiFacts>
                <p v-if="record.note" class="record-note">{{ record.note }}</p>
            </section>
            <section class="peek-part"><h3 class="seats-title">Interviewers</h3><InterviewSeats :interview="record" /></section>
        </template>
        <FeedbackDialog v-model:interview="giving" @saved="saved" />
    </UiPeek>
</template>

<style scoped>
.seats-title.seats-title { margin-bottom: 10px; }
</style>
