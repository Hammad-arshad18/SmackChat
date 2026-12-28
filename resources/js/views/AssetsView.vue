<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssetMine from '@/components/assets/AssetMine.vue';
import AssetRegister from '@/components/assets/AssetRegister.vue';
import GatePassList from '@/components/assets/GatePassList.vue';
import { useOfficeStore } from '@/stores/office';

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
    <div class="page asset-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Assets</p>
                <h1 class="display-title">{{ tabs.length > 1 ? 'Assets' : 'Your items' }}</h1>
                <p class="lede">{{ tabs.length > 1 ? 'What the company owns, who uses it, and what is out.' : 'What the company gave you to use.' }}</p>
            </div>
            <div id="asset-tools" class="page-tools" />
        </header>
        <SelectButton v-if="tabs.length > 1" :model-value="current.value" :options="tabs" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Part of assets" @update:model-value="choose" />
        <component :is="current.view" :key="current.value" />
    </div>
</template>
