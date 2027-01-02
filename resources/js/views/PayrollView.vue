<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PayMine from '@/components/payroll/PayMine.vue';
import PayPeople from '@/components/payroll/PayPeople.vue';
import PayReports from '@/components/payroll/PayReports.vue';
import PayRequests from '@/components/payroll/PayRequests.vue';
import PayRuns from '@/components/payroll/PayRuns.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import { useOfficeStore } from '@/stores/office';

/**
 * Payroll, a tab for each part of it. A part puts its own buttons at the end of the bar (`#pay-do`) and
 * what is open beside its list (`#pay-peek`).
 */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();

/* What someone may see decides the tabs. Everyone has their own pay. */
const tabs = computed(() => [
    ...(office.can('payroll.view') ? [{ value: 'runs', label: 'Payrolls', view: PayRuns }, { value: 'people', label: 'People', view: PayPeople }] : []),
    ...(office.can('payroll.view') || office.can('payroll.requests') ? [{ value: 'requests', label: 'Requests', view: PayRequests }] : []),
    ...(office.can('payroll.view') ? [{ value: 'reports', label: 'Reports', view: PayReports }] : []),
    { value: 'mine', label: 'My pay', view: PayMine },
]);
const current = computed(() => tabs.value.find((tab) => tab.value === route.query.tab) || tabs.value[0]);
const choose = (value) => router.push({ query: { tab: value } });
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment v-if="tabs.length > 1" :model-value="current.value" :options="tabs" aria-label="Part of payroll" @update:model-value="choose" />
            <template #end>
                <Button v-if="office.can('payroll.setup')" label="Set up" severity="secondary" aria-label="Rules and pay items" @click="router.push(`/w/${office.slug}/settings#payroll`)" />
                <span id="pay-do" class="outlet" />
            </template>
        </UiBar>
        <component :is="current.view" :key="current.value" />
        <template #peek><div id="pay-peek" class="outlet" /></template>
    </UiSplit>
</template>

<style scoped>
.outlet { display: contents; }
</style>
