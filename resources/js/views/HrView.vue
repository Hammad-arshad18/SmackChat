<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import HrExpiries from '@/components/hr/HrExpiries.vue';
import HrGratuity from '@/components/hr/HrGratuity.vue';
import HrLeaving from '@/components/hr/HrLeaving.vue';
import HrLetters from '@/components/hr/HrLetters.vue';
import HrOverview from '@/components/hr/HrOverview.vue';
import { useOfficeStore } from '@/stores/office';

/** HR management. Which tabs there are depends on what the company turned on and on what the person may see. */
const VIEWS = { overview: HrOverview, expiries: HrExpiries, letters: HrLetters, leaving: HrLeaving, gratuity: HrGratuity };
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const tabs = computed(() => office.hrTabs);
const current = computed(() => tabs.value.find((tab) => tab.value === route.query.tab) || tabs.value[0]);
const onlyLetters = computed(() => tabs.value.length === 1 && current.value.value === 'letters');
</script>

<template>
    <div class="page asset-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">HR</p>
                <h1 class="display-title">{{ onlyLetters ? 'Your letters' : 'HR management' }}</h1>
                <p class="lede">{{ onlyLetters ? 'Ask HR for a certificate or another letter, and open it here when it is ready.' : 'People, papers and letters, from the first day to the last.' }}</p>
            </div>
            <div v-if="office.can('hr.setup')" class="page-tools">
                <Button label="Set up" icon="pi pi-sliders-h" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/settings#hr`)" />
            </div>
        </header>
        <SelectButton v-if="tabs.length > 1" :model-value="current.value" :options="tabs" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Part of HR" @update:model-value="(value) => router.push({ query: { tab: value } })" />
        <component :is="VIEWS[current.value]" v-if="current" :key="current.value" />
    </div>
</template>
