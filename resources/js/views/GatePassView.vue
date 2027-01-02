<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import api from '@/api';
import PassActions from '@/components/assets/PassActions.vue';
import PassFacts from '@/components/assets/PassFacts.vue';
import PassItems from '@/components/assets/PassItems.vue';
import PassNotes from '@/components/assets/PassNotes.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import UiSteps from '@/components/ui/UiSteps.vue';
import { passStatus } from '@/lib/assets';
import { usePageName } from '@/page';
import { toneOf, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** One gate pass: printing it, following up on it, and receiving what comes back. PassPeek.vue shows the same beside the list. */
const route = useRoute();
const office = useOfficeStore();
const { record: pass, failed, load } = useRecord('smack-assets', () => route.params.pass, async (wanted) => (await api.get(`/workspaces/${office.slug}/gate-passes/${wanted}`)).data.pass);
const list = computed(() => ({ path: `/w/${office.slug}/assets`, query: { tab: 'passes' } }));
usePageName(() => (pass.value ? { title: pass.value.number, parent: 'Gate passes', to: list.value } : null));
const status = computed(() => passStatus(pass.value, isoDateInZone(office.workspace.timezone)));
const way = computed(() => {
    const { status: state, comes_back: back, reason } = pass.value;
    if (state === 'cancelled') return { steps: ['Made', 'Cancelled'], at: 1, stopped: true };
    if (!back) return { steps: ['Made', 'Out, not coming back'], at: 1, finished: true };

    return { steps: ['Made', 'Out', reason === 'transfer' ? 'Arrived' : 'Back'], at: state === 'closed' ? 2 : 1, finished: state === 'closed' };
});
function take(next) {
    if (next) pass.value = next;
    else load();
}
</script>

<template>
    <div class="page">
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button as="router-link" :to="list" label="All gate passes" size="small" severity="secondary" /></template></UiNotice>
        <Skeleton v-else-if="!pass" height="16rem" />
        <template v-else>
            <UiBar>
                <UiSteps v-bind="way" />
                <UiState v-if="pass.status === 'out'" :tone="toneOf(status.severity)" class="due">{{ status.label }}</UiState>
                <template #end><PassActions :pass="pass" @changed="take" /></template>
            </UiBar>
            <div class="record-columns">
                <div>
                    <UiPanel flush :title="pass.items.length === 1 ? 'Asset' : `${pass.items.length} assets`"><PassItems :pass="pass" /></UiPanel>
                    <UiPanel title="Details"><PassFacts :pass="pass" /></UiPanel>
                </div>
                <UiPanel title="Follow-up"><PassNotes :pass="pass" @changed="take" /></UiPanel>
            </div>
        </template>
    </div>
</template>

<style scoped>
.due {
    margin-left: 12px;
    padding-left: 20px;
    border-left: 1px solid var(--line);
}
</style>
