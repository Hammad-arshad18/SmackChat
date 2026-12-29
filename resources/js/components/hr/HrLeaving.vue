<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import DepartureForm from '@/components/hr/DepartureForm.vue';
import { labelOf, shortDay } from '@/lib/employees';
import { REASONS } from '@/lib/hr';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** Who is leaving, and everyone who left. */
const office = useOfficeStore();
const router = useRouter();
const data = ref(null);
const failed = ref('');
const words = ref('');
const starting = ref(false);
const SHOWN = 30;
const all = ref(false);
const today = computed(() => isoDateInZone(office.workspace.timezone));
const found = computed(() => {
    const wanted = words.value.trim().toLowerCase();

    return (data.value?.former || []).filter((row) => !wanted || [row.user.name, row.department, row.employee_number].filter(Boolean).join(' ').toLowerCase().includes(wanted));
});
const shown = computed(() => (all.value ? found.value : found.value.slice(0, SHOWN)));

useRefresh('smack-hr', load);
async function load() {
    try {
        data.value = (await api.get(`/workspaces/${office.slug}/hr/departures`)).data;
        failed.value = '';

        return true;
    } catch (error) {
        if (!data.value) failed.value = errorText(error);

        return false;
    }
}
const pageOf = (departure) => `/w/${office.slug}/hr/leaving/${departure}`;
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></section>
    <Skeleton v-else-if="!data" height="14rem" border-radius="22px" />
    <template v-else>
        <section v-if="data.can.manage" class="panel asset-panel">
            <header class="card-head"><h2>Leaving now</h2><Button label="Someone leaves" icon="pi pi-plus" size="small" @click="starting = true" /></header>
            <ul v-if="data.open.length" class="asset-list">
                <li v-for="row in data.open" :key="row.ref" class="hr-row">
                    <PersonAvatar :person="row.user" />
                    <div class="setting-copy">
                        <strong><RouterLink :to="pageOf(row.ref)">{{ row.user.name }}</RouterLink></strong>
                        <small>{{ labelOf(REASONS, row.reason) }} · last day {{ shortDay(row.last_day) }} · {{ row.tasks_done }} of {{ row.tasks }} done</small>
                    </div>
                    <Tag v-if="row.is_member && row.last_day < today" value="Still has access" severity="danger" />
                    <Tag v-else-if="!row.is_member" value="Has left" severity="secondary" />
                    <span class="approval-actions"><Button label="Open" size="small" severity="secondary" outlined :aria-label="`Open the checklist of ${row.user.name}`" @click="router.push(pageOf(row.ref))" /></span>
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-sign-out" /><p>Nobody is leaving.</p></div>
        </section>
        <section class="panel asset-panel">
            <div class="asset-filters">
                <h2 class="hr-group">Former employees <span>{{ data.former.length }}</span></h2>
                <InputText v-if="data.former.length" v-model="words" class="asset-search" type="search" placeholder="Name, department or number" aria-label="Search former employees" maxlength="120" />
            </div>
            <ul v-if="shown.length" class="asset-list">
                <li v-for="row in shown" :key="row.user.id" class="hr-row">
                    <PersonAvatar :person="row.user" />
                    <div class="setting-copy">
                        <strong><RouterLink :to="`/w/${office.slug}/members/${row.user.ref}`">{{ row.user.name }}</RouterLink></strong>
                        <small>{{ [row.department, row.employee_number, row.left_on ? `left ${shortDay(row.left_on)}` : 'date not recorded'].filter(Boolean).join(' · ') }}</small>
                    </div>
                    <Tag v-if="row.reason" :value="labelOf(REASONS, row.reason)" severity="secondary" />
                    <span class="approval-actions">
                        <Button v-if="row.departure" label="Checklist" size="small" severity="secondary" text :aria-label="`Open the checklist of ${row.user.name}`" @click="router.push(pageOf(row.departure))" />
                        <Button label="File" size="small" severity="secondary" outlined :aria-label="`Open the file of ${row.user.name}`" @click="router.push(`/w/${office.slug}/members/${row.user.ref}`)" />
                    </span>
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-users" /><p>{{ words ? 'Nobody matches.' : 'Nobody has left yet. People you remove from the workspace are listed here, with their file.' }}</p></div>
            <Button v-if="found.length > shown.length" :label="`Show all ${found.length}`" size="small" severity="secondary" text class="hr-more" @click="all = true" />
        </section>
        <DepartureForm v-model:visible="starting" :former="data.former" @saved="(row) => router.push(pageOf(row.ref))" />
    </template>
</template>
