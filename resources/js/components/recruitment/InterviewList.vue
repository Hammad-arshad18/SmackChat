<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import InterviewPeek from '@/components/recruitment/InterviewPeek.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiFaces from '@/components/ui/UiFaces.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { interviewTime, kindLabel } from '@/lib/recruitment';
import { interviewState } from '@/recruitment';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { openBeside } from '@/page';

/** The interviews someone takes part in, and for recruiters everyone's, by date. Changing one is on the candidate's page. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const sees = computed(() => Boolean(office.workspace.recruitment?.sees));
const of = ref('mine');
const show = ref('coming');
const whose = [{ value: 'mine', label: 'Mine' }, { value: 'all', label: 'Everyone\'s' }];
const filters = [{ value: 'coming', label: 'Open' }, { value: 'past', label: 'Done and cancelled' }];
const list = useRecords('smack-recruitment', {
    path: () => `/workspaces/${office.slug}/recruitment/interviews`,
    params: () => ({ of: sees.value ? of.value : 'mine', show: show.value }),
    key: 'interviews',
});
const empty = computed(() => (show.value !== 'coming' ? 'Nothing here yet.' : of.value === 'all' && sees.value ? 'No interviews are planned.' : 'You have no interviews to take part in.'));
const panel = (row) => row.panel.map((seat) => seat.user).filter(Boolean);
const given = (row) => `${row.panel.filter((seat) => seat.given).length} of ${row.panel.length}`;
const state = (row) => interviewState(row);

const opened = computed(() => route.query.interview || null);
const open = (ref) => openBeside(router, route, 'interview', ref);
</script>

<template>
    <UiSplit>
        <UiBar v-if="sees || office.can('recruitment.setup')"><slot /><template #end><slot name="end" /></template></UiBar>
        <UiBar>
            <UiSegment v-model="show" :options="filters" aria-label="Which interviews" />
            <UiSegment v-if="sees" v-model="of" :options="whose" aria-label="Whose interviews" />
            <span v-if="list.rows" class="count-note">{{ list.rows.length === 1 ? '1 interview' : `${list.rows.length} interviews` }}</span>
        </UiBar>
        <UiRecords v-slot="{ sortable }" :list="list" :opened="opened" icon="pi pi-calendar" :empty="empty" :min-width="opened ? '700px' : '900px'" @open="(row) => open(row.ref)">
            <Column field="starts_at" header="When" :sortable="sortable" class="nowrap"><template #body="{ data }">{{ interviewTime(data.starts_at, office.workspace.timezone) }}</template></Column>
            <Column field="candidate.name" header="Candidate" :sortable="sortable" class="wide-cell">
                <template #body="{ data }"><button type="button" class="who" :aria-label="`Open the interview with ${data.candidate.name}`" @click.stop="open(data.ref)"><PersonAvatar :name="data.candidate.name" /><span class="two-lines"><strong>{{ data.candidate.name }}</strong><small v-if="data.candidate.headline">{{ data.candidate.headline }}</small></span></button></template>
            </Column>
            <Column field="opening.title" header="Job" :sortable="sortable" />
            <Column v-if="!opened" field="kind" header="How" :sortable="sortable" class="nowrap"><template #body="{ data }">{{ kindLabel(data.kind) }}, {{ data.minutes }} min</template></Column>
            <Column header="Interviewers"><template #body="{ data }"><UiFaces :people="panel(data)" /><span class="sr-only">{{ panel(data).map((person) => person.name).join(', ') }}</span></template></Column>
            <Column v-if="!opened" header="Feedback" class="nowrap"><template #body="{ data }">{{ data.status === 'cancelled' ? '' : given(data) }}</template></Column>
            <Column header="State" class="nowrap"><template #body="{ data }"><UiState :tone="toneOf(state(data).severity)">{{ state(data).label }}</UiState></template></Column>
        </UiRecords>

        <template v-if="opened" #peek><InterviewPeek :key="opened" :interview="opened" @close="open()" @changed="list.load()" /></template>
    </UiSplit>
</template>
