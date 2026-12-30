<script setup>
import { ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { labelOf, EMPLOYMENT_TYPES } from '@/lib/employees';
import { ACTIVE_STAGES, openingStatus } from '@/lib/recruitment';
import { useRecruitmentRefresh } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';

/** The positions the company wants to fill, with how many candidates are in each stage. */
const office = useOfficeStore();
const rows = ref(null);
const failed = ref('');
const show = ref('current');
const filters = [{ value: 'current', label: 'Current' }, { value: 'past', label: 'Closed and filled' }];

useRecruitmentRefresh(load);
watch(show, () => {
    rows.value = null;
    load();
});
let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/recruitment/openings`, { params: { show: show.value } });
        if (mine !== asked) return true;
        rows.value = data.openings;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !rows.value) failed.value = errorText(error);

        return false;
    }
}
const detail = (row) => [row.department, row.office?.name, labelOf(EMPLOYMENT_TYPES, row.employment_type), row.positions > 1 ? `${row.stages.hired} of ${row.positions} hired` : ''].filter(Boolean).join(' · ');
const stages = (row) => ACTIVE_STAGES.map((stage) => ({ ...stage, count: row.stages[stage.value] })).filter((stage) => stage.count);
</script>

<template>
    <section class="panel asset-panel">
        <div class="asset-filters">
            <SelectButton v-model="show" :options="filters" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Which openings" />
        </div>
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!rows" height="10rem" border-radius="14px" />
        <ul v-else-if="rows.length" class="asset-list">
            <li v-for="row in rows" :key="row.ref">
                <RouterLink :to="`/w/${office.slug}/recruitment/openings/${row.ref}`" class="asset-line">
                    <span class="stat-icon"><i class="pi pi-briefcase" aria-hidden="true" /></span>
                    <div class="setting-copy">
                        <strong>{{ row.title }}</strong>
                        <small v-if="detail(row)">{{ detail(row) }}</small>
                        <span v-if="stages(row).length" class="recruit-chips"><span v-for="stage in stages(row)" :key="stage.value">{{ stage.count }} {{ stage.label.toLowerCase() }}</span></span>
                        <small v-else>No candidates being considered</small>
                    </div>
                    <span class="asset-state"><Tag :value="openingStatus(row.status).label" :severity="openingStatus(row.status).severity" /></span>
                </RouterLink>
            </li>
        </ul>
        <div v-else class="empty-mini"><i class="pi pi-briefcase" /><p>{{ show === 'current' ? 'No open positions. Add one to start collecting candidates.' : 'Nothing was closed or filled yet.' }}</p></div>
    </section>
</template>
