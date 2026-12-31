<script setup>
import HrExpiries from '@/components/hr/HrExpiries.vue';
import HrGratuity from '@/components/hr/HrGratuity.vue';
import HrLeaving from '@/components/hr/HrLeaving.vue';
import HrLetters from '@/components/hr/HrLetters.vue';
import HrOverview from '@/components/hr/HrOverview.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import { usePageName } from '@/page';
import { useOfficeStore } from '@/stores/office';
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';

/**
 * HR management. Which tabs there are depends on what the company turned on and on what the person may see.
 * A tab puts its button in `#hr-do`, beside the tabs, and the record it has open in `#hr-peek`, beside its list.
 */
const VIEWS = { overview: HrOverview, expiries: HrExpiries, letters: HrLetters, leaving: HrLeaving, gratuity: HrGratuity };
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const tabs = computed(() => office.hrTabs);
const current = computed(() => tabs.value.find((tab) => tab.value === route.query.tab) || tabs.value[0]);
const onlyLetters = computed(() => tabs.value.length === 1 && current.value.value === 'letters');
usePageName(() => (onlyLetters.value ? { title: 'My letters' } : null));
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment v-if="tabs.length > 1" :model-value="current.value" :options="tabs" aria-label="Part of HR" @update:model-value="(value) => router.push({ query: { tab: value } })" />
            <template #end>
                <Button v-if="office.can('hr.setup')" label="Set up" severity="secondary" @click="router.push(`/w/${office.slug}/settings#hr`)" />
                <span id="hr-do" class="outlet" />
            </template>
        </UiBar>
        <component :is="VIEWS[current.value]" v-if="current" :key="current.value" />
        <template #peek><div id="hr-peek" class="outlet" /></template>
    </UiSplit>
</template>

<style scoped>
.outlet { display: contents; }

/* A phone shows the columns someone looks for first. The others are in the record that a row opens. */
@media (max-width: 700px) {
    .split :deep(.roomy) { display: none; }
    .split :deep(.p-datatable-table) { min-width: 0 !important; }
}
</style>
