<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import CandidateForm from '@/components/recruitment/CandidateForm.vue';
import CandidatePool from '@/components/recruitment/CandidatePool.vue';
import CvDrop from '@/components/recruitment/CvDrop.vue';
import InterviewList from '@/components/recruitment/InterviewList.vue';
import OpeningForm from '@/components/recruitment/OpeningForm.vue';
import OpeningList from '@/components/recruitment/OpeningList.vue';
import { useOfficeStore } from '@/stores/office';

/** Recruitment. Recruiters have the openings, the pool and every interview. A colleague who only interviews has their own interviews. */
const VIEWS = { openings: OpeningList, candidates: CandidatePool, interviews: InterviewList };
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const sees = computed(() => Boolean(office.workspace.recruitment?.sees));
const manages = computed(() => office.can('recruitment.manage'));
const tabs = computed(() => (sees.value
    ? [{ value: 'openings', label: 'Openings' }, { value: 'candidates', label: 'Candidates' }, { value: 'interviews', label: 'Interviews' }]
    : [{ value: 'interviews', label: 'Interviews' }]));
const current = computed(() => tabs.value.find((tab) => tab.value === route.query.tab) || tabs.value[0]);
const opening = ref(false);
const adding = ref(false);
const dropping = ref(false);
/** The list under the dialog looks again, also in a tab that hears no live events. */
const reload = () => window.dispatchEvent(new CustomEvent('smack-recruitment'));
</script>

<template>
    <component :is="VIEWS[current.value]" :key="current.value">
        <UiSegment v-if="tabs.length > 1" :model-value="current.value" :options="tabs" aria-label="Part of recruitment" @update:model-value="(value) => router.push({ query: { tab: value } })" />
        <template #end>
            <Button v-if="office.can('recruitment.setup')" label="Set up" icon="pi pi-sliders-h" severity="secondary" @click="router.push(`/w/${office.slug}/settings#recruitment`)" />
            <Button v-if="manages && current.value === 'openings'" label="New opening" icon="pi pi-plus" @click="opening = true" />
            <template v-if="manages && current.value === 'candidates'">
                <Button label="Add CVs" icon="pi pi-upload" severity="secondary" @click="dropping = true" />
                <Button label="Add candidate" icon="pi pi-plus" @click="adding = true" />
            </template>
        </template>
    </component>
    <OpeningForm v-model:visible="opening" @saved="(row) => router.push(`/w/${office.slug}/recruitment/openings/${row.ref}`)" />
    <CandidateForm v-model:visible="adding" @saved="(row) => { reload(); router.replace({ query: { tab: 'candidates', candidate: row.ref } }); }" />
    <CvDrop v-model:visible="dropping" @done="reload" />
</template>
