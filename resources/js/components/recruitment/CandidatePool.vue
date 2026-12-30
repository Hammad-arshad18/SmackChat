<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { SOURCES, sourceLabel, stageOf } from '@/lib/recruitment';
import { useRecruitmentRefresh } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';

/** Everyone the company considered or considers, whichever opening it was for. */
const office = useOfficeStore();
const data = ref(null);
const failed = ref('');
const words = ref('');
const source = ref(null);
const page = ref(1);
const pages = computed(() => Math.max(1, Math.ceil((data.value?.total || 0) / (data.value?.per_page || 1))));

useRecruitmentRefresh(load);
let typing = null;
watch(words, () => {
    clearTimeout(typing);
    typing = setTimeout(() => turn(1), 250);
});
watch(source, () => {
    if (data.value) data.value = { ...data.value, candidates: null };
    turn(1);
});
function turn(to) {
    page.value = to;

    return load();
}
const panel = ref(null);
async function leaf(to) {
    await turn(to);
    await nextTick();
    panel.value?.scrollIntoView({ block: 'start' });
}
let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data: answer } = await api.get(`/workspaces/${office.slug}/recruitment/candidates`, { params: { q: words.value.trim() || undefined, source: source.value || undefined, page: page.value } });
        if (mine !== asked) return true;
        data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !data.value?.candidates) failed.value = errorText(error);

        return false;
    }
}
const detail = (row) => [row.headline, row.location, sourceLabel(row.source)].filter(Boolean).join(' · ');
</script>

<template>
    <section ref="panel" class="panel asset-panel">
        <div class="asset-filters">
            <Select v-model="source" :options="SOURCES" option-label="label" option-value="value" show-clear placeholder="Any source" aria-label="Where candidates came from" class="recruit-source" />
            <InputText v-model="words" class="asset-search" type="search" placeholder="Name, email, title or place" aria-label="Search candidates" maxlength="120" />
        </div>
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!data?.candidates" height="10rem" border-radius="14px" />
        <ul v-else-if="data.candidates.length" class="asset-list">
            <li v-for="row in data.candidates" :key="row.ref">
                <RouterLink :to="`/w/${office.slug}/recruitment/candidates/${row.ref}`" class="asset-line">
                    <PersonAvatar :name="row.name" />
                    <div class="setting-copy">
                        <strong>{{ row.name }}</strong>
                        <small v-if="detail(row)">{{ detail(row) }}</small>
                        <small v-if="!row.has_cv" class="asset-problem">No CV yet</small>
                    </div>
                    <span class="asset-state recruit-applied">
                        <span v-for="application in row.applications" :key="application.ref"><Tag :value="stageOf(application.stage).label" :severity="stageOf(application.stage).severity" /><small>{{ application.opening.title }}</small></span>
                        <small v-if="!row.applications.length">In the pool</small>
                    </span>
                </RouterLink>
            </li>
        </ul>
        <div v-else class="empty-mini"><i class="pi pi-users" /><p>{{ words || source ? 'No candidates match.' : 'Nobody is in the pool yet. Add a candidate, or drop a batch of CVs.' }}</p></div>
        <div v-if="pages > 1" class="asset-pages">
            <Button icon="pi pi-chevron-left" text rounded aria-label="Previous page" :disabled="page <= 1" @click="leaf(page - 1)" />
            <span class="fine">Page {{ page }} of {{ pages }}</span>
            <Button icon="pi pi-chevron-right" text rounded aria-label="Next page" :disabled="page >= pages" @click="leaf(page + 1)" />
        </div>
    </section>
</template>
