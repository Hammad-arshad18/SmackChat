<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import LeaveDecisionDialog from '@/components/LeaveDecisionDialog.vue';
import LeaveRequestDialog from '@/components/LeaveRequestDialog.vue';
import AwayLine from '@/components/leave/AwayLine.vue';
import LeaveBalances from '@/components/leave/LeaveBalances.vue';
import LeavePeek from '@/components/leave/LeavePeek.vue';
import OwnRequests from '@/components/leave/OwnRequests.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import UiStepper from '@/components/ui/UiStepper.vue';
import { isOver, LEAVE_STATUS, LEAVE_TONES, leaveDates, payLabel } from '@/lib/leave';
import { createPoll } from '@/lib/poll';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const confirm = useConfirm();
const route = useRoute();
const router = useRouter();

const thisYear = Number(isoDateInZone(office.workspace.timezone).slice(0, 4));
const year = ref(thisYear);
const data = ref(null);
const failed = ref('');
const asking = ref(false);
const deciding = ref(null);
// Live tabs hear `leave.changed`; this is for the ones that cannot.
const poll = createPoll(async () => {
    if (!await load(true)) throw new Error('Leave did not load.');
}, ({ hidden }) => (hidden ? null : 120000));

const person = (id) => office.members.find((member) => member.id === id);
const away = computed(() => (data.value?.away || []).filter((row) => person(row.user_id)));
const today = computed(() => isoDateInZone(office.workspace.timezone));

/** The owner and admins have everyone's requests, an approver those of the people they decide for. */
const decides = ref(office.manages);
const tab = computed(() => (route.query.tab === 'yours' || (decides.value && route.query.tab === 'requests') ? route.query.tab : 'mine'));
const tabs = computed(() => [
    { value: 'mine', label: 'Your leave' },
    { value: 'yours', label: 'Your requests', count: data.value?.mine.length },
    ...(decides.value ? [{ value: 'requests', label: office.manages ? 'Everyone’s requests' : 'Requests you decide on', count: data.value?.all.length }] : []),
]);

/** Your own that something still happens to: not decided, still to come, or going on. The next one first. */
const ahead = computed(() => (data.value?.mine || []).filter((row) => !isOver(row, today.value)).toReversed());
const approver = computed(() => (data.value?.approver && data.value.approver.id !== auth.user.id ? data.value.approver.name : ''));
const own = ref('all');
const ownListed = computed(() => (data.value?.mine || []).filter((row) => own.value === 'all' || row.status === own.value));
/** Days of next year are counted in next year, so this year's table does not have them. */
const nextYear = computed(() => year.value === thisYear && (data.value?.mine || []).some((row) => ['pending', 'approved'].includes(row.status) && Number(row.end_date.slice(0, 4)) > thisYear));

/** The request that is open beside the list. A request has no ref, so it is not in the address. */
const openId = ref(null);
const opened = computed(() => (data.value?.[tab.value === 'requests' ? 'all' : 'mine'] || []).find((row) => row.id === openId.value) || null);
const rowClass = (row) => ({ 'is-open': row.id === openId.value });
const pay = (row) => (row.status === 'approved' ? payLabel(row.paid_days, row.unpaid_days).replace(/^h/, 'H') : '');

function showTab(value) {
    openId.value = null;
    router.replace({ query: { ...route.query, tab: value === 'mine' ? undefined : value } });
}

/** What of everyone's requests is shown. */
const search = ref('');
const show = ref('all');
const statuses = [{ value: 'all', label: 'Any' }, ...Object.entries(LEAVE_STATUS).map(([value, { label }]) => ({ value, label }))];
const kind = ref('all');
const kinds = computed(() => [{ value: 'all', label: 'Any' }, ...[...new Set((data.value?.all || []).map((row) => row.type))].map((type) => ({ value: type, label: type }))]);
const listed = computed(() => (data.value?.all || []).filter((row) => (show.value === 'all' || row.status === show.value) && (kind.value === 'all' || row.type === kind.value)
    && (!search.value.trim() || row.user.name.toLowerCase().includes(search.value.trim().toLowerCase()))));

const quiet = () => load(true);
onMounted(async () => {
    window.addEventListener('smack-leave', quiet);
    // Before the wait: leaving the page during it has to find a poll to stop.
    poll.start();
    await load();
});
onBeforeUnmount(() => {
    window.removeEventListener('smack-leave', quiet);
    poll.stop();
});
watch(year, () => {
    // One year's days never stand under the next one.
    data.value = null;
    failed.value = '';
    openId.value = null;
    load();
});

async function load(silent = false) {
    const wanted = year.value;
    try {
        const { data: next } = await api.get(`/workspaces/${office.slug}/leave`, { params: { year: wanted } });
        if (wanted !== year.value) return true;
        data.value = next;
        decides.value = office.manages || next.all.length > 0;
        failed.value = '';

        return true;
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
        else if (!silent) toast.add({ severity: 'error', summary: 'Leave', detail: errorText(error), life: 4000 });

        return false;
    }
}

function cancel(row) {
    confirm.require({
        header: row.status === 'approved' ? 'Cancel this leave?' : 'Withdraw this request?',
        message: row.status === 'approved'
            ? `${leaveDates(row.start_date, row.end_date, row.half)} will be ordinary working time again, and paid days go back to the quota.`
            : `Your request for ${leaveDates(row.start_date, row.end_date, row.half)} will not be decided on.`,
        acceptLabel: row.status === 'approved' ? 'Cancel leave' : 'Withdraw',
        rejectLabel: 'Keep it',
        acceptProps: { severity: 'danger' },
        rejectProps: { severity: 'secondary' },
        accept: async () => {
            try {
                await api.post(`/workspaces/${office.slug}/leave/requests/${row.id}/cancel`);
                toast.add({ severity: 'success', summary: 'Leave', detail: row.status === 'approved' ? 'The leave is cancelled.' : 'The request is withdrawn.', life: 2600 });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Leave', detail: errorText(error), life: 4500 });
            }
            await load(true);
        },
    });
}
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment :model-value="tab" :options="tabs" aria-label="Whose leave" @update:model-value="showTab" />
            <template #end>
                <UiStepper :label="String(year)" what="year" @step="(way) => { if (way < 0 || year <= thisYear) year += way; }" @now="year = thisYear" />
                <Button label="Ask for leave" icon="pi pi-plus" :disabled="!data?.types.length" @click="asking = true" />
            </template>
        </UiBar>

        <UiEmpty v-if="failed" kind="state" icon="pi pi-exclamation-circle" title="Leave did not load">
            {{ failed }}
            <template #action><Button label="Try again" icon="pi pi-refresh" severity="secondary" @click="load()" /></template>
        </UiEmpty>
        <div v-else-if="!data" class="part"><Skeleton height="16rem" border-radius="8px" /></div>

        <template v-else-if="tab === 'mine'">
            <div v-if="data.to_decide.length" class="part"><ApprovalsHint :count="data.to_decide.length" /></div>
            <LeaveBalances v-if="data.balances.length" :balances="data.balances" :year="year" />
            <UiEmpty v-else kind="state" icon="pi pi-calendar-minus" title="No leave types are set up yet">
                <RouterLink v-if="office.can('leave.manage')" class="text-link" :to="`/w/${office.slug}/settings#leave`">Add them in Settings</RouterLink>
                <template v-else>The owner or an admin adds them in Settings.</template>
            </UiEmpty>

            <div v-if="nextYear" class="part next"><UiNotice icon="pi pi-calendar">You have leave in {{ thisYear + 1 }}. Its days count in that year. <button type="button" class="text-link" @click="year = thisYear + 1">Show {{ thisYear + 1 }}</button></UiNotice></div>

            <section class="block" aria-labelledby="mine-title">
                <header>
                    <h2 id="mine-title" class="section-title">Asked for and coming up</h2>
                    <p v-if="data.approver" class="muted">{{ approver ? `${approver} decides` : 'You decide on your own' }}</p>
                    <button v-if="data.mine.length" type="button" class="text-link all" @click="showTab('yours')">All your requests</button>
                </header>
                <OwnRequests v-if="ahead.length" :rows="ahead" :today="today" :approver="approver" :open-id="openId" @open="(id) => openId = id" @cancel="cancel" />
                <UiEmpty v-else icon="pi pi-calendar">Nothing is waiting for a decision or still to come.</UiEmpty>
            </section>

            <section class="block" aria-labelledby="away-title">
                <header><h2 id="away-title" class="section-title">Who is away</h2><p class="muted">The next 30 days</p></header>
                <div v-if="away.length" class="lines"><AwayLine :rows="away" :person-of="person" :today="today" /></div>
                <UiEmpty v-else icon="pi pi-users">Nobody has leave coming up.</UiEmpty>
            </section>
        </template>

        <template v-else-if="tab === 'yours'">
            <UiBar v-if="data.mine.length > 1">
                <UiPick v-model="own" label="Status" :options="statuses" none="all" />
                <span class="count-note">{{ ownListed.length }} {{ ownListed.length === 1 ? 'request' : 'requests' }}</span>
            </UiBar>
            <OwnRequests v-if="ownListed.length" :rows="ownListed" :today="today" :approver="approver" :open-id="openId" @open="(id) => openId = id" @cancel="cancel" />
            <UiEmpty v-else kind="state" icon="pi pi-calendar" :title="data.mine.length ? 'No requests with this status' : `You have not asked for leave in ${year}`">
                <template #action><Button v-if="!data.mine.length && data.types.length" label="Ask for leave" severity="secondary" @click="asking = true" /></template>
            </UiEmpty>
        </template>

        <template v-else>
            <UiBar v-if="data.all.length > 1">
                <UiSearch v-model="search" placeholder="Find a person" />
                <UiPick v-if="kinds.length > 2" v-model="kind" label="Type" :options="kinds" none="all" />
                <UiPick v-model="show" label="Status" :options="statuses" none="all" />
                <span class="count-note">{{ listed.length }} in {{ year }}</span>
            </UiBar>
            <div v-if="data.to_decide.length" class="part"><ApprovalsHint :count="data.to_decide.length" /></div>
            <div class="table-wrap">
                <DataTable :value="listed" data-key="id" paginator :rows="25" :always-show-paginator="false" removable-sort class="opens" :row-class="rowClass" @row-click="openId = $event.data.id">
                    <Column field="user.name" header="Name" sortable>
                        <template #body="{ data: row }"><button type="button" class="who" :aria-label="`${row.user.name}, ${leaveDates(row.start_date, row.end_date, row.half)}`" @click.stop="openId = row.id"><PersonAvatar :person="row.user" /><span class="two-lines"><strong>{{ row.user.name }}</strong><small class="narrow">{{ row.type }}</small></span></button></template>
                    </Column>
                    <Column field="type" header="Type" sortable class="roomy" header-class="roomy" />
                    <Column field="start_date" header="Dates" sortable><template #body="{ data: row }">{{ leaveDates(row.start_date, row.end_date, row.half) }}</template></Column>
                    <Column header="Pay" class="roomy" header-class="roomy"><template #body="{ data: row }">{{ pay(row) }}</template></Column>
                    <Column field="status" header="Status" sortable><template #body="{ data: row }"><UiState :tone="LEAVE_TONES[row.status]">{{ LEAVE_STATUS[row.status].label }}</UiState></template></Column>
                    <template #empty><UiEmpty kind="state" icon="pi pi-calendar" :title="data.all.length ? 'No requests match these filters' : `No requests in ${year}`" /></template>
                </DataTable>
            </div>
        </template>

        <template v-if="opened" #peek>
            <LeavePeek :key="opened.id" :request="opened" :mine="tab !== 'requests'" :today="today" :approver="approver" @close="openId = null" @review="deciding = opened" @cancel="cancel(opened)" />
        </template>
    </UiSplit>

    <LeaveRequestDialog v-model:visible="asking" :types="data?.types || []" :balances="data?.balances" :approver="data?.approver" @sent="load(true)" />
    <LeaveDecisionDialog v-model:request="deciding" @decided="load(true)" />
</template>

<style scoped>
.part { padding: 0 var(--edge) 14px; }

.next { padding: 14px var(--edge) 0; }
.block { margin-top: 28px; }

.block > header {
    display: flex;
    align-items: baseline;
    gap: 12px;
    padding: 0 var(--edge) 10px;
}

.all { margin-left: auto; }

.block > .empty-mini { padding-inline: var(--edge); border-top: 1px solid var(--line); }

.lines {
    --row-edge: var(--edge);
    border-block: 1px solid var(--line);
}

.narrow { display: none; }

@media (max-width: 700px) {
    /* Who decides is under each request, too. */
    .block > header:has(.all) .muted { display: none; }
    .all { white-space: nowrap; }
    :deep(.roomy) { display: none; }
    .who:has(.two-lines) { min-width: 132px; }
    .narrow { display: block; }
}
</style>
