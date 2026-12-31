<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import api from '@/api';
import SupplyActions from '@/components/supplies/SupplyActions.vue';
import SupplyFacts from '@/components/supplies/SupplyFacts.vue';
import SupplyItems from '@/components/supplies/SupplyItems.vue';
import SupplyProgress from '@/components/supplies/SupplyProgress.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiSteps from '@/components/ui/UiSteps.vue';
import { usePageName } from '@/page';
import { useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';

/** One supplies request: the decision and its signature, the money, handing it over, and printing the form. SupplyPeek.vue shows the same beside the list. */
const route = useRoute();
const office = useOfficeStore();
const { record: supply, failed, load } = useRecord('smack-supplies', () => route.params.supply, async (wanted) => (await api.get(`/workspaces/${office.slug}/supplies/${wanted}`)).data.request);
const list = computed(() => ({ path: `/w/${office.slug}/supplies`, query: supply.value && !supply.value.mine ? { tab: 'all' } : {} }));
usePageName(() => (supply.value ? { title: supply.value.number, parent: 'Supplies', to: list.value } : null));
const way = computed(() => {
    const { status, money, issued, cashier, decision } = supply.value;
    if (status === 'rejected') return { steps: ['Asked', 'Declined'], at: 1, stopped: true };
    if (status === 'cancelled') return { steps: ['Asked', ...(decision ? ['Approved'] : []), 'Cancelled'], at: decision ? 2 : 1, stopped: true };
    const steps = ['Asked', 'Approved', cashier ? 'Money and issue' : 'Issued', 'Received'];
    if (status === 'received') return { steps, at: 3, finished: true };

    return { steps, at: status === 'pending' ? 0 : money || issued ? 2 : 1 };
});
function take(next) {
    if (next) supply.value = next;
    else load();
}
</script>

<template>
    <div class="page">
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button as="router-link" :to="list" label="All requests" size="small" severity="secondary" /></template></UiNotice>
        <Skeleton v-else-if="!supply" height="16rem" />
        <template v-else>
            <UiBar>
                <UiSteps v-bind="way" />
                <template #end><SupplyActions :supply="supply" @changed="take" /></template>
            </UiBar>
            <div class="record-columns">
                <div>
                    <UiPanel flush :title="supply.items.length === 1 ? '1 item' : `${supply.items.length} items`"><SupplyItems :items="supply.items" /></UiPanel>
                    <UiPanel title="Request"><SupplyFacts :supply="supply" /></UiPanel>
                </div>
                <UiPanel title="Approval"><SupplyProgress :supply="supply" /></UiPanel>
            </div>
        </template>
    </div>
</template>

<style scoped>
.record-columns :deep(.plain-table :is(th, td):first-child) { padding-left: 16px; }
.record-columns :deep(.plain-table :is(th, td):last-child) { padding-right: 16px; }
</style>
