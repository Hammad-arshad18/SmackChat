<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import CandidateForm from '@/components/recruitment/CandidateForm.vue';
import CvDrop from '@/components/recruitment/CvDrop.vue';
import OpeningForm from '@/components/recruitment/OpeningForm.vue';
import { ASSISTANT } from '@/lib/assistant';
import { EMPLOYMENT_TYPES, labelOf, shortDay } from '@/lib/employees';
import { ACTIVE_STAGES, interviewTime, MATCH, matchSeverity, OFFER_STATUS, openingStatus, sourceLabel, stageOf, STAGES } from '@/lib/recruitment';
import { useRecruitmentRefresh } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** One opening: what it is, and its candidates stage by stage. Several can be moved, rejected or read by the AI at once. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const opening = ref(null);
const rows = ref([]);
const failed = ref('');
const busy = ref('');
const editing = ref(false);
const adding = ref(false);
const dropping = ref(false);
const picked = ref([]);
const progress = ref('');
const ACTIVE = 'active';
const stage = computed(() => (STAGES.some((item) => item.value === route.query.stage) ? route.query.stage : ACTIVE));
const base = computed(() => `/workspaces/${office.slug}/recruitment`);
const manages = computed(() => Boolean(opening.value?.can.edit));
const counts = computed(() => opening.value.stages);
const tabs = computed(() => [
    { value: ACTIVE, label: 'Being considered', count: ACTIVE_STAGES.reduce((sum, item) => sum + counts.value[item.value], 0) },
    ...STAGES.map((item) => ({ value: item.value, label: item.label, count: counts.value[item.value] })).filter((item) => item.count || item.value === stage.value),
]);
const shown = computed(() => rows.value.filter((row) => (stage.value === ACTIVE ? ACTIVE_STAGES.some((item) => item.value === row.stage) : row.stage === stage.value)));
const chosen = computed(() => shown.value.filter((row) => picked.value.includes(row.ref)));
const movable = computed(() => chosen.value.filter((row) => ACTIVE_STAGES.some((item) => item.value === row.stage)));
const facts = computed(() => [
    opening.value.department, opening.value.office?.name, labelOf(EMPLOYMENT_TYPES, opening.value.employment_type),
    `${opening.value.stages.hired} of ${opening.value.positions} hired`, opening.value.opened_on ? `open since ${shortDay(opening.value.opened_on)}` : '',
].filter(Boolean).join(' · '));
const moves = computed(() => ACTIVE_STAGES.filter((item) => item.value !== 'offer').map((item) => ({ label: `Move to ${item.label}`, command: () => bulk(item.value) })));
const moveMenu = ref(null);

useRecruitmentRefresh(load);
watch(() => route.params.opening, (next) => {
    if (!next) return;
    opening.value = null;
    rows.value = [];
    picked.value = [];
    load();
});
watch(stage, () => { picked.value = []; });
function take(data) {
    opening.value = data.opening;
    rows.value = data.applications;
    failed.value = '';
}
async function load() {
    const wanted = route.params.opening;
    try {
        const { data } = await api.get(`${base.value}/openings/${wanted}`);
        if (wanted === route.params.opening) take(data);

        return true;
    } catch (error) {
        if (wanted === route.params.opening && !opening.value) failed.value = errorText(error);

        return false;
    }
}
async function work(key, send, done) {
    const wanted = route.params.opening;
    busy.value = key;
    try {
        const { data } = await send();
        if (data.opening && wanted === route.params.opening) take(data);
        if (done) toast.add({ severity: 'success', summary: opening.value.title, detail: typeof done === 'function' ? done(data) : done, life: 2800 });

        return data;
    } catch (error) {
        toast.add({ severity: 'error', summary: opening.value?.title ?? 'Opening', detail: errorText(error), life: 5000 });
        load();

        return null;
    } finally {
        busy.value = '';
    }
}
const setStatus = (status, done) => work('status', () => api.post(`${base.value}/openings/${opening.value.ref}/status`, { status }), done);
function close() {
    confirm.require({
        header: `Close ${opening.value.title}?`,
        message: 'No more candidates are added, moved along or hired. The ones that are here stay as they are and can still be rejected, and nobody is told. You can open it again.',
        rejectProps: { label: 'Keep it open', severity: 'secondary', text: true },
        acceptProps: { label: 'Close opening', severity: 'danger' },
        accept: () => setStatus('closed', 'The opening is closed.'),
    });
}
function remove() {
    confirm.require({
        header: `Delete ${opening.value.title}?`,
        message: 'It has no candidates, so nothing else goes with it.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            if (await work('delete', () => api.delete(`${base.value}/openings/${opening.value.ref}`), '')) router.replace(`/w/${office.slug}/recruitment`);
        },
    });
}
const said = (data) => (data.skipped ? `${data.done} done, ${data.skipped} left as they were.` : data.done === 1 ? '1 candidate.' : `${data.done} candidates.`);
async function bulk(to, reason = null) {
    const refs = movable.value.map((row) => row.ref);
    // A hundred at a time is what the server takes.
    const data = await work('bulk', async () => {
        const total = { done: 0, skipped: 0 };
        for (let from = 0; from < refs.length; from += 100) {
            const { data: part } = await api.post(`${base.value}/applications/bulk`, { applications: refs.slice(from, from + 100), stage: to, reason });
            total.done += part.done;
            total.skipped += part.skipped;
        }

        return { data: total };
    }, (answer) => `${stageOf(to).label}: ${said(answer)}`);
    if (data) {
        picked.value = [];
        load();
    }
}
function reject() {
    confirm.require({
        header: movable.value.length === 1 ? 'Reject 1 candidate?' : `Reject ${movable.value.length} candidates?`,
        message: 'Nobody is emailed from here. To write to a candidate, reject them on their own page. They stay in the pool.',
        rejectProps: { label: 'Not yet', severity: 'secondary', text: true },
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
const line = (row) => [row.candidate.headline, sourceLabel(row.source)].filter(Boolean).join(' · ');
const next = (row) => {
    if (row.hire) return { invited: 'Invited', expired: 'Invite ran out', joined: 'Works here' }[row.hire];
    if (row.offer_status) return OFFER_STATUS[row.offer_status];
    if (row.next_interview) return `Interview ${interviewTime(row.next_interview, office.workspace.timezone)}`;

    return row.feedback.given ? `${row.feedback.given} feedback, ${row.feedback.average} of 4` : '';
};
</script>

<template>
    <div class="page asset-page asset-one">
        <Button label="Openings" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push(`/w/${office.slug}/recruitment`)" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!opening" height="16rem" border-radius="22px" />
        <template v-else>
            <section class="panel asset-head">
                <div class="asset-title"><h1>{{ opening.title }}</h1><Tag :value="openingStatus(opening.status).label" :severity="openingStatus(opening.status).severity" /></div>
                <p class="fine">{{ facts }}</p>
                <div v-if="manages" class="asset-actions">
                    <Button v-if="opening.can.add" label="Add candidate" icon="pi pi-plus" size="small" @click="adding = true" />
                    <Button v-if="opening.can.add" label="Add CVs" icon="pi pi-upload" size="small" severity="secondary" outlined @click="dropping = true" />
                    <Button label="Edit" icon="pi pi-pencil" size="small" severity="secondary" outlined @click="editing = true" />
                    <Button v-if="['draft', 'on_hold', 'closed'].includes(opening.status)" :label="opening.status === 'draft' ? 'Open it' : 'Open again'" size="small" severity="secondary" outlined :loading="busy === 'status'" @click="setStatus('open', 'The opening is open.')" />
                    <Button v-if="opening.status === 'open'" label="Put on hold" size="small" severity="secondary" text :loading="busy === 'status'" @click="setStatus('on_hold', 'The opening is on hold.')" />
                    <Button v-if="['draft', 'open', 'on_hold'].includes(opening.status)" label="Close" size="small" severity="danger" text @click="close" />
                    <Button v-if="opening.can.delete" label="Delete" size="small" severity="danger" text :loading="busy === 'delete'" @click="remove" />
                </div>
                <p v-if="opening.status === 'filled'" class="fine">Every position has someone. Add a position under Edit to hire another.</p>
            </section>

            <section class="panel asset-panel">
                <div class="asset-filters">
                    <SelectButton :model-value="stage" :options="tabs" option-value="value" :allow-empty="false" class="payroll-tabs recruit-tabs" aria-label="Stage" @update:model-value="(value) => router.replace({ query: value === ACTIVE ? {} : { stage: value } })">
                        <template #option="{ option }">{{ option.label }}<span class="asset-count">{{ option.count }}</span></template>
                    </SelectButton>
                </div>
                <div v-if="manages && shown.length" class="recruit-bulk">
                    <label><Checkbox v-model="all" binary input-id="recruit-all" /><span>{{ chosen.length ? `${chosen.length} chosen` : 'Choose all' }}</span></label>
                    <template v-if="movable.length">
                        <Button label="Shortlist" size="small" severity="secondary" outlined :loading="busy === 'bulk'" @click="bulk('shortlisted')" />
                        <Button label="Move to" icon="pi pi-angle-down" icon-pos="right" size="small" severity="secondary" outlined aria-haspopup="true" @click="(event) => moveMenu.toggle(event)" />
                        <Menu ref="moveMenu" :model="moves" popup />
                        <Button :label="`Screen with ${ASSISTANT}`" icon="tock-icon" size="small" severity="secondary" outlined :loading="busy === 'screen'" :disabled="!office.workspace.assistant?.enabled || !movable.some((row) => row.candidate.readable)" @click="screen" />
                        <Button label="Reject" size="small" severity="danger" text @click="reject" />
                        <span v-if="progress" class="fine" role="status">{{ progress }}</span>
                    </template>
                </div>
                <ul v-if="shown.length" class="asset-list recruit-list">
                    <li v-for="row in shown" :key="row.ref">
                        <Checkbox v-if="manages" v-model="picked" :value="row.ref" :aria-label="`Choose ${row.candidate.name}`" />
                        <RouterLink :to="`/w/${office.slug}/recruitment/candidates/${row.candidate.ref}`" class="asset-line">
                            <PersonAvatar :name="row.candidate.name" />
                            <div class="setting-copy">
                                <strong>{{ row.candidate.name }}</strong>
                                <small v-if="line(row)">{{ line(row) }}</small>
                                <small v-if="!row.candidate.has_cv" class="asset-problem">No CV yet</small>
                            </div>
                            <span class="asset-state">
                                <span class="recruit-tags"><Tag v-if="row.match" :value="MATCH[row.match]" :severity="matchSeverity(row.match)" :title="`${ASSISTANT}'s opinion of the CV`" /><Tag v-if="stage === ACTIVE" :value="stageOf(row.stage).label" :severity="stageOf(row.stage).severity" /></span>
                                <small v-if="next(row)">{{ next(row) }}</small>
                            </span>
                        </RouterLink>
                    </li>
                </ul>
                <div v-else class="empty-mini"><i class="pi pi-users" /><p>{{ rows.length ? 'Nobody in this stage.' : 'No candidates yet. Add one, or drop a batch of CVs.' }}</p></div>
            </section>

            <section v-if="opening.description || opening.requirements" class="panel">
                <header class="card-head"><h2>About the job</h2></header>
                <template v-if="opening.description"><h3 class="recruit-sub">What the job is</h3><p class="recruit-text">{{ opening.description }}</p></template>
                <template v-if="opening.requirements"><h3 class="recruit-sub">What it asks for</h3><p class="recruit-text">{{ opening.requirements }}</p></template>
            </section>
        </template>
        <template v-if="opening">
            <OpeningForm v-model:visible="editing" :opening="opening" @saved="load" />
            <CandidateForm v-model:visible="adding" :opening="opening" @saved="load" />
            <CvDrop v-model:visible="dropping" :opening="opening" @done="load" />
        </template>
    </div>
</template>
