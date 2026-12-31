<script setup>
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import HrWait from '@/components/hr/HrWait.vue';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** End-of-service pay on a day: of everyone, and of one person beside the list. The server works it out like a final settlement. */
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
/** Who is open is in the address. Another page can send someone here with a person and their last day. */
const select = (user) => router.replace({ query: { tab: 'gratuity', person: user?.ref, on: user ? on.value : undefined } });
watch(on, () => {
    // Not the figures of another day under this one.
    data.value = data.value?.set_up === false ? data.value : null;
    detail.value = null;
    load();
    loadOne();
    if (open.value) select(open.value);
});
watch(() => route.query.person, async (ref) => {
    if (!ref) {
        open.value = null;

        return;
    }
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
    <UiBar>
        <div class="day"><label for="gratuity-on">If they leave on</label><DateField v-model="on" input-id="gratuity-on" /></div>
        <UiSearch v-if="data?.people.length" v-model="words" placeholder="Find a person" />
        <span v-if="data?.set_up" class="count-note">{{ rows.length === 1 ? '1 person' : `${rows.length} people` }}</span>
    </UiBar>

    <HrWait v-if="failed || !data" :failed="failed" @again="load" />
    <UiEmpty v-else-if="!data.set_up" kind="state" icon="pi pi-calculator" title="Say first how it is worked out">
        How many days of pay each year of service is worth is in Settings, Payroll, under “When someone leaves”.
        <template v-if="office.can('payroll.setup')" #action><Button label="Open payroll settings" @click="router.push(`/w/${office.slug}/settings#payroll`)" /></template>
    </UiEmpty>
    <template v-else>
        <UiStats v-if="data.totals.length" class="totals"><UiStat v-for="row in data.totals" :key="row.currency" :label="`Everyone paid in ${row.currency}`" :value="payMoney(row.amount, row.currency)" :note="`If all of them leave on ${shortDay(on)}`" /></UiStats>
        <div class="table-wrap">
            <DataTable :value="rows" data-key="user_id" paginator :rows="50" :always-show-paginator="false" removable-sort class="opens" :table-style="{ minWidth: '620px' }" :row-class="(row) => ({ 'is-open': row.user_id === open?.id })" @row-click="({ data: row }) => select(row.user)">
                <Column field="name" header="Name" sortable><template #body="{ data: row }"><button type="button" class="who" @click.stop="select(row.user)"><PersonAvatar :person="row.user" /><span class="two-lines"><strong>{{ row.name }}</strong><small>{{ row.user.title }}</small></span></button></template></Column>
                <Column field="since" header="Since" sortable class="roomy" header-class="roomy"><template #body="{ data: row }">{{ shortDay(row.since) }}<i v-if="!row.since_known" class="pi pi-exclamation-circle guess" role="img" aria-label="No start date" v-tooltip.top="'No start date in their details, so the day they joined SmackChat counts'" /></template></Column>
                <Column field="years" header="Years" sortable class="num roomy" header-class="num roomy" />
                <Column field="amount" header="Basic pay" class="num roomy" header-class="num roomy"><template #body="{ data: row }">{{ basisOf(row) }}</template></Column>
                <Column field="service.amount" header="Gratuity" sortable class="num" header-class="num"><template #body="{ data: row }"><strong>{{ row.service ? payMoney(row.service.amount, row.currency) : '' }}</strong></template></Column>
                <template #empty>{{ words ? 'Nobody matches.' : 'Nobody has a salary in Payroll yet.' }}</template>
            </DataTable>
        </div>
        <p v-if="data.no_salary.length" class="fine note">Not counted, because they have no salary on that day: {{ data.no_salary.join(', ') }}.</p>
        <p class="fine note">An estimate by your own payroll rules, with the salary set for that day. Check the rules against the law that applies to you.</p>
    </template>

    <Teleport to="#hr-peek" defer>
        <UiPeek v-if="open" :key="open.id" title="Gratuity estimate" @close="select(null)">
            <div class="peek-part first"><div class="record-head"><PersonAvatar :person="person" size="xlarge" /><div><h2>{{ person.name }}</h2><p>If they leave on {{ shortDay(on) }}</p></div></div></div>
            <div v-if="detailFailed" class="peek-part"><UiNotice tone="danger">{{ detailFailed }}</UiNotice></div>
            <div v-else-if="!detail" class="peek-part"><Skeleton height="10rem" /></div>
            <div v-else-if="!detail.estimate" class="peek-part"><p>They have no salary in Payroll on that day.</p></div>
            <template v-else>
                <div class="peek-part">
                    <h3>What they would get</h3>
                    <div class="sums">
                        <div><span>Gratuity<small v-if="detail.estimate.service?.how">{{ detail.estimate.service.how }}</small></span><span>{{ payMoney(detail.estimate.service?.amount || 0, detail.estimate.currency) }}</span></div>
                        <div><span>Unused leave<small>{{ detail.estimate.unused_days }} days</small></span><span>{{ payMoney(detail.estimate.leave?.amount || 0, detail.estimate.currency) }}</span></div>
                        <div class="total"><span>Together</span><span>{{ payMoney(detail.estimate.total, detail.estimate.currency) }}</span></div>
                    </div>
                    <p class="fine">Pay for the last month, loans and expenses are not in it. The final settlement in Payroll adds them.</p>
                </div>
                <div class="peek-part">
                    <h3>Worked out from</h3>
                    <UiFacts :items="[{ label: 'Start date', value: shortDay(detail.estimate.since) }, { label: 'Time here', value: yearsOf(detail.estimate.years) }, { label: 'Basic pay', value: basisOf(detail.estimate) }]" />
                    <UiNotice v-if="!detail.set_up" class="later">End-of-service pay is not set up in Settings, Payroll, so it counts as nothing here.</UiNotice>
                    <UiNotice v-if="!detail.estimate.since_known" tone="warn" class="later">There is no start date in their details, so the day they joined SmackChat counts. <RouterLink :to="`/w/${office.slug}/members/${detail.user.ref}`">Enter it</RouterLink> for a right figure.</UiNotice>
                </div>
            </template>
        </UiPeek>
    </Teleport>
</template>

<style scoped>
.day {
    display: flex;
    align-items: center;
    gap: 10px;
}

.day label { font-weight: 500; white-space: nowrap; }
.day :deep(.p-datepicker) { width: 150px; }

/* The table under it brings the line. */
.totals.stat-strip { border-bottom: 0; }

.guess {
    margin-left: 6px;
    color: var(--warn);
    font-size: 14px;
    vertical-align: -2px;
}

.note { padding: 12px var(--edge) 0; }
.note + .note { padding-top: 4px; }

.sums { margin-bottom: 10px; }
.sums > div > span:last-child { white-space: nowrap; }

.sums small {
    display: block;
    color: var(--muted);
    font-size: var(--type-sm);
}

.later { margin-top: 10px; }

@media (max-width: 700px) {
    .day :deep(.p-datepicker) { width: 176px; }
}
</style>
