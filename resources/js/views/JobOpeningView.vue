<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import CandidateForm from '@/components/recruitment/CandidateForm.vue';
import CandidatePeek from '@/components/recruitment/CandidatePeek.vue';
import CvDrop from '@/components/recruitment/CvDrop.vue';
import OpeningForm from '@/components/recruitment/OpeningForm.vue';
import OpeningPeek from '@/components/recruitment/OpeningPeek.vue';
import UiActions from '@/components/ui/UiActions.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { ASSISTANT } from '@/lib/assistant';
import { shortDay } from '@/lib/employees';
import { ACTIVE_STAGES, interviewTime, MATCH, matchSeverity, OFFER_STATUS, openingStatus, sourceLabel, stageOf, STAGES } from '@/lib/recruitment';
import { usePageName } from '@/page';
import { toneOf, useChange, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** One opening: its candidates stage by stage, with the one that is open beside them. Several can be moved, rejected or read by the AI at once. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const editing = ref(false);
const adding = ref(false);
const dropping = ref(false);
const picked = ref([]);
const progress = ref('');
const words = ref('');
const ACTIVE = 'active';
const stage = computed(() => (STAGES.some((item) => item.value === route.query.stage) ? route.query.stage : ACTIVE));
const base = computed(() => `/workspaces/${office.slug}/recruitment`);
/** The opening with its applications, as the server sends the two together. */
const { record, failed, load } = useRecord('smack-recruitment', () => route.params.opening, async (wanted) => (await api.get(`${base.value}/openings/${wanted}`)).data);
const opening = computed(() => record.value?.opening);
const rows = computed(() => record.value?.applications ?? []);
usePageName(() => (opening.value ? { title: opening.value.title, parent: 'Recruitment', to: `/w/${office.slug}/recruitment` } : null));

const manages = computed(() => Boolean(opening.value?.can.edit));
const active = (row) => ACTIVE_STAGES.some((item) => item.value === row.stage);
const tabs = computed(() => {
    const counts = opening.value.stages;

    return [
        { value: ACTIVE, label: 'Being considered', count: ACTIVE_STAGES.reduce((sum, item) => sum + counts[item.value], 0) },
        ...STAGES.map((item) => ({ value: item.value, label: item.label, count: counts[item.value] })).filter((item) => item.count || item.value === stage.value),
    ];
});
const inStage = computed(() => rows.value.filter((row) => (stage.value === ACTIVE ? active(row) : row.stage === stage.value)));
const shown = computed(() => {
    const needle = words.value.trim().toLowerCase();

    return needle ? inStage.value.filter((row) => `${row.candidate.name} ${row.candidate.headline || ''} ${row.candidate.email || ''}`.toLowerCase().includes(needle)) : inStage.value;
});
const chosen = computed(() => shown.value.filter((row) => picked.value.includes(row.ref)));
const movable = computed(() => chosen.value.filter(active));
const moves = computed(() => ACTIVE_STAGES.filter((item) => item.value !== 'offer').map((item) => ({ label: `Move to ${item.label}`, command: () => bulk(item.value) })));
const moveMenu = ref(null);
watch([stage, () => route.params.opening], () => { picked.value = []; });

const { busy, send } = useChange(() => opening.value?.title ?? 'Opening', (data) => {
    if (!data) load();
    // Not of an opening that was left meanwhile.
    else if (data.opening && data.opening.ref === opening.value?.ref) record.value = data;
}, { counts: false });
const setStatus = (status, done) => send('status', () => api.post(`${base.value}/openings/${opening.value.ref}/status`, { status }), done);
function close() {
    confirm.require({
        header: `Close ${opening.value.title}?`,
        message: 'No more candidates are added, moved along or hired. The ones that are here stay as they are and can still be rejected, and nobody is told. You can open it again.',
        rejectProps: { label: 'Keep it open', severity: 'secondary' },
        acceptProps: { label: 'Close opening', severity: 'danger' },
        accept: () => setStatus('closed', 'The opening is closed.'),
    });
}
function remove() {
    confirm.require({
        header: `Delete ${opening.value.title}?`,
        message: 'It has no candidates, so nothing else goes with it.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            if (await send('delete', () => api.delete(`${base.value}/openings/${opening.value.ref}`))) router.replace(`/w/${office.slug}/recruitment`);
        },
    });
}
const said = (data) => (data.skipped ? `${data.done} done, ${data.skipped} left as they were.` : data.done === 1 ? '1 candidate.' : `${data.done} candidates.`);
async function bulk(to, reason = null) {
    const refs = movable.value.map((row) => row.ref);
    // A hundred at a time is what the server takes.
    const data = await send('bulk', async () => {
        const total = { done: 0, skipped: 0 };
        for (let from = 0; from < refs.length; from += 100) {
            const { data: part } = await api.post(`${base.value}/applications/bulk`, { applications: refs.slice(from, from + 100), stage: to, reason });
            total.done += part.done;
            total.skipped += part.skipped;
        }

        return { data: total };
    });
    if (data) {
        toast.add({ severity: 'success', summary: opening.value.title, detail: `${stageOf(to).label}: ${said(data)}`, life: 2800 });
        picked.value = [];
        load();
    }
}
function reject() {
    confirm.require({
        header: movable.value.length === 1 ? 'Reject 1 candidate?' : `Reject ${movable.value.length} candidates?`,
        message: 'Nobody is emailed from here. To write to a candidate, reject them on their own page. They stay in the pool.',
        rejectProps: { label: 'Not yet', severity: 'secondary' },
        acceptProps: { label: 'Reject', severity: 'danger' },
        accept: () => bulk('rejected'),
    });
}
/** One after the other: each is a request to the company's AI provider, and counts as one of the person's messages for the day. */
async function screen() {
    const list = movable.value.filter((row) => row.candidate.readable);
    busy.value = 'screen';
    let done = 0;
    for (const [index, row] of list.entries()) {
        progress.value = `Reading ${index + 1} of ${list.length}`;
        try {
            await api.post(`${base.value}/applications/${row.ref}/screen`, {}, { timeout: 200000 });
            done++;
        } catch (error) {
            toast.add({ severity: 'error', summary: row.candidate.name, detail: errorText(error), life: 6000 });
            // The messages of the day are used up: the rest would say the same. One CV that cannot be read does not stop the others.
            if (error?.response?.status === 429) break;
        }
    }
    busy.value = '';
    progress.value = '';
    if (done) toast.add({ severity: 'success', summary: ASSISTANT, detail: done === 1 ? '1 CV was read.' : `${done} CVs were read.`, life: 2800 });
    picked.value = [];
    load();
}
const all = computed({
    get: () => shown.value.length > 0 && chosen.value.length === shown.value.length,
    set: (on) => { picked.value = on ? shown.value.map((row) => row.ref) : []; },
});
const next = (row) => {
    if (row.hire) return { invited: 'Invited', expired: 'Invite ran out', joined: 'Works here' }[row.hire];
    if (row.offer_status) return OFFER_STATUS[row.offer_status];
    if (row.next_interview) return `Interview ${interviewTime(row.next_interview, office.workspace.timezone)}`;

    return row.feedback.given ? `Feedback ${row.feedback.average} of 4, from ${row.feedback.given}` : '';
};

/** Which candidate is open, or the job itself (`about`), is in the address. */
const opened = computed(() => route.query.candidate || null);
const beside = computed(() => Boolean(opened.value || route.query.about));
const show = (query) => router.replace({ query: { stage: route.query.stage, ...query } });
const choose = (value) => router.replace({ query: value === ACTIVE ? {} : { stage: value } });

const actions = computed(() => {
    const { can, status } = opening.value;
    const past = ['draft', 'on_hold', 'closed'].includes(status);

    return [
        can.add && { key: 'add', label: 'Add candidate', icon: 'pi pi-plus', main: true, run: () => { adding.value = true; } },
        can.edit && !can.add && past && { key: 'status', label: status === 'draft' ? 'Open it' : 'Open again', icon: 'pi pi-lock-open', main: true, run: () => setStatus('open', 'The opening is open.') },
        can.add && { key: 'drop', label: 'Add CVs', icon: 'pi pi-upload', run: () => { dropping.value = true; } },
        { key: 'about', label: 'About the job', icon: 'pi pi-briefcase', run: () => show({ about: 1 }) },
        can.edit && { key: 'edit', label: 'Edit', icon: 'pi pi-pencil', run: () => { editing.value = true; } },
        can.edit && can.add && past && { key: 'status', label: status === 'draft' ? 'Open it' : 'Open again', icon: 'pi pi-lock-open', run: () => setStatus('open', 'The opening is open.') },
        can.edit && status === 'open' && { key: 'status', label: 'Put on hold', icon: 'pi pi-pause', run: () => setStatus('on_hold', 'The opening is on hold.') },
        can.edit && ['draft', 'open', 'on_hold'].includes(status) && { key: 'close', label: 'Close', icon: 'pi pi-lock', danger: true, run: close },
        can.delete && { key: 'delete', label: 'Delete', icon: 'pi pi-trash', danger: true, run: remove },
    ].filter(Boolean);
});
</script>

<template>
    <div v-if="failed || !opening" class="page">
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button as="router-link" :to="`/w/${office.slug}/recruitment`" label="All openings" size="small" severity="secondary" /></template></UiNotice>
        <Skeleton v-else height="16rem" />
    </div>
    <UiSplit v-else>
        <UiBar>
            <UiState :tone="toneOf(openingStatus(opening.status).severity)">{{ openingStatus(opening.status).label }}</UiState>
            <span class="muted hired">{{ opening.stages.hired }} of {{ opening.positions }} hired</span>
            <template #end><UiActions :actions="actions" :of="opening.title" :busy="busy" /></template>
        </UiBar>
        <UiBar><UiSegment :model-value="stage" :options="tabs" aria-label="Stage" @update:model-value="choose" /></UiBar>
        <UiNotice v-if="opening.status === 'filled'">Every position has someone. Add a position under Edit to hire another.</UiNotice>
        <UiBar v-if="chosen.length">
            <span class="chosen">{{ chosen.length }} chosen</span>
            <template v-if="movable.length">
                <Button label="Shortlist" severity="secondary" :loading="busy === 'bulk'" @click="bulk('shortlisted')" />
                <Button label="Move to" icon="pi pi-chevron-down" icon-pos="right" severity="secondary" aria-haspopup="menu" @click="(event) => moveMenu.toggle(event)" />
                <Menu ref="moveMenu" :model="moves" popup />
                <Button :label="`Screen with ${ASSISTANT}`" icon="tock-icon" severity="secondary" :loading="busy === 'screen'" :disabled="!office.workspace.assistant?.enabled || !movable.some((row) => row.candidate.readable)" @click="screen" />
                <Button label="Reject" severity="secondary" @click="reject" />
            </template>
            <span v-if="progress" class="fine" role="status">{{ progress }}</span>
            <Button label="Clear" link @click="picked = []" />
        </UiBar>
        <UiBar v-else>
            <UiSearch v-model="words" placeholder="Find a candidate" />
            <span class="count-note">{{ shown.length === inStage.length ? (inStage.length === 1 ? '1 candidate' : `${inStage.length} candidates`) : `${shown.length} of ${inStage.length} candidates` }}</span>
        </UiBar>

        <div class="table-wrap">
            <UiEmpty v-if="!shown.length" kind="state" icon="pi pi-users">{{ words ? 'No candidates match.' : rows.length ? 'Nobody in this stage.' : 'No candidates yet. Add one, or drop a batch of CVs.' }}</UiEmpty>
            <DataTable v-else :value="shown" data-key="ref" class="opens" paginator :rows="50" :always-show-paginator="false" :table-style="{ minWidth: beside ? '640px' : '920px' }" :row-class="(row) => ({ 'is-open': row.candidate.ref === opened })" @row-click="({ data }) => show({ candidate: data.candidate.ref })">
                <Column v-if="manages" style="width: 28px">
                    <template #header><Checkbox v-model="all" binary aria-label="Choose all" /></template>
                    <template #body="{ data }"><span class="tick-box" @click.stop><Checkbox v-model="picked" :value="data.ref" :aria-label="`Choose ${data.candidate.name}`" /></span></template>
                </Column>
                <Column field="candidate.name" header="Name" sortable class="wide-cell">
                    <template #body="{ data }"><button type="button" class="who" :aria-label="`Open ${data.candidate.name}`" @click.stop="show({ candidate: data.candidate.ref })"><PersonAvatar :name="data.candidate.name" /><span class="two-lines"><strong>{{ data.candidate.name }}</strong><small v-if="data.candidate.headline">{{ data.candidate.headline }}</small></span></button></template>
                </Column>
                <Column v-if="stage === ACTIVE" field="stage" header="Stage" sortable class="nowrap"><template #body="{ data }"><UiState :tone="toneOf(stageOf(data.stage).severity)">{{ stageOf(data.stage).label }}</UiState></template></Column>
                <Column header="Where it stands" style="min-width: 150px"><template #body="{ data }">{{ next(data) }}</template></Column>
                <Column field="match" :header="`${ASSISTANT}'s opinion`" sortable class="nowrap"><template #body="{ data }"><UiState v-if="data.match" :tone="toneOf(matchSeverity(data.match))">{{ MATCH[data.match] }}</UiState></template></Column>
                <Column v-if="!beside" field="source" header="Source" sortable><template #body="{ data }">{{ sourceLabel(data.source) }}</template></Column>
                <Column v-if="!beside" field="candidate.has_cv" header="CV" sortable class="nowrap"><template #body="{ data }"><UiState v-if="!data.candidate.has_cv" tone="warn">No CV yet</UiState><template v-else>Yes</template></template></Column>
                <Column v-if="!beside" field="stage_changed_at" header="Since" sortable class="num nowrap" header-class="num"><template #body="{ data }">{{ shortDay(data.stage_changed_at?.slice(0, 10)) }}</template></Column>
            </DataTable>
        </div>

        <template v-if="beside" #peek>
            <CandidatePeek v-if="opened" :key="opened" :candidate="opened" :opening="opening.ref" @close="show({})" @changed="load" />
            <OpeningPeek v-else :opening="opening" @close="show({})" />
        </template>
    </UiSplit>
    <template v-if="opening">
        <OpeningForm v-model:visible="editing" :opening="opening" @saved="load" />
        <CandidateForm v-model:visible="adding" :opening="opening" @saved="load" />
        <CvDrop v-model:visible="dropping" :opening="opening" @done="load" />
    </template>
</template>

<style scoped>
.hired { margin-left: 8px; }
.chosen { margin-right: 8px; font-weight: 500; }

/* A press beside the box ticks nothing, and does not open the candidate either. */
.tick-box {
    display: grid;
    place-items: center start;
    height: 100%;
    min-height: 32px;
}
</style>
