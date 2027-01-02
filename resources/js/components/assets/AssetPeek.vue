<script setup>
/** An asset beside the register: where it is, what can be done with it, what it is, its files and its history. */
import { computed, ref } from 'vue';
import api from '@/api';
import AssetActions from '@/components/assets/AssetActions.vue';
import AssetFacts from '@/components/assets/AssetFacts.vue';
import AssetFiles from '@/components/assets/AssetFiles.vue';
import AssetHistory from '@/components/assets/AssetHistory.vue';
import AssetNow from '@/components/assets/AssetNow.vue';
import AssetPasses from '@/components/assets/AssetPasses.vue';
import AssetProblems from '@/components/assets/AssetProblems.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { assetStatus, problemsOf } from '@/lib/assets';
import { toneOf, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({ asset: { type: String, required: true } });
/** `changed` is for the list: it shows the same asset. */
const emit = defineEmits(['close', 'changed']);
const office = useOfficeStore();
const actions = ref(null);
const { record, failed, load } = useRecord('smack-assets', () => props.asset, async (wanted) => (await api.get(`/workspaces/${office.slug}/assets/${wanted}`)).data.asset);
const problems = computed(() => problemsOf(record.value?.events || []));
function take(asset) {
    if (asset) record.value = asset;
    else load();
    emit('changed');
}
</script>

<template>
    <UiPeek :title="record?.name || 'Asset'" :to="`/w/${office.slug}/assets/${asset}`" @close="emit('close')">
        <p v-if="failed" class="peek-part first">{{ failed }}</p>
        <div v-else-if="!record" class="peek-waiting" aria-busy="true"><Skeleton height="40px" /><Skeleton height="32px" /><Skeleton height="160px" /></div>
        <template v-else>
            <div class="peek-part first">
                <div class="record-head"><div><h2>{{ record.name }}</h2><UiState :tone="toneOf(assetStatus(record).severity)">{{ assetStatus(record).label }}</UiState></div></div>
                <AssetActions ref="actions" :asset="record" beside @changed="take" @deleted="emit('close'); emit('changed')" />
                <div class="now"><AssetNow :asset="record" @solve="actions.begin('solve')" /></div>
            </div>
            <section class="peek-part"><h3>Details</h3><AssetFacts :asset="record" /></section>
            <section v-if="problems.length" class="peek-part"><h3>Problems</h3><AssetProblems :problems="problems" /></section>
            <section v-if="record.passes.length" class="peek-part"><h3>Gate passes</h3><AssetPasses :passes="record.passes" /></section>
            <section class="peek-part"><h3>{{ office.can('assets.prices') ? 'Photos and papers' : 'Photos' }}</h3><AssetFiles :asset="record" @changed="take" /></section>
            <section class="peek-part"><h3>History</h3><AssetHistory :events="record.events" /></section>
        </template>
    </UiPeek>
</template>

<style scoped>
.now {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
    margin-top: 14px;
}

.now:empty { display: none; }
</style>
