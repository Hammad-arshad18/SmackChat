<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PayMine from '@/components/payroll/PayMine.vue';
import PayPeople from '@/components/payroll/PayPeople.vue';
import PayReports from '@/components/payroll/PayReports.vue';
import PayRequests from '@/components/payroll/PayRequests.vue';
import PayRuns from '@/components/payroll/PayRuns.vue';
import { useOfficeStore } from '@/stores/office';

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
    <div class="page payroll-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Payroll</p>
                <h1 class="display-title">{{ tabs.length > 1 ? 'Payroll' : 'Your pay' }}</h1>
                <p class="lede">{{ tabs.length > 1 ? 'Salaries, payslips, and everything on the way to payday.' : 'Payslips, expenses, and money ahead of payday.' }}</p>
            </div>
            <div v-if="office.can('payroll.setup')" class="page-tools">
                <Button label="Rules and pay items" icon="pi pi-sliders-h" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/settings#payroll`)" />
            </div>
        </header>
        <SelectButton v-if="tabs.length > 1" :model-value="current.value" :options="tabs" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Part of payroll" @update:model-value="choose" />
        <component :is="current.view" :key="current.value" />
    </div>
</template>
