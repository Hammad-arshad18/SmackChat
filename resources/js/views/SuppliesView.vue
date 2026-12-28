<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import SupplyForm from '@/components/supplies/SupplyForm.vue';
import SupplyList from '@/components/supplies/SupplyList.vue';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';

/** Office supplies: their own requests, and the record of everyone's for those who see them. Deciding is on the Approvals page. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const data = ref(null);
const failed = ref('');
const words = ref('');
const page = ref(1);
const adding = ref(false);
const tabs = [{ value: 'mine', label: 'My requests' }, { value: 'all', label: 'All requests' }];
const filters = [{ value: '', label: 'All' }, { value: 'open', label: 'Open' }, { value: 'done', label: 'Done' }];
const seesAll = computed(() => Boolean(office.workspace.supplies?.sees_all));
const tab = computed(() => (seesAll.value && route.query.tab === 'all' ? 'all' : 'mine'));
const show = ref('');
const pages = computed(() => Math.max(1, Math.ceil((data.value?.total || 0) / (data.value?.per_page || 1))));

useRefresh('smack-supplies', load);
let typing = null;
watch(words, () => {
    clearTimeout(typing);
    typing = setTimeout(() => turn(1), 250);
});
watch([show, tab], () => {
    // Not the other list's rows under this one's name.
    if (data.value) data.value = { ...data.value, requests: null };
    turn(1);
});
function turn(to) {
    page.value = to;

    return load();
}

const panel = ref(null);
/** The buttons are below the list, and the next page is read from its top. */
async function leaf(to) {
    await turn(to);
    await nextTick();
    panel.value?.scrollIntoView({ block: 'start' });
}

let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data: answer } = await api.get(`/workspaces/${office.slug}/supplies`, { params: { of: tab.value, show: show.value || undefined, q: words.value.trim() || undefined, page: page.value } });
        // Another tab or word was chosen meanwhile.
        if (mine !== asked) return true;
        data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !data.value?.requests) failed.value = errorText(error);

        return false;
    }
}
</script>

<template>
    <div class="page asset-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Supplies</p>
                <h1 class="display-title">Office supplies</h1>
                <p class="lede">Ask for what the office needs, and follow it until you have it.</p>
            </div>
            <div class="page-tools"><Button label="New request" icon="pi pi-plus" @click="adding = true" /></div>
        </header>
        <ApprovalsHint :count="data?.to_decide || 0" />
        <SelectButton v-if="seesAll" :model-value="tab" :options="tabs" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Whose requests" @update:model-value="(value) => router.push({ query: { tab: value } })" />
        <section ref="panel" class="panel asset-panel">
            <div class="asset-filters">
                <SelectButton v-model="show" :options="filters" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Which requests" />
                <InputText v-model="words" class="asset-search" type="search" :placeholder="tab === 'all' ? 'Number, person, item or code' : 'Number or item'" aria-label="Search supplies requests" maxlength="120" />
            </div>
            <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
            <Skeleton v-else-if="!data?.requests" height="10rem" border-radius="14px" />
            <SupplyList v-else-if="data.requests.length" :rows="data.requests" :mine="tab === 'mine'" />
            <div v-else class="empty-mini"><i class="pi pi-shopping-bag" /><p>{{ words || show ? 'No requests match.' : tab === 'all' ? 'Nobody has asked for supplies yet.' : 'You have not asked for anything yet.' }}</p></div>
            <div v-if="pages > 1" class="asset-pages">
                <Button icon="pi pi-chevron-left" text rounded aria-label="Previous page" :disabled="page <= 1" @click="leaf(page - 1)" />
                <span class="fine">Page {{ page }} of {{ pages }}</span>
                <Button icon="pi pi-chevron-right" text rounded aria-label="Next page" :disabled="page >= pages" @click="leaf(page + 1)" />
            </div>
        </section>
        <SupplyForm v-model:visible="adding" />
    </div>
</template>
