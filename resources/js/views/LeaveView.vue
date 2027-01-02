<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import LeaveDecisionDialog from '@/components/LeaveDecisionDialog.vue';
import LeaveRequestDialog from '@/components/LeaveRequestDialog.vue';
import { daysLabel, LEAVE_STATUS, leaveDates, leaveProgress, payLabel } from '@/lib/leave';
import { createPoll } from '@/lib/poll';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { formatDay, isoDateInZone } from '@/time';

const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const confirm = useConfirm();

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
watch(year, () => load());

async function load(silent = false) {
    const wanted = year.value;
    try {
        const { data: next } = await api.get(`/workspaces/${office.slug}/leave`, { params: { year: wanted } });
        if (wanted !== year.value) return true;
        data.value = next;
        failed.value = '';

        return true;
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
        else if (!silent) toast.add({ severity: 'error', summary: 'Leave', detail: errorText(error), life: 4000 });

        return false;
    }
}

const approver = computed(() => (data.value?.approver && data.value.approver.id !== auth.user.id ? data.value.approver.name : ''));
/** Days of next year count in next year, so this year's balances do not have them. */
const nextYear = computed(() => year.value === thisYear && (data.value?.mine || []).some((row) => ['pending', 'approved'].includes(row.status) && Number(row.end_date.slice(0, 4)) > thisYear));
/** The dates have no year on them. */
const yearOf = (row) => (Number(row.start_date.slice(0, 4)) === year.value ? '' : ` ${row.start_date.slice(0, 4)}`);

function detail(row) {
    return [
        row.status === 'approved' ? payLabel(row.paid_days, row.unpaid_days) : '',
        row.reason,
        row.note ? `${row.decided_by || 'Approver'}: ${row.note}` : '',
    ].filter(Boolean).join(' · ');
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
        rejectProps: { severity: 'secondary', text: true },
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
    <div class="page leave-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Leave <span class="dot-sep">·</span> {{ year }}</p>
                <h1 class="display-title">Time off</h1>
                <p class="lede">What you have left, what you asked for, and who is away.</p>
            </div>
            <div class="page-tools">
                <div class="month-switcher">
                    <Button icon="pi pi-chevron-left" text rounded aria-label="Previous year" @click="year -= 1" />
                    <button type="button" class="month-label" @click="year = thisYear">{{ year }}</button>
                    <Button icon="pi pi-chevron-right" text rounded aria-label="Next year" :disabled="year > thisYear" @click="year += 1" />
                </div>
                <Button label="Ask for leave" icon="pi pi-plus" :disabled="!data?.types.length" @click="asking = true" />
            </div>
        </header>

        <section v-if="failed" class="panel">
            <p>{{ failed }}</p>
            <Button label="Try again" size="small" severity="secondary" outlined @click="load()" />
        </section>
        <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />

        <template v-else>
            <ApprovalsHint :count="data.to_decide.length" />
            <div v-if="data.balances.length" class="stat-strip">
                <div v-for="row in data.balances" :key="row.type_id" class="stat-card leave-balance">
                    <div>
                        <small>{{ row.name }}</small>
                        <strong v-if="row.remaining === null">No limit</strong>
                        <strong v-else>{{ Math.max(0, row.remaining) }} <span class="muted">of {{ row.quota + row.carried }} left</span></strong>
                        <small>
                            {{ row.taken }} used<template v-if="row.upcoming"> · {{ row.upcoming }} waiting</template><template v-if="row.pending"> · {{ row.pending }} pending</template><template v-if="row.lent"> · {{ row.lent }} taken in {{ year + 1 }}</template><template v-if="row.carried"> · {{ row.carried }} from {{ year - 1 }}</template><template v-if="row.remaining < 0"> · {{ -row.remaining }} over</template>
                        </small>
                    </div>
                </div>
            </div>
            <section v-else class="panel">
                <div class="empty-mini">
                    <i class="pi pi-calendar-minus" />
                    <p>
                        No leave types are set up yet.
                        <RouterLink v-if="office.can('leave.manage')" class="text-link" :to="`/w/${office.slug}/settings#leave`">Add them in Settings</RouterLink>
                        <template v-else>The owner or an admin adds them in Settings.</template>
                    </p>
                </div>
            </section>

            <p v-if="data.balances.some((row) => row.upcoming || row.pending)" class="fine leave-words">Waiting is approved and still to come. Pending is asked for and not decided yet, so it is not taken off what is left.</p>
            <p v-if="nextYear" class="settings-note leave-next">
                <i class="pi pi-calendar" aria-hidden="true" />
                <span>You have leave in {{ thisYear + 1 }}. Its days count in that year. <button type="button" class="text-link" @click="year = thisYear + 1">Show {{ thisYear + 1 }}</button></span>
            </p>

            <div class="attendance-grid leave-grid">
                <div class="leave-main">
                    <section class="panel">
                        <header class="card-head">
                            <div><p class="card-kicker">You</p><h2>Your requests</h2></div>
                            <span v-if="data.approver" class="fine">{{ data.approver.id === auth.user.id ? 'You decide your own' : `Goes to ${data.approver.name}` }}</span>
                        </header>
                        <ul v-if="data.mine.length" class="leave-list">
                            <li v-for="row in data.mine" :key="row.id">
                                <div class="setting-copy">
                                    <strong>{{ leaveDates(row.start_date, row.end_date, row.half) }}{{ yearOf(row) }}</strong>
                                    <small>{{ [row.type, daysLabel(row.days), detail(row)].filter(Boolean).join(' · ') }}</small>
                                    <small>{{ [leaveProgress(row, today, approver), row.asked_at ? `Asked on ${formatDay(row.asked_at)}` : ''].filter(Boolean).join(' · ') }}</small>
                                </div>
                                <Tag :value="LEAVE_STATUS[row.status].label" :severity="LEAVE_STATUS[row.status].severity" />
                                <Button v-if="row.can_cancel" :aria-label="`${row.status === 'pending' ? 'Withdraw' : 'Cancel'} ${leaveDates(row.start_date, row.end_date, row.half)}`" :label="row.status === 'pending' ? 'Withdraw' : 'Cancel'" size="small" severity="secondary" text @click="cancel(row)" />
                            </li>
                        </ul>
                        <div v-else class="empty-mini"><i class="pi pi-calendar" /><p>You have not asked for leave in {{ year }}.</p></div>
                    </section>
                </div>

                <section class="panel leave-away">
                    <header class="card-head">
                        <div><p class="card-kicker">Next 30 days</p><h2>Who is away</h2></div>
                    </header>
                    <ul v-if="away.length" class="leave-list">
                        <li v-for="row in away" :key="`${row.user_id}-${row.from}`">
                            <PersonAvatar :person="person(row.user_id)" />
                            <div class="setting-copy">
                                <strong>{{ person(row.user_id).name }}</strong>
                                <small>{{ row.type }} · {{ leaveDates(row.from, row.until, row.half) }}</small>
                            </div>
                            <Tag v-if="row.from <= today" value="Today" severity="info" />
                        </li>
                    </ul>
                    <div v-else class="empty-mini"><i class="pi pi-users" /><p>Nobody has leave coming up.</p></div>
                </section>
            </div>

            <section v-if="office.manages || data.all.length" class="panel">
                <header class="card-head">
                    <div><p class="card-kicker">{{ office.manages ? 'Everyone' : 'You approve for' }}</p><h2>{{ office.manages ? 'All requests' : 'Their requests' }} in {{ year }}</h2></div>
                </header>
                <DataTable :value="data.all" data-key="id" paginator :rows="10" :always-show-paginator="false" removable-sort scrollable class="attendance-table">
                    <Column field="user.name" header="Person" sortable>
                        <template #body="{ data: row }">
                            <div class="table-person"><PersonAvatar :person="row.user" /><span><strong>{{ row.user.name }}</strong><small>{{ row.type }}</small></span></div>
                        </template>
                    </Column>
                    <Column field="start_date" header="Dates" sortable>
                        <template #body="{ data: row }">{{ leaveDates(row.start_date, row.end_date, row.half) }}</template>
                    </Column>
                    <Column header="Details"><template #body="{ data: row }"><span class="leave-detail">{{ detail(row) || '—' }}</span></template></Column>
                    <Column field="status" header="Status" sortable>
                        <template #body="{ data: row }"><Tag :value="LEAVE_STATUS[row.status].label" :severity="LEAVE_STATUS[row.status].severity" /></template>
                    </Column>
                    <Column header="">
                        <template #body="{ data: row }">
                            <Button v-if="row.can_decide" :aria-label="`Review ${row.user.name}, ${leaveDates(row.start_date, row.end_date, row.half)}`" label="Review" size="small" text @click="deciding = row" />
                            <Button v-else-if="row.can_cancel && row.status === 'approved'" :aria-label="`Cancel ${row.user.name}, ${leaveDates(row.start_date, row.end_date, row.half)}`" label="Cancel" size="small" severity="secondary" text @click="cancel(row)" />
                        </template>
                    </Column>
                    <template #empty><div class="table-empty"><i class="pi pi-calendar" /><p>No requests in {{ year }}.</p></div></template>
                </DataTable>
            </section>
        </template>

        <LeaveRequestDialog v-model:visible="asking" :types="data?.types || []" :balances="data?.balances" :approver="data?.approver" @sent="load(true)" />
        <LeaveDecisionDialog v-model:request="deciding" @decided="load(true)" />
    </div>
</template>
