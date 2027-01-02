<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '@/api';
import AssetActions from '@/components/assets/AssetActions.vue';
import AssetFacts from '@/components/assets/AssetFacts.vue';
import AssetFiles from '@/components/assets/AssetFiles.vue';
import AssetHistory from '@/components/assets/AssetHistory.vue';
import AssetNow from '@/components/assets/AssetNow.vue';
import AssetPasses from '@/components/assets/AssetPasses.vue';
import AssetProblems from '@/components/assets/AssetProblems.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import { assetStatus, problemsOf } from '@/lib/assets';
import { usePageName } from '@/page';
import { toneOf, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';

/** One asset: who has it, what it is, its problems and gate passes, and everything that happened to it. AssetPeek.vue shows the same beside the list. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const actions = ref(null);
const { record: asset, failed, load } = useRecord('smack-assets', () => route.params.asset, async (wanted) => (await api.get(`/workspaces/${office.slug}/assets/${wanted}`)).data.asset);
const problems = computed(() => problemsOf(asset.value?.events || []));
usePageName(() => (asset.value ? { title: asset.value.name, parent: 'Assets', to: `/w/${office.slug}/assets` } : null));
function take(next) {
    if (next) asset.value = next;
    else load();
}
</script>

<template>
    <div class="page">
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button as="router-link" :to="`/w/${office.slug}/assets`" label="All assets" size="small" severity="secondary" /></template></UiNotice>
        <Skeleton v-else-if="!asset" height="16rem" />
        <template v-else>
            <UiBar>
                <UiState :tone="toneOf(assetStatus(asset).severity)">{{ assetStatus(asset).label }}</UiState>
                <span v-if="asset.holder" class="who holder"><PersonAvatar :person="asset.holder" /><span>{{ asset.holder.name }}</span></span>
                <template #end><AssetActions ref="actions" :asset="asset" @changed="take" @deleted="router.replace(`/w/${office.slug}/assets`)" /></template>
            </UiBar>
            <AssetNow :asset="asset" @solve="actions.begin('solve')" />
            <div class="record-columns">
                <div>
                    <UiPanel title="Details"><AssetFacts :asset="asset" /></UiPanel>
                    <!-- Only once there is something in them. The first problem and the first gate pass start at the top. -->
                    <UiPanel v-if="problems.length" title="Problems">
                        <template v-if="actions?.offer('report')" #actions><Button label="Report a problem" size="small" severity="secondary" @click="actions.offer('report').run()" /></template>
                        <AssetProblems :problems="problems" />
                    </UiPanel>
                    <UiPanel v-if="asset.passes.length" title="Gate passes">
                        <template v-if="actions?.offer('pass')" #actions><Button label="New gate pass" size="small" severity="secondary" @click="actions.offer('pass').run()" /></template>
                        <AssetPasses :passes="asset.passes" />
                    </UiPanel>
                    <UiPanel :title="office.can('assets.prices') ? 'Photos and papers' : 'Photos'"><AssetFiles :asset="asset" @changed="take" /></UiPanel>
                </div>
                <UiPanel title="History"><AssetHistory :events="asset.events" /></UiPanel>
            </div>
        </template>
    </div>
</template>

<style scoped>
.holder {
    margin-left: 8px;
    font-weight: 500;
}
</style>
