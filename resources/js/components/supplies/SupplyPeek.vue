<script setup>
/** A supplies request beside the list: what was asked for, how far it is, and what the viewer may do about it. */
import api from '@/api';
import SupplyActions from '@/components/supplies/SupplyActions.vue';
import SupplyFacts from '@/components/supplies/SupplyFacts.vue';
import SupplyItems from '@/components/supplies/SupplyItems.vue';
import SupplyProgress from '@/components/supplies/SupplyProgress.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { supplyStatus } from '@/lib/supplies';
import { toneOf, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({ supply: { type: String, required: true } });
const emit = defineEmits(['close', 'changed']);
const office = useOfficeStore();
const { record, failed, load } = useRecord('smack-supplies', () => props.supply, async (wanted) => (await api.get(`/workspaces/${office.slug}/supplies/${wanted}`)).data.request);
function take(supply) {
    if (supply) record.value = supply;
    else load();
    emit('changed');
}
</script>

<template>
    <UiPeek :title="record?.number || 'Supplies request'" :to="`/w/${office.slug}/supplies/${supply}`" @close="emit('close')">
        <p v-if="failed" class="peek-part first">{{ failed }}</p>
        <div v-else-if="!record" class="peek-waiting" aria-busy="true"><Skeleton height="40px" /><Skeleton height="32px" /><Skeleton height="160px" /></div>
        <template v-else>
            <div class="peek-part first">
                <div class="record-head"><div><h2>{{ record.number }}</h2><UiState :tone="toneOf(supplyStatus(record.status).severity)">{{ supplyStatus(record.status).label }}</UiState></div></div>
                <SupplyActions :supply="record" beside @changed="take" />
            </div>
            <section class="peek-part"><h3>Request</h3><SupplyFacts :supply="record" /></section>
            <section class="peek-part items"><h3 class="sr-only">{{ record.items.length === 1 ? '1 item' : `${record.items.length} items` }}</h3><SupplyItems :items="record.items" /></section>
            <section class="peek-part"><h3>Approval</h3><SupplyProgress :supply="record" /></section>
        </template>
    </UiPeek>
</template>

<style scoped>
.items { padding: 0; }
.items :deep(:is(th, td):first-child) { padding-left: 20px; }
.items :deep(:is(th, td):last-child) { padding-right: 20px; }
</style>
