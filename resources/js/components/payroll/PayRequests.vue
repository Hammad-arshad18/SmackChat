<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import api, { errorText } from '@/api';
import RequestDetails from '@/components/approvals/RequestDetails.vue';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiState from '@/components/ui/UiState.vue';
import { labelOf, LOAN_KINDS, payMoney, REQUEST_STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { shortDay } from '@/lib/employees';
import { timeAgo } from '@/time';

/** Advances, loans and expenses of everyone: what waits for an answer, and what was decided. Deciding is on the Approvals page. */
const office = useOfficeStore();
const ui = useUiStore();
const data = ref(null);
const failed = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);

const quiet = () => load();
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load() {
    try {
        data.value = (await api.get(`${base.value}/requests`)).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}

const all = computed(() => [
    ...data.value.loans.map((row) => ({ ...row, type: 'loan', key: `loan-${row.id}`, title: labelOf(LOAN_KINDS, row.kind), detail: [row.installments > 1 ? `${row.installments} installments` : 'Back in one go', row.reason].filter(Boolean).join(', ') })),
    ...data.value.expenses.map((row) => ({ ...row, type: 'expense', key: `expense-${row.id}`, title: row.category, detail: [shortDay(row.spent_on), row.description].filter(Boolean).join(', ') })),
].sort((a, b) => b.asked_at.localeCompare(a.asked_at)));
const waits = (row) => row.status === 'pending';
const mineToDecide = computed(() => all.value.filter((row) => waits(row) && row.can_decide).length);

const show = ref('all');
const search = ref('');
const tabs = computed(() => [
    { value: 'all', label: 'All', count: all.value.length },
    { value: 'waiting', label: 'Waiting', count: all.value.filter(waits).length },
    { value: 'decided', label: 'Decided', count: all.value.filter((row) => !waits(row)).length },
]);
/** What waits for an answer comes first. */
const rows = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return all.value.filter((row) => (show.value === 'all' || waits(row) === (show.value === 'waiting')) && (!needle || `${row.user.name} ${row.title}`.toLowerCase().includes(needle)))
        .sort((a, b) => Number(waits(b)) - Number(waits(a)));
});
const openKey = ref(null);
const open = computed(() => data.value && all.value.find((row) => row.key === openKey.value));

function openReceipt(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/expenses/${row.id}/receipt`, name: `Receipt.${row.receipt.extension}`, extension: row.receipt.extension, kind: row.receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
</script>

<template>
    <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load()" /></template></UiNotice>
    <Skeleton v-else-if="!data" height="16rem" />
    <template v-else>
        <UiBar>
            <UiSegment v-model="show" :options="tabs" aria-label="Which requests" />
            <UiSearch v-model="search" placeholder="Find a person" />
        </UiBar>
        <ApprovalsHint :count="mineToDecide" class="hint" />
        <div class="table-wrap">
            <DataTable :value="rows" data-key="key" paginator :rows="50" :always-show-paginator="false" class="opens" :table-style="{ minWidth: '680px' }" :row-class="(row) => ({ 'is-open': row.key === openKey })" @row-click="openKey = $event.data.key">
                <Column header="Name">
                    <template #body="{ data: row }">
                        <button type="button" class="who" :aria-label="`Open the request of ${row.user.name}`" @click.stop="openKey = row.key"><PersonAvatar :person="row.user" /><span class="line">{{ row.user.name }}</span></button>
                    </template>
                </Column>
                <Column header="For"><template #body="{ data: row }"><span class="two-lines about"><strong>{{ row.title }}</strong><small>{{ row.detail }}</small></span></template></Column>
                <Column header="Asked"><template #body="{ data: row }"><span class="muted line">{{ timeAgo(row.asked_at) }}</span></template></Column>
                <Column header="State"><template #body="{ data: row }"><UiState :tone="REQUEST_STATUS[row.status].tone">{{ REQUEST_STATUS[row.status].label }}</UiState></template></Column>
                <Column header="" class="receipt"><template #body="{ data: row }"><Button v-if="row.receipt" icon="pi pi-paperclip" size="small" severity="secondary" text :aria-label="`Open the receipt of ${row.user.name}`" @click.stop="openReceipt(row)" /></template></Column>
                <Column header="Amount" class="num" header-class="num"><template #body="{ data: row }">{{ payMoney(row.amount, row.currency) }}</template></Column>
                <template #empty><UiEmpty>{{ all.length ? 'No request matches this.' : 'Nobody has asked for anything yet.' }}</UiEmpty></template>
            </DataTable>
        </div>
    </template>
    <Teleport v-if="open" to="#pay-peek" defer>
        <UiPeek :key="open.key" :title="open.title" @close="openKey = null">
            <div class="peek-part first"><div class="record-head"><PersonAvatar :person="open.user" size="large" /><div><h2>{{ open.user.name }}</h2><p>{{ open.title }}, {{ payMoney(open.amount, open.currency) }}</p></div></div></div>
            <RequestDetails :item="{ kind: open.type, data: open }" :state="REQUEST_STATUS[open.status].label" />
        </UiPeek>
    </Teleport>
</template>

<style scoped>
.hint.notice.notice { margin-top: 0; }
.about { max-width: 22rem; }
.line { white-space: nowrap; }
.table-wrap :deep(.receipt) { width: 44px; padding-inline: 4px; }
</style>
