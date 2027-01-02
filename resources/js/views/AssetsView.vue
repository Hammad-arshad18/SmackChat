<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssetMine from '@/components/assets/AssetMine.vue';
import AssetRegister from '@/components/assets/AssetRegister.vue';
import GatePassList from '@/components/assets/GatePassList.vue';
import { useOfficeStore } from '@/stores/office';

/** What the company owns, the gate passes, and what this person has. Each tab is a list of its own, with the tabs in its bar. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();

/* Everyone has their own. The rest is for people who see assets. */
const tabs = computed(() => [
    ...(office.can('assets.view') ? [{ value: 'all', label: 'Assets', view: AssetRegister }, { value: 'passes', label: 'Gate passes', view: GatePassList }] : []),
    { value: 'mine', label: 'My items', view: AssetMine },
]);
const current = computed(() => tabs.value.find((tab) => tab.value === route.query.tab) || tabs.value[0]);
const choose = (value) => router.push({ query: { tab: value } });
</script>

<template>
    <component :is="current.view" :key="current.value">
        <template v-if="tabs.length > 1" #default><UiSegment :model-value="current.value" :options="tabs" aria-label="Part of assets" @update:model-value="choose" /></template>
    </component>
</template>
