<script setup>
import UiBar from '@/components/ui/UiBar.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import { usePageName } from '@/page';
import { daysBetween } from '@/lib/ahead';
import { shareOf } from '@/lib/figures';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import DepartureForm from '@/components/hr/DepartureForm.vue';
import HrWait from '@/components/hr/HrWait.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import { labelOf, shortDay } from '@/lib/employees';
import { REASONS } from '@/lib/hr';
import { STATUS } from '@/lib/payroll';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone, timeAgo } from '@/time';
import { useToast } from '@/toast';

/** One person leaving: the dates, the checklist, and the way to what is done elsewhere. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();
const row = ref(null);
const failed = ref('');
const busy = ref('');
const editing = ref(false);
const writing = ref(false);
const title = ref('');
/** Goes up when a change was refused, so that the boxes are drawn again as they are and not as they were pressed. */
const refused = ref(0);
const base = computed(() => `/workspaces/${office.slug}/hr/departures/${route.params.departure}`);
const open = computed(() => row.value?.status === 'open');
const left = computed(() => row.value.checklist.filter((task) => !task.done_at).length);
usePageName(() => row.value && { title: row.value.user.name, parent: 'Leaving', to: `/w/${office.slug}/hr?tab=leaving` });
const file = computed(() => `/w/${office.slug}/members/${row.value.user.ref}`);

const today = computed(() => isoDateInZone(office.workspace.timezone));
/** The four days of leaving, in the order they usually come. */
const way = computed(() => [
    { label: 'Notice given', on: row.value.notice_on },
    { label: 'Last working day', on: row.value.last_day },
    { label: 'Employment ends', on: row.value.ended_on },
    { label: 'Visa cancelled', on: row.value.visa_cancelled_on },
]);
const untilLast = computed(() => {
    const days = daysBetween(today.value, row.value.last_day);
    if (days < 0) return `The last working day was ${shortDay(row.value.last_day)}`;
    if (days === 0) return 'Today is the last working day';

    return `${days} ${days === 1 ? 'day' : 'days'} to the last working day, ${shortDay(row.value.last_day)}`;
});

useRefresh(['smack-hr', 'smack-payroll', 'smack-assets'], load);
watch(() => route.params.departure, (ref) => {
    if (!ref) return;
    row.value = null;
    load();
});
async function load() {
    const wanted = base.value;
    try {
        const { data } = await api.get(wanted);
        if (wanted === base.value) row.value = data.departure;
        failed.value = '';

        return true;
    } catch (error) {
        if (wanted === base.value && !row.value) failed.value = errorText(error);

        return false;
    }
}
async function change(key, send, done) {
    busy.value = key;
    try {
        row.value = (await send()).data.departure;
        if (done) toast.add({ severity: 'success', summary: row.value.user.name, detail: done, life: 2600 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Leaving', detail: errorText(error), life: 5000 });
        refused.value += 1;
        load();

        return false;
    } finally {
        busy.value = '';
    }
}
const mark = (task, done) => change(`task-${task.id}`, () => api.put(`${base.value}/tasks/${task.id}`, { done }));
const drop = (task) => change(`task-${task.id}`, () => api.delete(`${base.value}/tasks/${task.id}`));
async function add() {
    if (title.value.trim() && await change('add', () => api.post(`${base.value}/tasks`, { title: title.value.trim() }))) title.value = '';
}
function finish() {
    const send = () => change('finish', () => api.post(`${base.value}/finish`), 'Finished. You find it under former employees.');
    if (!left.value && !row.value.is_member) {
        send();

        return;
    }
    confirm.require({
        header: 'Finish anyway?',
        message: [left.value ? `${left.value} ${left.value === 1 ? 'step is' : 'steps are'} not done.` : '', row.value.is_member ? 'They are still in the workspace and keep their access.' : ''].filter(Boolean).join(' '),
        rejectProps: { label: 'Not yet', severity: 'secondary' },
        acceptProps: { label: 'Finish' },
        accept: send,
    });
}
function cancel() {
    confirm.require({
        header: `${row.value.user.name} stays?`,
        message: 'The dates and the checklist are deleted. Their file, letters and documents stay.',
        rejectProps: { label: 'Go back', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(base.value);
                router.push(`/w/${office.slug}/hr?tab=leaving`);
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Leaving', detail: errorText(error), life: 5000 });
            }
        },
    });
}
/** What is done on another page of the app, and how it stands there. */
const elsewhere = computed(() => {
    const { assets, settlement, user, last_day: lastDay, is_member: inside } = row.value;

    return [
        { title: 'Their file', says: 'Upload the resignation, termination or visa cancellation.', does: 'Open', label: 'Open their file', go: () => router.push(file.value) },
        office.hr('letters') && office.can('hr.letters') && { title: 'Letter', says: 'Such as an acceptance or an experience certificate.', does: 'Write', label: 'Write a letter', go: () => { writing.value = true; } },
        assets !== null && { title: 'Assets', says: assets ? `${assets} still to be returned` : 'Nothing to return', ...(assets && { does: 'Open', label: 'Open assets', go: () => router.push(`/w/${office.slug}/assets?tab=all`) }) },
        office.hr('gratuity') && office.can('payroll.view') && { title: 'Gratuity estimate', says: 'For their last working day.', does: 'Open', label: 'Open the gratuity estimate', go: () => router.push({ path: `/w/${office.slug}/hr`, query: { tab: 'gratuity', person: user.ref, on: lastDay } }) },
        settlement && {
            title: 'Final settlement',
            says: settlement.ref ? STATUS[settlement.status]?.label : 'Last pay, unused leave, end-of-service pay and loans.',
            ...(settlement.ref
                ? { does: 'Open', label: 'Open the final settlement', go: () => router.push(`/w/${office.slug}/payroll/${settlement.ref}`) }
                : settlement.can_make && { does: 'Prepare', label: 'Prepare the final settlement', busy: busy.value === 'settle', go: settle }),
        },
        {
            title: 'Access',
            says: inside ? 'They are still in the workspace.' : 'They are out of the workspace.',
            ...(inside && office.can('people.remove') && { does: 'Remove', label: 'Remove them from the workspace', danger: true, go: () => router.push({ path: `/w/${office.slug}/members`, query: { remove: user.ref } }) }),
        },
    ].filter(Boolean);
});
async function settle() {
    busy.value = 'settle';
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/payroll/runs`, { kind: 'settlement', user_id: row.value.user.id, last_day: row.value.last_day });
        router.push(`/w/${office.slug}/payroll/${data.payroll.ref}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Final settlement', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <div class="page flush">
        <HrWait v-if="!row" :failed="failed" :again="false" class="first" />
        <template v-else>
            <UiBar>
                <div class="record-head"><PersonAvatar :person="row.user" size="xlarge" /><div><h2>{{ row.user.name }}</h2><p>{{ labelOf(REASONS, row.reason) }}. {{ open ? untilLast : 'Finished' }}</p></div></div>
                <template #end>
                    <Button v-if="open" label="They stay" severity="secondary" @click="cancel" />
                    <Button v-if="open" label="Finish" :loading="busy === 'finish'" @click="finish" />
                    <Button v-else label="Open again" severity="secondary" :loading="busy === 'reopen'" @click="change('reopen', () => api.post(`${base}/reopen`), 'Open again.')" />
                </template>
            </UiBar>
            <div class="board">
                <UiPanel title="Checklist" flush>
                    <template #actions><span class="muted">{{ row.tasks_done }} of {{ row.tasks }} done</span></template>
                    <div class="progress" aria-hidden="true"><i :style="{ width: `${shareOf(row.tasks_done, row.tasks) * 100}%` }" /></div>
                    <ul class="rows">
                        <li v-for="task in row.checklist" :key="task.id">
                            <Checkbox :key="refused" binary :model-value="!!task.done_at" :input-id="`task-${task.id}`" :disabled="!open || busy === `task-${task.id}`" @update:model-value="(done) => mark(task, done)" />
                            <label :for="`task-${task.id}`" :class="{ done: task.done_at }"><span>{{ task.title }}</span><small v-if="task.done_at">{{ task.done_by }}, {{ timeAgo(task.done_at) }}</small></label>
                            <Button v-if="open && !task.done_at" icon="pi pi-times" text size="small" severity="secondary" :aria-label="`Remove ${task.title}`" @click="drop(task)" />
                        </li>
                    </ul>
                    <form v-if="open" class="add" @submit.prevent="add">
                        <InputText v-model="title" maxlength="160" placeholder="Add a step" aria-label="Add a step" autocomplete="off" fluid />
                        <Button label="Add" type="submit" severity="secondary" :loading="busy === 'add'" :disabled="!title.trim()" />
                    </form>
                </UiPanel>
                <div class="column">
                    <UiPanel title="Dates">
                        <template #actions><Button label="Change" size="small" severity="secondary" aria-label="Change the dates" @click="editing = true" /></template>
                        <dl class="dates">
                            <div v-for="step in way" :key="step.label"><dt>{{ step.label }}</dt><dd><UiState v-if="step.on" :tone="step.on <= today ? 'in' : 'off'">{{ shortDay(step.on) }}</UiState><span v-else class="muted">No date yet</span></dd></div>
                        </dl>
                        <p v-if="row.note" class="note">{{ row.note }}</p>
                    </UiPanel>
                    <UiPanel title="To do elsewhere" flush>
                        <div class="rows">
                            <div v-for="item in elsewhere" :key="item.title" class="there">
                                <span class="says"><strong>{{ item.title }}</strong><small>{{ item.says }}</small></span>
                                <Button v-if="item.go" :label="item.does" size="small" severity="secondary" :class="{ 'danger-text': item.danger }" :aria-label="item.label" :loading="item.busy" @click="item.go()" />
                            </div>
                        </div>
                    </UiPanel>
                </div>
            </div>
            <DepartureForm v-model:visible="editing" :departure="row" @saved="(saved) => { row = saved; }" />
            <LetterWrite v-model:visible="writing" :person="row.user" />
        </template>
    </div>
</template>

<style scoped>
.first { padding-top: 20px; }

.board {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 420px);
    align-items: start;
    gap: 20px;
    padding: 6px var(--edge) 0;
}

.column {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
}

/* On the line under the title of the card. */
.progress {
    height: 3px;
    margin-top: -1px;
    background: var(--bar-track);
}

.progress i {
    display: block;
    height: 100%;
    background: var(--bar);
    transition: width var(--motion-slow) var(--curve-out);
}

.reduce-motion .progress i { transition: none; }

ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 44px;
    padding: 6px 10px 6px 16px;
}

li label {
    display: grid;
    flex: 1;
    min-width: 0;
    cursor: pointer;
    overflow-wrap: anywhere;
}

li label.done { color: var(--muted); }
li small { color: var(--muted); font-size: var(--type-sm); }

.add {
    display: flex;
    gap: 8px;
    padding: 12px 16px;
    border-top: 1px solid var(--line);
    background: var(--surface-2);
}

.dates { margin: -6px 0; }

.dates > div {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0;
}

.dates dt { color: var(--muted); }
.dates dd { margin: 0; }

.note {
    margin-top: 12px;
    padding-top: 12px;
    border-top: 1px solid var(--line-soft);
    color: var(--muted-strong);
    white-space: pre-line;
    overflow-wrap: anywhere;
}

.there {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 9px 16px;
}

.says {
    display: grid;
    flex: 1;
    min-width: 0;
}

.says strong { font-weight: 500; }
.says small { color: var(--muted); font-size: var(--type-sm); line-height: 1.45; }
.there .p-button.danger-text { color: var(--danger); }

@media (max-width: 1000px) {
    .board { grid-template-columns: minmax(0, 1fr); }
}
</style>
