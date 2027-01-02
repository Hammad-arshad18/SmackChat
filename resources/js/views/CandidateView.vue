<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '@/api';
import ApplicationCard from '@/components/recruitment/ApplicationCard.vue';
import CandidateActions from '@/components/recruitment/CandidateActions.vue';
import CandidateFacts from '@/components/recruitment/CandidateFacts.vue';
import CandidateFiles from '@/components/recruitment/CandidateFiles.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import { usePageName } from '@/page';
import { useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';

/** One candidate: who they are, their CV, and each opening they are considered for. CandidatePeek.vue shows the same beside a list. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const { record: candidate, failed, load } = useRecord('smack-recruitment', () => route.params.candidate, async (wanted) => (await api.get(`/workspaces/${office.slug}/recruitment/candidates/${wanted}`)).data.candidate);
const pool = computed(() => ({ path: `/w/${office.slug}/recruitment`, query: { tab: 'candidates' } }));
/** Someone who is in one opening is a page of that opening, everyone else of the pool. */
usePageName(() => {
    if (!candidate.value) return null;
    const [first, second] = candidate.value.applications;

    return { title: candidate.value.name, ...(first && !second ? { parent: first.opening.title, to: `/w/${office.slug}/recruitment/openings/${first.opening.ref}` } : { parent: 'Candidates', to: pool.value }) };
});

function take(next) {
    // Not of someone whose page was left meanwhile.
    if (next && next.ref !== candidate.value?.ref) return;
    if (next) candidate.value = next;
    else load();
}
/** A change of one application answers with that application, which shows at once. The rest of the page looks again: a hire changes what can be done with the candidate. */
function changed(row) {
    if (row) candidate.value = { ...candidate.value, applications: candidate.value.applications.map((application) => (application.ref === row.ref ? row : application)) };
    load();
}
</script>

<template>
    <div class="page">
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button as="router-link" :to="pool" label="All candidates" size="small" severity="secondary" /></template></UiNotice>
        <Skeleton v-else-if="!candidate" height="16rem" />
        <template v-else>
            <UiBar>
                <span class="who"><PersonAvatar :name="candidate.name" size="large" /><span class="two-lines"><strong>{{ candidate.name }}</strong><small v-if="candidate.headline">{{ candidate.headline }}</small></span></span>
                <template #end><CandidateActions :candidate="candidate" @changed="take" @deleted="router.replace(pool)" /></template>
            </UiBar>
            <div class="record-columns">
                <div>
                    <ApplicationCard v-for="application in candidate.applications" :key="application.ref" :application="application" @changed="changed" />
                    <UiPanel v-if="!candidate.applications.length" flush><UiEmpty icon="pi pi-briefcase">In the pool, and not considered for an opening right now.</UiEmpty></UiPanel>
                </div>
                <div>
                    <UiPanel title="CV and files"><CandidateFiles :candidate="candidate" @changed="take" /></UiPanel>
                    <UiPanel title="Details"><CandidateFacts :candidate="candidate" /></UiPanel>
                </div>
            </div>
        </template>
    </div>
</template>
