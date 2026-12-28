<script setup>
import { ref } from 'vue';
import api, { errorText } from '@/api';
import { useAssetRefresh } from '@/assets';
import ReportProblem from '@/components/assets/ReportProblem.vue';
import { assetStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';

/** What this person has from the company. */
const office = useOfficeStore();
const assets = ref(null);
const failed = ref('');
const reporting = ref(null);

useAssetRefresh(load);

async function load() {
    try {
        assets.value = (await api.get(`/workspaces/${office.slug}/assets/mine`)).data.assets;
        failed.value = '';

        return true;
    } catch (error) {
        if (!assets.value) failed.value = errorText(error);

        return false;
    }
}
const detail = (row) => [row.tag, row.category, row.serial, row.held_since ? `yours since ${shortDay(row.held_since)}` : '', row.out?.expected_on ? `back by ${shortDay(row.out.expected_on)}` : ''].filter(Boolean).join(' · ');
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></section>
    <Skeleton v-else-if="!assets" height="12rem" border-radius="22px" />
    <section v-else class="panel">
        <ul v-if="assets.length" class="asset-list">
            <li v-for="row in assets" :key="row.ref">
                <span class="stat-icon"><i class="pi pi-box" aria-hidden="true" /></span>
                <div class="setting-copy">
                    <strong>{{ row.name }}</strong>
                    <small>{{ detail(row) }}</small>
                    <small v-if="row.problem" class="asset-problem">Reported: {{ row.problem }}</small>
                </div>
                <Tag :value="assetStatus(row).label" :severity="assetStatus(row).severity" />
                <Button v-if="row.status === 'in_use'" :label="row.problem ? 'Report again' : 'Report a problem'" :aria-label="`Report a problem with ${row.name}`" size="small" severity="secondary" outlined @click="reporting = row" />
            </li>
        </ul>
        <div v-else class="empty-mini"><i class="pi pi-box" /><p>You have nothing from the company at the moment.</p></div>
        <ReportProblem v-model:asset="reporting" @reported="load" />
    </section>
</template>
