<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import SupplyForm from '@/components/supplies/SupplyForm.vue';
import SupplyPeek from '@/components/supplies/SupplyPeek.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { shortDay } from '@/lib/employees';
import { itemsLine, supplyStatus } from '@/lib/supplies';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { openBeside } from '@/page';

/** Office supplies: their own requests, and the record of everyone's for those who see them, with the one that is open beside them. Deciding is on the Approvals page. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const adding = ref(false);
const show = ref('');
const tabs = [{ value: 'mine', label: 'My requests' }, { value: 'all', label: 'All requests' }];
const filters = [{ value: '', label: 'All' }, { value: 'open', label: 'Open' }, { value: 'done', label: 'Done' }];
const seesAll = computed(() => Boolean(office.workspace.supplies?.sees_all));
const tab = computed(() => (seesAll.value && route.query.tab === 'all' ? 'all' : 'mine'));
const list = useRecords('smack-supplies', {
    path: () => `/workspaces/${office.slug}/supplies`,
    params: () => ({ of: tab.value, show: show.value || undefined }),
    key: 'requests',
});
const empty = computed(() => (list.words || show.value ? 'No requests match.' : tab.value === 'all' ? 'Nobody has asked for supplies yet.' : 'You have not asked for anything yet.'));
/** What is issued still has to be confirmed by whoever asked for it. */
const state = (row) => (tab.value === 'mine' && row.status === 'issued' ? { label: 'Confirm that you have it', severity: 'warn' } : supplyStatus(row.status));

const opened = computed(() => route.query.request || null);
const open = (ref) => openBeside(router, route, 'request', ref);
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment v-if="seesAll" :model-value="tab" :options="tabs" aria-label="Whose requests" @update:model-value="(value) => router.push({ query: { tab: value } })" />
            <UiSegment v-else v-model="show" :options="filters" aria-label="Which requests" />
            <template #end><Button label="New request" icon="pi pi-plus" @click="adding = true" /></template>
        </UiBar>
        <UiBar>
            <UiSearch v-model="list.words" :placeholder="tab === 'all' ? 'Number, person, item or code' : 'Number or item'" />
            <UiSegment v-if="seesAll" v-model="show" :options="filters" aria-label="Which requests" />
            <span v-if="list.rows" class="count-note">{{ list.total === 1 ? '1 request' : `${list.total} requests` }}</span>
        </UiBar>
        <div v-if="list.data?.to_decide" class="hint"><ApprovalsHint :count="list.data.to_decide" /></div>
        <UiRecords v-slot="{ sortable }" :list="list" :opened="opened" icon="pi pi-shopping-bag" :empty="empty" :min-width="tab === 'all' ? '760px' : '620px'" @open="(row) => open(row.ref)">
            <Column field="number" header="Number" :sortable="sortable" class="nowrap">
                <template #body="{ data }"><button type="button" class="who" :aria-label="`Open ${data.number}`" @click.stop="open(data.ref)"><strong>{{ data.number }}</strong></button></template>
            </Column>
            <Column header="Items" style="min-width: 200px"><template #body="{ data }"><span class="items-line">{{ itemsLine(data.items) }}</span></template></Column>
            <Column v-if="tab === 'all'" field="requested_by" header="Requested by" :sortable="sortable" />
            <Column field="department" header="Department" :sortable="sortable" />
            <Column field="requested_on" header="Date" :sortable="sortable" class="nowrap"><template #body="{ data }">{{ shortDay(data.requested_on) }}</template></Column>
            <Column field="status" header="State" :sortable="sortable" class="nowrap"><template #body="{ data }"><UiState :tone="toneOf(state(data).severity)">{{ state(data).label }}</UiState></template></Column>
        </UiRecords>

        <template v-if="opened" #peek><SupplyPeek :key="opened" :supply="opened" @close="open()" @changed="list.load()" /></template>
    </UiSplit>
    <SupplyForm v-model:visible="adding" />
</template>

<style scoped>
.hint { padding: 0 var(--edge) 14px; }

/* Two lines of items at most: all of them are in the request. */
.items-line {
    display: -webkit-box;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
}
</style>
