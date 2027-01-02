<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import ApprovalDialogs from '@/components/approvals/ApprovalDialogs.vue';
import RequestDetails from '@/components/approvals/RequestDetails.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { approvalLine, isStep, kindOf, kindsIn, outcomeOf } from '@/lib/approvals';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { timeAgo } from '@/time';
import { useToast } from '@/toast';

/** Everything this person decides on, whatever it is about: leave, money, payrolls, supplies, letters and documents. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const items = ref(null);
const failed = ref('');
const busy = ref('');
const only = ref('');
const show = computed(() => (route.query.tab === 'decided' ? 'decided' : 'waiting'));
const tabs = computed(() => [{ value: 'waiting', label: 'Waiting', count: office.approvals.waiting || undefined }, { value: 'decided', label: 'Decided by you' }]);
const kinds = computed(() => kindsIn(items.value || []));
const filters = computed(() => [{ value: '', label: 'Everything', count: items.value?.length || 0 }, ...kinds.value]);
/** A kind whose last request was decided is no longer in the filter. */
const chosen = computed({ get: () => (kinds.value.some((kind) => kind.value === only.value) ? only.value : ''), set: (value) => { only.value = value; } });
const rows = computed(() => (items.value || []).filter((item) => !chosen.value || item.kind === chosen.value).map((item) => {
    const line = approvalLine(item);
    const [first, ...rest] = line.what.split(' · ');

    return { ...item, line, first, rest: rest.join(', ') };
}));
const groups = computed(() => (show.value === 'decided'
    ? [{ title: 'Decided by you', rows: rows.value }]
    : [{ title: 'To approve', rows: rows.value.filter((item) => !isStep(item)) }, { title: 'Approved, next step is yours', rows: rows.value.filter(isStep) }]
).filter((group) => group.rows.length));

useRefresh(['smack-leave', 'smack-payroll', 'smack-supplies', 'smack-hr'], load);
watch(show, () => {
    items.value = null;
    only.value = '';
    openKey.value = null;
    load();
});
let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/approvals`, { params: { show: show.value } });
        if (mine !== asked) return true;
        items.value = data.items;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !items.value) failed.value = errorText(error);

        return false;
    }
}
/** After a decision, or when someone else was faster. */
function again() {
    load();
    office.refreshMembers().catch(() => {});
}

/** The request beside the list. It is not in the address: most of them have only a number, which does not belong there. */
const openKey = ref(null);
const open = computed(() => rows.value.find((item) => item.key === openKey.value) || null);
const dialogs = ref(null);
const pageOf = ({ kind, data }) => ({ payroll: `/w/${office.slug}/payroll/${data.ref}`, supplies: `/w/${office.slug}/supplies/${data.ref}` })[kind];
const stateOf = (item) => (show.value === 'decided' ? outcomeOf(item).label : isStep(item) ? 'Approved' : 'Waiting for you');

/** The steps that need nothing but a press. */
async function step(item, name, done) {
    busy.value = item.key;
    try {
        await api.post(`/workspaces/${office.slug}/supplies/${item.data.ref}/${name}`);
        toast.add({ severity: 'success', summary: item.data.number, detail: done, life: 2800 });
    } catch (error) {
        toast.add({ severity: 'error', summary: item.data.number, detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
        again();
    }
}
/** What can be done with a request, in its row and beside the list. The dialogs carry the checks of a decision. */
function actionsOf(item) {
    if (show.value === 'decided') return [];
    const { can, number, requested_by: who, mine } = item.data;
    if (!isStep(item)) {
        return [item.kind === 'payroll'
            ? { label: 'Open', long: 'Open the payroll', says: `Open the payroll ${item.line.who}`, run: () => dialogs.value.review(item) }
            : { label: 'Review', long: 'Approve or decline', says: `Review ${kindOf(item.kind).label.toLowerCase()}: ${item.line.who}`, run: () => dialogs.value.review(item) }];
    }

    return [
        can.release && { label: 'Release money', says: `Release money for ${number}`, run: () => dialogs.value.release(item.data) },
        can.issue && { label: 'Mark as issued', says: `Mark ${number} as issued`, waits: true, run: () => step(item, 'issue', `Issued. ${who} is asked to confirm.`) },
        can.receive && !mine && { label: 'Close as received', says: `Close ${number} as received`, waits: true, run: () => step(item, 'receive', 'Closed as received.') },
    ].filter(Boolean);
}
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment :model-value="show" :options="tabs" aria-label="Which approvals" @update:model-value="(value) => router.push({ query: value === 'decided' ? { tab: value } : {} })" />
            <UiPick v-if="kinds.length > 1" v-model="chosen" label="Kind" :options="filters" none="" />
            <span v-if="items && kinds.length > 1" class="count-note">{{ rows.length === 1 ? '1 request' : `${rows.length} requests` }}</span>
        </UiBar>

        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load" /></template></UiNotice>
        <Skeleton v-else-if="!items" height="14rem" />
        <UiEmpty v-else-if="!groups.length" kind="state" icon="pi pi-check-circle" :title="show === 'decided' ? 'You have not decided on anything yet' : 'Nothing waits for you'" />
        <section v-for="group in groups" v-else :key="group.title">
            <h2 v-if="groups.length > 1" class="section-title group">{{ group.title }}</h2>
            <div class="table-wrap">
                <DataTable
                    :value="group.rows"
                    data-key="key"
                    paginator
                    :rows="50"
                    :always-show-paginator="false"
                    class="opens"
                    :table-style="{ minWidth: '700px' }"
                    :row-class="(item) => ({ 'is-open': item.key === openKey })"
                    @row-click="openKey = $event.data.key"
                >
                    <Column header="Who" body-class="whom">
                        <template #body="{ data: item }">
                            <button type="button" class="who" :aria-label="`Open ${kindOf(item.kind).label.toLowerCase()}: ${item.line.who}`" @click.stop="openKey = item.key">
                                <PersonAvatar v-if="item.line.person" :person="item.line.person" /><span v-else class="mark"><i :class="kindOf(item.kind).icon" aria-hidden="true" /></span>
                                <span class="two-lines"><strong>{{ item.line.who }}</strong><small>{{ kindOf(item.kind).label }}</small></span>
                            </button>
                        </template>
                    </Column>
                    <Column header="What">
                        <template #body="{ data: item }"><span class="says">{{ item.first }}</span><small v-if="item.rest" class="says muted">{{ item.rest }}</small><small v-if="item.line.warning" class="over">{{ item.line.warning }}</small></template>
                    </Column>
                    <Column v-if="group.rows.some((item) => item.line.figure)" header="Amount or days" class="num" header-class="num"><template #body="{ data: item }">{{ item.line.figure }}</template></Column>
                    <Column :header="show === 'decided' ? 'Decided' : 'Asked'"><template #body="{ data: item }"><span class="muted when">{{ timeAgo(item.at) }}</span></template></Column>
                    <Column v-if="show === 'decided'" header="State"><template #body="{ data: item }"><UiState :tone="outcomeOf(item).tone">{{ outcomeOf(item).label }}</UiState></template></Column>
                    <Column v-else header="">
                        <template #body="{ data: item }">
                            <span class="do"><Button v-for="action in actionsOf(item)" :key="action.label" :label="action.label" size="small" severity="secondary" :aria-label="action.says" :loading="action.waits && busy === item.key" @click.stop="action.run" /></span>
                        </template>
                    </Column>
                </DataTable>
            </div>
        </section>

        <template v-if="open" #peek>
            <UiPeek :key="open.key" :title="kindOf(open.kind).label" :to="pageOf(open)" :to-label="open.kind === 'payroll' ? 'Open the payroll' : 'Open the request'" @close="openKey = null">
                <div class="peek-part first">
                    <div class="record-head">
                        <PersonAvatar v-if="open.line.person" :person="open.line.person" size="large" /><span v-else class="mark"><i :class="kindOf(open.kind).icon" aria-hidden="true" /></span>
                        <div><h2>{{ open.line.who }}</h2><p>{{ show === 'decided' ? 'Decided' : 'Asked' }} {{ timeAgo(open.at) }}</p></div>
                    </div>
                    <div v-if="actionsOf(open).length" class="peek-actions">
                        <Button v-for="(action, index) in actionsOf(open)" :key="action.label" :label="action.long || action.label" :severity="index ? 'secondary' : undefined" :loading="action.waits && busy === open.key" @click="action.run" />
                    </div>
                    <p v-if="open.line.warning && (open.kind !== 'deduction' || open.data.was === null)" class="over">{{ open.line.warning }}</p>
                </div>
                <RequestDetails :item="open" :state="stateOf(open)" />
            </UiPeek>
        </template>
    </UiSplit>
    <ApprovalDialogs ref="dialogs" @decided="again" />
</template>

<style scoped>
.group { padding: 4px var(--edge) 10px; }
section + section .group { padding-top: 24px; }

.table-wrap :deep(.whom) { min-width: 190px; }

.says {
    display: block;
    line-height: 1.4;
    overflow-wrap: anywhere;
}

.says.muted::first-letter { text-transform: uppercase; }

.over {
    display: block;
    color: var(--warn-ink);
}

.when { white-space: nowrap; }

.do {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
}

.peek-actions { margin-top: 14px; }
.peek .over { margin-top: 12px; }
</style>
