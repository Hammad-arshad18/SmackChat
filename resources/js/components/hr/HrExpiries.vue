<script setup>
import { computed, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { shortDay } from '@/lib/employees';
import { daysLeft } from '@/lib/hr';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';

/** What runs out: contracts, probations, IDs, passports, visas and documents, soonest first. */
const office = useOfficeStore();
const data = ref(null);
const failed = ref('');
const within = ref(90);
const words = ref('');
const periods = [{ value: 30, label: '30 days' }, { value: 60, label: '60 days' }, { value: 90, label: '90 days' }, { value: 365, label: 'A year' }];
const found = computed(() => {
    const wanted = words.value.trim().toLowerCase();

    return (data.value?.rows || []).filter((row) => !wanted || `${row.user.name} ${row.label}`.toLowerCase().includes(wanted));
});
const groups = computed(() => [
    { title: 'Expired', rows: found.value.filter((row) => row.days < 0) },
    { title: 'Coming up', rows: found.value.filter((row) => row.days >= 0) },
].filter((group) => group.rows.length));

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
    <section class="panel asset-panel">
        <div class="asset-filters">
            <SelectButton v-model="within" :options="periods" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="How far ahead" />
            <InputText v-model="words" class="asset-search" type="search" placeholder="Person or document" aria-label="Search expiries" maxlength="120" />
        </div>
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!data" height="12rem" border-radius="14px" />
        <div v-else-if="!groups.length" class="empty-mini"><i class="pi pi-check-circle" /><p>{{ words ? 'Nothing matches.' : 'Nothing expires in this time.' }}</p></div>
        <template v-for="group in groups" v-else :key="group.title">
            <h2 class="hr-group">{{ group.title }} <span>{{ group.rows.length }}</span></h2>
            <ul class="asset-list">
                <li v-for="row in group.rows" :key="row.key">
                    <PersonAvatar :person="row.user" />
                    <div class="setting-copy">
                        <strong><RouterLink :to="`/w/${office.slug}/members/${row.user.ref}`">{{ row.user.name }}</RouterLink></strong>
                        <small>{{ row.label }} · {{ shortDay(row.on) }}</small>
                    </div>
                    <Tag :value="daysLeft(row.days).label" :severity="daysLeft(row.days).severity" />
                </li>
            </ul>
        </template>
        <p v-if="data" class="fine">Reminders go out {{ data.remind_days.join(', ') }} days before, and on the day.<template v-if="!data.sees_documents"> Uploaded documents are not in this list, because you do not have access to them.</template></p>
    </section>
</template>
