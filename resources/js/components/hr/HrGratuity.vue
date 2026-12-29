<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** End-of-service pay on a day: of everyone, and of one person in detail. The server works it out like a final settlement. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const today = isoDateInZone(office.workspace.timezone);
const on = ref(/^\d{4}-\d{2}-\d{2}$/.test(route.query.on || '') ? route.query.on : today);
const data = ref(null);
const failed = ref('');
const words = ref('');
const rows = computed(() => (data.value?.people || []).filter((row) => row.name.toLowerCase().includes(words.value.trim().toLowerCase())));
const base = computed(() => `/workspaces/${office.slug}/hr/gratuity`);

useRefresh(['smack-hr', 'smack-payroll'], load);
async function load() {
    const wanted = on.value;
    if (!wanted) return true;
    try {
        const answer = (await api.get(base.value, { params: { on: wanted } })).data;
        if (wanted !== on.value) return true;
        data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (wanted === on.value && !data.value) failed.value = errorText(error);

        return false;
    }
}

/* One person, also when the address asks for them. */
const open = ref(null);
const detail = ref(null);
const detailFailed = ref('');
const person = computed(() => open.value && (detail.value?.user || open.value));
async function loadOne() {
    const who = open.value;
    const wanted = on.value;
    if (!who || !wanted) return;
    try {
        const answer = (await api.get(`${base.value}/${who.id}`, { params: { on: wanted } })).data;
        if (who.id !== open.value?.id || wanted !== on.value) return;
        detail.value = answer;
        detailFailed.value = '';
    } catch (error) {
        if (who.id === open.value?.id) detailFailed.value = errorText(error);
    }
}
function show(user) {
    detail.value = null;
    detailFailed.value = '';
    open.value = user;
    loadOne();
}
function close() {
    open.value = null;
    if (route.query.person) router.replace({ query: { tab: 'gratuity' } });
}
watch(on, () => {
    // Not the figures of another day under this one.
    data.value = data.value?.set_up === false ? data.value : null;
    detail.value = null;
    load();
    loadOne();
});
watch(() => route.query.person, async (ref) => {
    if (!ref) return;
    const member = office.members.find((row) => row.ref === ref);
    if (member) return show(member);
    try {
        show((await api.get(`/workspaces/${office.slug}/hr/former/${ref}`)).data.user);
    } catch (error) {
        failed.value = errorText(error);
    }
}, { immediate: true });
const basisOf = (row) => `${payMoney(row.amount, row.currency)} ${{ monthly: 'a month', daily: 'a day', hourly: 'an hour' }[row.basis]}`;
const yearsOf = (years) => (years === 1 ? '1 year' : `${years} years`);
</script>

<template>
    <section class="panel asset-panel">
        <div class="asset-filters">
            <div class="hr-day"><label for="gratuity-on">If they leave on</label><DateField v-model="on" input-id="gratuity-on" /></div>
            <InputText v-if="data?.people.length" v-model="words" class="asset-search" type="search" placeholder="Person" aria-label="Search people" maxlength="120" />
        </div>
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!data" height="14rem" border-radius="14px" />
        <div v-else-if="!data.set_up" class="empty-mini">
            <i class="pi pi-calculator" />
            <p>Say first how end-of-service pay is worked out: how many days of pay for each year. It is in Settings, Payroll, under “When someone leaves”.</p>
            <Button v-if="office.can('payroll.setup')" label="Open payroll settings" size="small" @click="router.push(`/w/${office.slug}/settings#payroll`)" />
        </div>
        <template v-else>
            <div class="stat-strip hr-stats">
                <div v-for="row in data.totals" :key="row.currency" class="stat-card"><div><strong>{{ payMoney(row.amount, row.currency) }}</strong><small>For everyone paid in {{ row.currency }}</small></div></div>
            </div>
            <DataTable v-if="data.people.length" :value="rows" data-key="user_id" paginator :rows="20" :always-show-paginator="false" removable-sort scrollable class="attendance-table pay-table hr-table" @row-click="({ data: row }) => show(row.user)">
                <Column field="name" header="Person" sortable><template #body="{ data: row }"><button type="button" class="hr-link" @click.stop="show(row.user)">{{ row.name }}</button></template></Column>
                <Column field="since" header="Since" sortable><template #body="{ data: row }">{{ shortDay(row.since) }}<i v-if="!row.since_known" class="pi pi-exclamation-circle hr-warn" role="img" aria-label="No start date" v-tooltip.top="'No start date in their details, so the day they joined SmackChat counts'" /></template></Column>
                <Column field="years" header="Years" sortable class="num" />
                <Column field="amount" header="Basic pay" class="num"><template #body="{ data: row }">{{ basisOf(row) }}</template></Column>
                <Column field="service.amount" header="Gratuity" sortable class="num"><template #body="{ data: row }"><strong>{{ row.service ? payMoney(row.service.amount, row.currency) : '—' }}</strong></template></Column>
            </DataTable>
            <div v-else class="empty-mini"><i class="pi pi-wallet" /><p>Nobody has a salary in Payroll yet.</p></div>
            <p v-if="data.no_salary.length" class="fine">Not counted, because they have no salary on that day: {{ data.no_salary.join(', ') }}.</p>
            <p class="fine">An estimate by your own payroll rules, with the salary set for that day. Check the rules against the law that applies to you.</p>
        </template>

        <Dialog :visible="!!open" modal :style="{ width: '30rem' }" class="smack-dialog" @update:visible="close">
            <template #header><div class="dialog-title"><div><strong>{{ person?.name }}</strong><small>If they leave on {{ shortDay(on) }}</small></div></div></template>
            <p v-if="detailFailed">{{ detailFailed }}</p>
            <Skeleton v-else-if="!detail" height="10rem" border-radius="14px" />
            <p v-else-if="!detail.estimate">They have no salary in Payroll on that day.</p>
            <div v-else class="form-stack">
                <div class="detail-rows">
                    <div><span>Start date</span><strong>{{ shortDay(detail.estimate.since) }}</strong></div>
                    <div><span>Time here</span><strong>{{ yearsOf(detail.estimate.years) }}</strong></div>
                    <div><span>Basic pay</span><strong>{{ basisOf(detail.estimate) }}</strong></div>
                    <div><span>Gratuity<small v-if="detail.estimate.service?.how">{{ detail.estimate.service.how }}</small></span><strong>{{ payMoney(detail.estimate.service?.amount || 0, detail.estimate.currency) }}</strong></div>
                    <div><span>Unused leave<small>{{ detail.estimate.unused_days }} days</small></span><strong>{{ payMoney(detail.estimate.leave?.amount || 0, detail.estimate.currency) }}</strong></div>
                    <div class="hr-total"><span>Together</span><strong>{{ payMoney(detail.estimate.total, detail.estimate.currency) }}</strong></div>
                </div>
                <p v-if="!detail.set_up" class="settings-note"><i class="pi pi-info-circle" aria-hidden="true" /><span>End-of-service pay is not set up in Settings, Payroll, so it counts as nothing here.</span></p>
                <p v-if="!detail.estimate.since_known" class="settings-note"><i class="pi pi-exclamation-circle" aria-hidden="true" /><span>There is no start date in their details, so the day they joined SmackChat counts. <RouterLink :to="`/w/${office.slug}/members/${detail.user.ref}`">Enter it</RouterLink> for a right figure.</span></p>
                <p class="fine">Pay for the last month, loans and expenses are not in it. The final settlement in Payroll adds them.</p>
            </div>
        </Dialog>
    </section>
</template>
