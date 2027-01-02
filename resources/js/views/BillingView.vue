<script setup>
/** Which plan the company is on, what each one keeps, and changing it. Owners and admins see it, the owner changes it. */
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import { useOfficeStore } from '@/stores/office';
import { money } from '@/time';
import { useToast } from '@/toast';

const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const busy = ref(false);

const archivePrice = computed(() => money(office.workspace.archive_price_cents));
const monthly = computed(() => money(office.workspace.monthly_cents));
const isArchive = computed(() => office.workspace.plan === 'archive');
const people = computed(() => `${office.workspace.seats} ${office.workspace.seats === 1 ? 'person' : 'people'}`);
const since = computed(() => (office.workspace.plan_activated_at ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(office.workspace.plan_activated_at)) : 'The start'));
const plans = computed(() => [
    {
        key: 'standard', name: 'Standard', price: 'Included', note: 'No extra cost', current: !isArchive.value,
        about: `Messages are kept for ${office.workspace.retention_days} days, then deleted each night.`,
        has: ['Channels, threads and direct messages', 'The clock and daily timesheets', 'Attendance ledger and Excel export', 'People directory and invitations'],
        action: { label: 'Return to Standard', run: chooseStandard },
    },
    {
        key: 'archive', name: 'Forever archive', price: archivePrice.value, note: `For each person a month, ${monthly.value} for ${people.value}`, current: isArchive.value,
        about: 'Every message, thread and checkout post is kept forever.',
        has: ['Everything in Standard', 'Checkout posts never age out', 'Full attendance history', 'Requests about history are answered first'],
        action: { label: 'Keep history forever', main: true, run: chooseArchive },
    },
]);
const facts = computed(() => [
    { title: 'What is deleted on Standard', text: `Whatever is older than ${office.workspace.retention_days} days: messages, threads and checkout posts. It happens each night and cannot be undone.` },
    { title: 'What the archive changes', text: 'Nothing for new messages: they are stored the same way. The nightly deleting skips your workspace, so what is there stays.' },
    { title: 'Going back to Standard', text: `You can at any time. From the next night on, messages older than ${office.workspace.retention_days} days are deleted again.` },
    { title: 'When someone leaves', text: 'Their messages stay in place. They no longer count as a person you pay for once the plan is refreshed.' },
    { title: 'Who can read messages', text: 'The people in the conversation. Channels, direct messages and threads are end-to-end encrypted: the server stores them without being able to read the text.' },
    { title: 'Paying', text: 'SmackChat only records the plan here. Nothing is charged until a payment provider is connected.' },
]);

function chooseArchive() {
    if (!office.isOwner) {
        return;
    }

    confirm.require({
        message: `Keep every message forever for ${office.workspace.seats} people at ${monthly.value} per month?`,
        header: 'Turn on forever archive',
        rejectProps: { label: 'Not now', severity: 'secondary' },
        acceptProps: { label: 'Turn on archive' },
        accept: archive,
    });
}

function chooseStandard() {
    if (!office.isOwner) {
        return;
    }

    confirm.require({
        message: `Return to the standard ${office.workspace.retention_days}-day window? Messages older than that are deleted each night, from tonight on.`,
        header: 'Return to standard',
        rejectProps: { label: 'Keep archive', severity: 'secondary' },
        acceptProps: { label: 'Return to standard', severity: 'danger' },
        accept: standard,
    });
}

async function archive() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/billing/archive`);
        await office.load(office.slug);
        toast.add({ severity: 'success', summary: 'Forever archive is on', detail: data.message, life: 4500, confetti: true });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Billing', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}

async function standard() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/billing/standard`);
        await office.load(office.slug);
        toast.add({ severity: 'contrast', summary: 'Plan updated', detail: data.message, life: 3800 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Billing', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="page plans">
        <UiStats>
            <UiStat label="Plan" :value="isArchive ? 'Archive' : 'Standard'" :note="isArchive ? 'History is kept forever' : `${office.workspace.retention_days} days of history`" />
            <UiStat label="People" :value="office.workspace.seats" note="In this workspace" />
            <UiStat label="A month" :value="isArchive ? monthly : 'Included'" :note="isArchive ? `${archivePrice} for each person` : 'No extra cost'" />
            <UiStat label="Since" :value="since" />
        </UiStats>

        <div class="pair">
            <article v-for="plan in plans" :key="plan.key" class="plan" :class="{ 'is-current': plan.current }">
                <header><h2>{{ plan.name }}</h2><span v-if="plan.current">Current plan</span></header>
                <p class="price">{{ plan.price }}</p>
                <p class="muted">{{ plan.note }}</p>
                <p class="about">{{ plan.about }}</p>
                <ul><li v-for="item in plan.has" :key="item"><i class="pi pi-check" aria-hidden="true" />{{ item }}</li></ul>
                <template v-if="!plan.current">
                    <Button :label="plan.action.label" :severity="plan.action.main ? undefined : 'secondary'" :loading="busy" :disabled="!office.isOwner" @click="plan.action.run" />
                    <p v-if="!office.isOwner" class="fine">Only the owner of the workspace can change the plan.</p>
                </template>
            </article>
        </div>

        <UiPanel title="Good to know">
            <dl class="know"><div v-for="fact in facts" :key="fact.title"><dt>{{ fact.title }}</dt><dd>{{ fact.text }}</dd></div></dl>
        </UiPanel>
    </div>
</template>

<style scoped>
.plans > * { max-width: 960px; }

.pair {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
    margin-bottom: 20px;
}

.plan {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    padding: 20px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.plan.is-current { border-color: var(--primary); }

.plan header {
    display: flex;
    justify-content: space-between;
    width: 100%;
    margin-bottom: 12px;
}

.plan header span {
    color: var(--primary);
    font-weight: 500;
}

.price {
    color: var(--ink);
    font-size: var(--type-3xl);
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.015em;
}

.about {
    margin-top: 16px;
    line-height: 1.5;
}

.plan ul {
    display: grid;
    gap: 8px;
    margin: 12px 0 20px;
    padding: 0;
    list-style: none;
}

.plan li {
    display: flex;
    align-items: center;
    gap: 8px;
}

.plan li .pi {
    flex: none;
    color: var(--muted);
    font-size: 14px;
}

.plan > .p-button { margin-top: auto; }
.plan > .fine { margin-top: 8px; }

.know {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px 32px;
    margin: 0;
}

.know dt {
    color: var(--ink);
    font-weight: 500;
}

.know dd {
    max-width: 60ch;
    margin: 2px 0 0;
    color: var(--muted);
    line-height: 1.5;
}

@media (max-width: 700px) {
    .pair,
    .know { grid-template-columns: minmax(0, 1fr); }
}
</style>
