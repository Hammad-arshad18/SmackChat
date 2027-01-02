<script setup>
import UiBar from '@/components/ui/UiBar.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiState from '@/components/ui/UiState.vue';
import { daysBetween } from '@/lib/ahead';
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import DepartureForm from '@/components/hr/DepartureForm.vue';
import HrWait from '@/components/hr/HrWait.vue';
import { labelOf, shortDay } from '@/lib/employees';
import { REASONS } from '@/lib/hr';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** Who is leaving, for the people who look after it, and everyone who left. */
const office = useOfficeStore();
const router = useRouter();
const data = ref(null);
const failed = ref('');
const words = ref('');
const starting = ref(false);
const chosen = ref(null);
const today = computed(() => isoDateInZone(office.workspace.timezone));
const manages = computed(() => Boolean(data.value?.can.manage));
/** Until someone chooses: who is leaving, or who left when nobody is. */
const show = computed({
    get: () => (manages.value ? chosen.value || (data.value.open.length || !data.value.former.length ? 'open' : 'former') : 'former'),
    set: (value) => { chosen.value = value; },
});
const tabs = computed(() => [{ value: 'open', label: 'Leaving now', count: data.value.open.length }, { value: 'former', label: 'Former employees', count: data.value.former.length }]);
const matching = (rows) => {
    const wanted = words.value.trim().toLowerCase();

    return rows.filter((row) => !wanted || [row.user.name, row.department, row.employee_number, labelOf(REASONS, row.reason)].filter(Boolean).join(' ').toLowerCase().includes(wanted));
};
const leaving = computed(() => matching(data.value.open));
const former = computed(() => matching(data.value.former));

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
/** How long until the last day, which is what everything here has to be done by. */
function daysTo(row) {
    const days = daysBetween(today.value, row.last_day);
    if (days < 0) return 'Has passed';

    return days === 0 ? 'Today' : days === 1 ? 'Tomorrow' : `In ${days} days`;
}
const stateOf = (row) => {
    if (!row.is_member) return { tone: 'off', says: 'Has left' };

    return row.last_day < today.value ? { tone: 'danger', says: 'Still has access' } : { tone: 'in', says: 'Working' };
};
const pageOf = (departure) => `/w/${office.slug}/hr/leaving/${departure}`;
const fileOf = (row) => `/w/${office.slug}/members/${row.user.ref}`;
</script>

<template>
    <HrWait v-if="!data" :failed="failed" @again="load" />
    <template v-else>
        <Teleport v-if="manages" to="#hr-do" defer><Button label="Someone leaves" icon="pi pi-plus" @click="starting = true" /></Teleport>
        <UiBar>
            <UiSegment v-if="manages" v-model="show" :options="tabs" aria-label="Who to show" />
            <UiSearch v-model="words" placeholder="Name, department or number" />
        </UiBar>

        <div v-if="show === 'open'" class="table-wrap">
            <DataTable :value="leaving" data-key="ref" paginator :rows="50" :always-show-paginator="false" sort-field="last_day" :sort-order="1" class="opens" :table-style="{ minWidth: '680px' }" @row-click="({ data: row }) => router.push(pageOf(row.ref))">
                <Column field="user.name" header="Name" sortable>
                    <template #body="{ data: row }">
                        <RouterLink :to="pageOf(row.ref)" class="who link" @click.stop><PersonAvatar :person="row.user" /><span class="two-lines"><strong>{{ row.user.name }}</strong><small>{{ row.user.title }}</small></span></RouterLink>
                    </template>
                </Column>
                <Column field="reason" header="Reason" class="roomy" header-class="roomy"><template #body="{ data: row }">{{ labelOf(REASONS, row.reason) }}</template></Column>
                <Column field="last_day" header="Last working day" sortable><template #body="{ data: row }"><span class="two-lines"><span>{{ shortDay(row.last_day) }}</span><small>{{ daysTo(row) }}</small></span></template></Column>
                <Column field="tasks_done" header="Checklist" class="roomy" header-class="roomy"><template #body="{ data: row }">{{ row.tasks_done }} of {{ row.tasks }} done</template></Column>
                <Column header="State"><template #body="{ data: row }"><UiState :tone="stateOf(row).tone">{{ stateOf(row).says }}</UiState></template></Column>
                <template #empty>{{ words ? 'Nobody matches.' : 'Nobody is leaving.' }}</template>
            </DataTable>
        </div>
        <div v-else class="table-wrap">
            <DataTable :value="former" data-key="user.id" paginator :rows="50" :always-show-paginator="false" removable-sort class="opens" :table-style="{ minWidth: '680px' }" @row-click="({ data: row }) => router.push(fileOf(row))">
                <Column field="user.name" header="Name" sortable>
                    <template #body="{ data: row }">
                        <RouterLink :to="fileOf(row)" class="who link" :aria-label="`Open the file of ${row.user.name}`" @click.stop><PersonAvatar :person="row.user" /><span class="two-lines"><strong>{{ row.user.name }}</strong><small>{{ row.user.title }}</small></span></RouterLink>
                    </template>
                </Column>
                <Column field="department" header="Department" sortable class="roomy" header-class="roomy" />
                <Column field="employee_number" header="Number" sortable class="roomy" header-class="roomy" />
                <Column field="reason" header="Reason" class="roomy" header-class="roomy"><template #body="{ data: row }">{{ labelOf(REASONS, row.reason) }}</template></Column>
                <Column field="left_on" header="Left" sortable><template #body="{ data: row }"><span class="on">{{ row.left_on ? shortDay(row.left_on) : 'Not recorded' }}</span></template></Column>
                <Column header="" class="num" header-class="num"><template #body="{ data: row }"><Button v-if="row.departure" label="Checklist" size="small" severity="secondary" :aria-label="`Open the checklist of ${row.user.name}`" @click.stop="router.push(pageOf(row.departure))" /></template></Column>
                <template #empty>{{ words ? 'Nobody matches.' : 'Nobody has left yet. People you remove from the workspace are listed here, with their file.' }}</template>
            </DataTable>
        </div>
        <DepartureForm v-model:visible="starting" :former="data.former" @saved="(row) => router.push(pageOf(row.ref))" />
    </template>
</template>

<style scoped>
.link { text-decoration: none; }
.on { white-space: nowrap; }
</style>
