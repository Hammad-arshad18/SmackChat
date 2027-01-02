<script setup>
import UiBar from '@/components/ui/UiBar.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiState from '@/components/ui/UiState.vue';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import HrWait from '@/components/hr/HrWait.vue';
import { shortDay } from '@/lib/employees';
import { daysLeft } from '@/lib/hr';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';

/** What runs out: contracts, probations, IDs, passports, visas and documents, soonest first. A row leads to the person. */
const TONES = { danger: 'danger', warn: 'warn', secondary: 'off' };
const office = useOfficeStore();
const router = useRouter();
const data = ref(null);
const failed = ref('');
const within = ref(90);
const words = ref('');
const periods = [{ value: 30, label: '30 days' }, { value: 60, label: '60 days' }, { value: 90, label: '90 days' }, { value: 365, label: 'A year' }];
const found = computed(() => {
    const wanted = words.value.trim().toLowerCase();

    return (data.value?.rows || []).filter((row) => !wanted || `${row.user.name} ${row.label}`.toLowerCase().includes(wanted));
});
const summary = computed(() => {
    const expired = found.value.filter((row) => row.days < 0).length;

    return `${expired ? `${expired} expired, ` : ''}${found.value.length - expired} coming up`;
});
const fileOf = (row) => `/w/${office.slug}/members/${row.user.ref}`;

useRefresh('smack-hr', load);
watch(within, () => {
    data.value = null;
    load();
});
async function load() {
    const wanted = within.value;
    try {
        const answer = (await api.get(`/workspaces/${office.slug}/hr/expiries`, { params: { within: wanted } })).data;
        if (wanted === within.value) data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (wanted === within.value && !data.value) failed.value = errorText(error);

        return false;
    }
}
</script>

<template>
    <UiBar>
        <UiSearch v-model="words" placeholder="Person or document" />
        <UiPick v-model="within" label="Within" :options="periods" :none="90" />
        <span v-if="data" class="count-note">{{ summary }}</span>
    </UiBar>
    <HrWait v-if="!data" :failed="failed" @again="load" />
    <div v-else class="table-wrap">
        <DataTable
            :value="found"
            data-key="key"
            paginator
            :rows="50"
            :always-show-paginator="false"
            sort-field="days"
            :sort-order="1"
            class="opens"
            :table-style="{ minWidth: '560px' }"
            @row-click="({ data: row }) => router.push(fileOf(row))"
        >
            <Column field="user.name" header="Name" sortable>
                <template #body="{ data: row }">
                    <RouterLink :to="fileOf(row)" class="who link" @click.stop>
                        <PersonAvatar :person="row.user" />
                        <span class="two-lines"><strong>{{ row.user.name }}</strong><small>{{ row.user.title }}</small></span>
                    </RouterLink>
                </template>
            </Column>
            <Column field="label" header="What" sortable />
            <Column field="on" header="Date" sortable class="roomy" header-class="roomy"><template #body="{ data: row }">{{ shortDay(row.on) }}</template></Column>
            <Column field="days" header="Time left" sortable><template #body="{ data: row }"><UiState :tone="TONES[daysLeft(row.days).severity]">{{ daysLeft(row.days).label }}</UiState></template></Column>
            <template #empty>{{ words ? 'Nothing matches.' : 'Nothing expires in this time.' }}</template>
        </DataTable>
    </div>
    <p v-if="data" class="fine note">Reminders go out {{ data.remind_days.join(', ') }} days before, and on the day.<template v-if="!data.sees_documents"> Uploaded documents are not in this list, because you do not have access to them.</template></p>
</template>

<style scoped>
.link { text-decoration: none; }
@media (max-width: 700px) {
    .who { min-width: 134px; }
}

.note { padding: 12px var(--edge) 0; }
</style>
