<script setup>
import { computed, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import FeedbackDialog from '@/components/recruitment/FeedbackDialog.vue';
import InterviewCard from '@/components/recruitment/InterviewCard.vue';
import { useRecruitmentRefresh } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';

/** The interviews someone takes part in, and for recruiters everyone's. Changing one is on the candidate's page. */
const office = useOfficeStore();
const rows = ref(null);
const failed = ref('');
const sees = computed(() => Boolean(office.workspace.recruitment?.sees));
const of = ref('mine');
const show = ref('coming');
const whose = [{ value: 'mine', label: 'Mine' }, { value: 'all', label: 'Everyone\'s' }];
const filters = [{ value: 'coming', label: 'Open' }, { value: 'past', label: 'Done and cancelled' }];
const giving = ref(null);

useRecruitmentRefresh(load);
watch([of, show], () => {
    rows.value = null;
    load();
});
let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/recruitment/interviews`, { params: { of: sees.value ? of.value : 'mine', show: show.value } });
        if (mine !== asked) return true;
        rows.value = data.interviews;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !rows.value) failed.value = errorText(error);

        return false;
    }
}
</script>

<template>
    <section class="panel asset-panel">
        <div class="asset-filters">
            <SelectButton v-model="show" :options="filters" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Which interviews" />
            <SelectButton v-if="sees" v-model="of" :options="whose" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Whose interviews" />
        </div>
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!rows" height="10rem" border-radius="14px" />
        <div v-else-if="rows.length" class="recruit-interviews">
            <InterviewCard v-for="row in rows" :key="row.ref" :interview="row" candidate @feedback="giving = row" />
        </div>
        <div v-else class="empty-mini"><i class="pi pi-calendar" /><p>{{ show === 'coming' ? (of === 'all' && sees ? 'No interviews are planned.' : 'You have no interviews to take part in.') : 'Nothing here yet.' }}</p></div>
        <FeedbackDialog v-model:interview="giving" @saved="load" />
    </section>
</template>
