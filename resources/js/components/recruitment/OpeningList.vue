<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import UiBar from '@/components/ui/UiBar.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiState from '@/components/ui/UiState.vue';
import { EMPLOYMENT_TYPES, labelOf, shortDay } from '@/lib/employees';
import { ACTIVE_STAGES, openingStatus } from '@/lib/recruitment';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';

/** The positions the company wants to fill, with how many candidates are in each stage. A row leads to the page of the opening. The tabs and the buttons of the page are in the slots. */
const office = useOfficeStore();
const router = useRouter();
const show = ref('current');
const filters = [{ value: 'current', label: 'Current' }, { value: 'past', label: 'Closed and filled' }];
const list = useRecords('smack-recruitment', { path: () => `/workspaces/${office.slug}/recruitment/openings`, params: () => ({ show: show.value }), key: 'openings' });
const to = (row) => `/w/${office.slug}/recruitment/openings/${row.ref}`;
const detail = (row) => [labelOf(EMPLOYMENT_TYPES, row.employment_type), row.office?.name].filter(Boolean).join(', ');
const empty = computed(() => (show.value === 'current' ? 'No open positions. Add one to start collecting candidates.' : 'Nothing was closed or filled yet.'));
</script>

<template>
    <div class="page flush">
        <UiBar><slot /><template #end><slot name="end" /></template></UiBar>
        <UiBar>
            <UiSegment v-model="show" :options="filters" aria-label="Which openings" />
            <span v-if="list.rows" class="count-note">{{ list.rows.length === 1 ? '1 opening' : `${list.rows.length} openings` }}</span>
        </UiBar>
        <UiRecords v-slot="{ sortable }" :list="list" icon="pi pi-briefcase" :empty="empty" min-width="980px" @open="(row) => router.push(to(row))">
            <Column field="title" header="Job title" :sortable="sortable">
                <template #body="{ data }"><RouterLink :to="to(data)" class="who opening"><span class="two-lines"><strong>{{ data.title }}</strong><small v-if="detail(data)">{{ detail(data) }}</small></span></RouterLink></template>
            </Column>
            <Column field="department" header="Department" :sortable="sortable" />
            <Column v-for="stage in ACTIVE_STAGES" :key="stage.value" :field="`stages.${stage.value}`" :header="stage.label" :sortable="sortable" class="num" header-class="num">
                <template #body="{ data }"><span :class="{ none: !data.stages[stage.value] }">{{ data.stages[stage.value] }}</span></template>
            </Column>
            <Column field="stages.hired" header="Hired" :sortable="sortable" class="num nowrap" header-class="num"><template #body="{ data }">{{ data.stages.hired }} of {{ data.positions }}</template></Column>
            <Column field="opened_on" header="Open since" :sortable="sortable" class="nowrap"><template #body="{ data }">{{ shortDay(data.opened_on) }}</template></Column>
            <Column field="status" header="State" :sortable="sortable" class="nowrap"><template #body="{ data }"><UiState :tone="toneOf(openingStatus(data.status).severity)">{{ openingStatus(data.status).label }}</UiState></template></Column>
        </UiRecords>
    </div>
</template>

<style scoped>
.opening { text-decoration: none; }
.none { color: var(--muted); }
</style>
