<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import DepartureForm from '@/components/hr/DepartureForm.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import { labelOf, shortDay } from '@/lib/employees';
import { REASONS } from '@/lib/hr';
import { STATUS } from '@/lib/payroll';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { timeAgo } from '@/time';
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
const base = computed(() => `/workspaces/${office.slug}/hr/departures/${route.params.departure}`);
const open = computed(() => row.value?.status === 'open');
const left = computed(() => row.value.checklist.filter((task) => !task.done_at).length);
const file = computed(() => `/w/${office.slug}/members/${row.value.user.ref}`);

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
        rejectProps: { label: 'Not yet', severity: 'secondary', text: true },
        acceptProps: { label: 'Finish' },
        accept: send,
    });
}
function cancel() {
    confirm.require({
        header: `${row.value.user.name} stays?`,
        message: 'The dates and the checklist are deleted. Their file, letters and documents stay.',
        rejectProps: { label: 'Go back', severity: 'secondary', text: true },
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
    <div class="page asset-page">
        <Button label="Leaving" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push(`/w/${office.slug}/hr?tab=leaving`)" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!row" height="18rem" border-radius="22px" />
        <template v-else>
            <header class="page-head">
                <div>
                    <p class="eyebrow">{{ labelOf(REASONS, row.reason) }}</p>
                    <h1 class="display-title">{{ row.user.name }}</h1>
                    <p class="lede"><Tag :value="open ? 'Open' : 'Finished'" :severity="open ? 'warn' : 'success'" /> Last working day {{ shortDay(row.last_day) }}</p>
                </div>
                <div class="page-tools">
                    <Button v-if="open" label="They stay" severity="secondary" text size="small" @click="cancel" />
                    <Button v-if="open" label="Finish" icon="pi pi-check" size="small" :loading="busy === 'finish'" @click="finish" />
                    <Button v-else label="Open again" severity="secondary" outlined size="small" :loading="busy === 'reopen'" @click="change('reopen', () => api.post(`${base}/reopen`), 'Open again.')" />
                </div>
            </header>
            <div class="hr-halves hr-departure">
                <section class="panel">
                    <header class="card-head"><h2>Checklist</h2><span class="fine">{{ row.tasks_done }} of {{ row.tasks }} done</span></header>
                    <ul class="hr-tasks">
                        <li v-for="task in row.checklist" :key="task.id">
                            <Checkbox :model-value="!!task.done_at" binary :input-id="`task-${task.id}`" :disabled="!open || busy === `task-${task.id}`" @update:model-value="(done) => mark(task, done)" />
                            <label :for="`task-${task.id}`">{{ task.title }}<small v-if="task.done_at">{{ task.done_by }}, {{ timeAgo(task.done_at) }}</small></label>
                            <Button v-if="open && !task.done_at" icon="pi pi-times" text rounded size="small" severity="secondary" :aria-label="`Remove ${task.title}`" @click="drop(task)" />
                        </li>
                    </ul>
                    <form v-if="open" class="hr-add" @submit.prevent="add">
                        <InputText v-model="title" maxlength="160" placeholder="Add a step" aria-label="Add a step" autocomplete="off" fluid />
                        <Button label="Add" type="submit" size="small" severity="secondary" outlined :loading="busy === 'add'" :disabled="!title.trim()" />
                    </form>
                </section>
                <div class="hr-side">
                    <section class="panel">
                        <header class="card-head"><h2>Dates</h2><Button label="Change" size="small" severity="secondary" outlined @click="editing = true" /></header>
                        <div class="detail-rows">
                            <div><span>Notice given</span><strong>{{ shortDay(row.notice_on) || '—' }}</strong></div>
                            <div><span>Last working day</span><strong>{{ shortDay(row.last_day) }}</strong></div>
                            <div><span>Employment ends</span><strong>{{ shortDay(row.ended_on) || '—' }}</strong></div>
                            <div><span>Visa cancelled</span><strong>{{ shortDay(row.visa_cancelled_on) || '—' }}</strong></div>
                        </div>
                        <p v-if="row.note" class="hr-note">{{ row.note }}</p>
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>To do elsewhere</h2></header>
                        <ul class="asset-list">
                            <li class="hr-row"><div class="setting-copy"><strong>Their file</strong><small>Upload the resignation, termination or visa cancellation.</small></div><Button label="Open" size="small" severity="secondary" outlined aria-label="Open their file" @click="router.push(file)" /></li>
                            <li v-if="office.hr('letters') && office.can('hr.letters')" class="hr-row"><div class="setting-copy"><strong>Letter</strong><small>Such as an acceptance or an experience certificate.</small></div><Button label="Write" size="small" severity="secondary" outlined aria-label="Write a letter" @click="writing = true" /></li>
                            <li v-if="row.assets !== null" class="hr-row"><div class="setting-copy"><strong>Assets</strong><small>{{ row.assets ? `${row.assets} still to be returned` : 'Nothing to return' }}</small></div><Button v-if="row.assets" label="Open" size="small" severity="secondary" outlined aria-label="Open assets" @click="router.push(`/w/${office.slug}/assets?tab=all`)" /></li>
                            <li v-if="office.hr('gratuity') && office.can('payroll.view')" class="hr-row"><div class="setting-copy"><strong>Gratuity estimate</strong><small>For their last working day.</small></div><Button label="Open" size="small" severity="secondary" outlined aria-label="Open the gratuity estimate" @click="router.push({ path: `/w/${office.slug}/hr`, query: { tab: 'gratuity', person: row.user.ref, on: row.last_day } })" /></li>
                            <li v-if="row.settlement" class="hr-row">
                                <div class="setting-copy"><strong>Final settlement</strong><small>{{ row.settlement.ref ? STATUS[row.settlement.status]?.label : 'Last pay, unused leave, end-of-service pay and loans.' }}</small></div>
                                <Button v-if="row.settlement.ref" label="Open" size="small" severity="secondary" outlined aria-label="Open the final settlement" @click="router.push(`/w/${office.slug}/payroll/${row.settlement.ref}`)" />
                                <Button v-else-if="row.settlement.can_make" label="Prepare" size="small" severity="secondary" outlined aria-label="Prepare the final settlement" :loading="busy === 'settle'" @click="settle" />
                            </li>
                            <li class="hr-row">
                                <div class="setting-copy"><strong>Access</strong><small>{{ row.is_member ? 'They are still in the workspace.' : 'They are out of the workspace.' }}</small></div>
                                <Button v-if="row.is_member && office.can('people.remove')" label="Remove" size="small" severity="danger" outlined aria-label="Remove them from the workspace" @click="router.push({ path: `/w/${office.slug}/members`, query: { remove: row.user.ref } })" />
                            </li>
                        </ul>
                    </section>
                </div>
            </div>
            <DepartureForm v-model:visible="editing" :departure="row" @saved="(saved) => { row = saved; }" />
            <LetterWrite v-model:visible="writing" :person="row.user" />
        </template>
    </div>
</template>
