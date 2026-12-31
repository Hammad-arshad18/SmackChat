<script setup>
/** A candidate beside a list: who they are, the CV, and how far they are in each opening. What a recruiter does every day is done from here. */
import { computed } from 'vue';
import api from '@/api';
import ApplicationCard from '@/components/recruitment/ApplicationCard.vue';
import CandidateActions from '@/components/recruitment/CandidateActions.vue';
import CandidateFacts from '@/components/recruitment/CandidateFacts.vue';
import CandidateFiles from '@/components/recruitment/CandidateFiles.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import { useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({
    candidate: { type: String, required: true },
    // Of the opening whose list this is beside: that one comes first.
    opening: { type: String, default: null },
});
const emit = defineEmits(['close', 'changed']);
const office = useOfficeStore();
const { record, failed, load } = useRecord('smack-recruitment', () => props.candidate, async (wanted) => (await api.get(`/workspaces/${office.slug}/recruitment/candidates/${wanted}`)).data.candidate);
const applications = computed(() => [...record.value.applications].sort((a, b) => (b.opening.ref === props.opening) - (a.opening.ref === props.opening)));

function take(candidate) {
    if (candidate) record.value = candidate;
    else load();
    emit('changed');
}
/** A change of one application shows at once. The rest looks again: a hire changes what can be done with the candidate. */
function changed(row) {
    if (row) record.value = { ...record.value, applications: record.value.applications.map((application) => (application.ref === row.ref ? row : application)) };
    take(null);
}
</script>

<template>
    <UiPeek :title="record?.name || 'Candidate'" :to="`/w/${office.slug}/recruitment/candidates/${candidate}`" wide @close="emit('close')">
        <p v-if="failed" class="peek-part first">{{ failed }}</p>
        <div v-else-if="!record" class="peek-waiting" aria-busy="true"><Skeleton height="52px" /><Skeleton height="32px" /><Skeleton height="200px" /></div>
        <template v-else>
            <div class="peek-part first">
                <div class="record-head"><PersonAvatar :name="record.name" size="xlarge" /><div><h2>{{ record.name }}</h2><p v-if="record.headline">{{ record.headline }}</p></div></div>
                <CandidateActions :candidate="record" beside @changed="take" @deleted="emit('close'); emit('changed')" />
            </div>
            <ApplicationCard v-for="application in applications" :key="application.ref" :application="application" beside @changed="changed" />
            <p v-if="!applications.length" class="peek-part muted">In the pool, and not considered for an opening right now.</p>
            <section class="peek-part"><h3>CV and files</h3><CandidateFiles :candidate="record" @changed="take" /></section>
            <section class="peek-part"><h3>Details</h3><CandidateFacts :candidate="record" /></section>
        </template>
    </UiPeek>
</template>
