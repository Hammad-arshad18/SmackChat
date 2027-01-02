<script setup>
import { ref } from 'vue';
import ReportProblem from '@/components/assets/ReportProblem.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiState from '@/components/ui/UiState.vue';
import { assetStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';

/** What this person has from the company. They can only say what is wrong with it, so a row opens nothing. */
const office = useOfficeStore();
const reporting = ref(null);
const list = useRecords('smack-assets', { path: () => `/workspaces/${office.slug}/assets/mine`, key: 'assets' });
</script>

<template>
    <div class="page flush">
        <UiBar v-if="$slots.default"><slot /></UiBar>
        <UiRecords v-slot="{ sortable }" :list="list" plain icon="pi pi-box" empty="You have nothing from the company at the moment." min-width="680px">
            <Column field="tag" header="Tag" :sortable="sortable" class="nowrap" />
            <Column field="name" header="Name" :sortable="sortable">
                <template #body="{ data }"><span class="two-lines"><strong>{{ data.name }}</strong><small v-if="data.serial">{{ data.serial }}</small></span></template>
            </Column>
            <Column field="category" header="Type" :sortable="sortable" class="wide-only" header-class="wide-only" />
            <Column field="held_since" header="Yours since" :sortable="sortable" class="wide-only" header-class="wide-only"><template #body="{ data }">{{ shortDay(data.held_since) }}</template></Column>
            <Column field="status" header="State" :sortable="sortable">
                <template #body="{ data }">
                    <span class="two-lines">
                        <UiState :tone="toneOf(assetStatus(data).severity)">{{ assetStatus(data).label }}</UiState>
                        <small v-if="data.problem" class="under wrong">Reported: {{ data.problem }}</small>
                        <small v-if="data.out?.expected_on" class="under">Back by {{ shortDay(data.out.expected_on) }}</small>
                    </span>
                </template>
            </Column>
            <Column header-class="num" class="num">
                <template #header><span class="sr-only">Actions</span></template>
                <template #body="{ data }"><Button v-if="data.status === 'in_use'" :label="data.problem ? 'Report again' : 'Report a problem'" :aria-label="`Report a problem with ${data.name}`" size="small" severity="secondary" @click="reporting = data" /></template>
            </Column>
        </UiRecords>
        <ReportProblem v-model:asset="reporting" @reported="list.load()" />
    </div>
</template>
