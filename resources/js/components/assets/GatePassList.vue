<script setup>
import { computed, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { useAssetRefresh } from '@/assets';
import GatePassForm from '@/components/assets/GatePassForm.vue';
import { passReason, passStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** What is out now, the latest first, and the gate passes that are done. */
const office = useOfficeStore();
const data = ref(null);
const failed = ref('');
const show = ref('out');
const words = ref('');
const page = ref(1);
const adding = ref(false);
const today = computed(() => isoDateInZone(office.workspace.timezone));
const pages = computed(() => Math.max(1, Math.ceil((data.value?.total || 0) / (data.value?.per_page || 1))));
const filters = computed(() => [{ value: 'out', label: 'Out now' }, { value: 'done', label: 'Done' }]);

useAssetRefresh(load);
let typing = null;
watch(words, () => {
    clearTimeout(typing);
    typing = setTimeout(() => turn(1), 250);
});
watch(show, () => {
    data.value = null;
    turn(1);
});
function turn(to) {
    page.value = to;
    load();
}

const panel = ref(null);
/** The buttons are below the list, and the next page is read from its top. */
async function leaf(to) {
    page.value = to;
    await load();
    panel.value?.scrollIntoView({ block: 'start' });
}

let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data: answer } = await api.get(`/workspaces/${office.slug}/gate-passes`, { params: { show: show.value, page: page.value, q: words.value.trim() || undefined } });
        if (mine !== asked) return true;
        data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !data.value) failed.value = errorText(error);

        return false;
    }
}
const things = (row) => row.assets.map((asset) => asset.name).slice(0, 3).join(', ') + (row.assets.length > 3 ? ` and ${row.assets.length - 3} more` : '');
const detail = (row) => [row.number, passReason(row.reason), row.destination, `left ${shortDay(row.issued_on)}`, `carried by ${row.carried_by}`].join(' · ');
const back = (row) => (row.status === 'out' && row.assets.length > 1 ? `${row.assets.filter((asset) => !asset.open).length} of ${row.assets.length} back` : '');
</script>

<template>
    <Teleport defer to="#asset-tools"><Button v-if="office.can('assets.passes')" label="New gate pass" icon="pi pi-plus" @click="adding = true" /></Teleport>
    <section ref="panel" class="panel asset-panel">
        <div class="asset-filters">
            <SelectButton v-model="show" :options="filters" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Which gate passes" />
            <InputText v-model="words" class="asset-search" type="search" placeholder="Number, place, person or asset" aria-label="Search gate passes" maxlength="120" />
        </div>
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!data" height="10rem" border-radius="14px" />
        <ul v-else-if="data.passes.length" class="asset-list">
            <li v-for="row in data.passes" :key="row.ref">
                <RouterLink :to="`/w/${office.slug}/assets/passes/${row.ref}`" class="asset-line">
                    <span class="stat-icon"><i class="pi pi-sign-out" aria-hidden="true" /></span>
                    <div class="setting-copy"><strong>{{ things(row) }}</strong><small>{{ detail(row) }}</small></div>
                    <span class="asset-state">
                        <Tag :value="passStatus(row, today).label" :severity="passStatus(row, today).severity" />
                        <small v-if="back(row)">{{ back(row) }}</small>
                    </span>
                </RouterLink>
            </li>
        </ul>
        <div v-else class="empty-mini"><i class="pi pi-sign-out" /><p>{{ words ? 'No gate passes match.' : show === 'out' ? 'Nothing is out at the moment.' : 'No gate passes are done yet.' }}</p></div>
        <div v-if="pages > 1" class="asset-pages">
            <Button icon="pi pi-chevron-left" text rounded aria-label="Previous page" :disabled="page <= 1" @click="leaf(page - 1)" />
            <span class="fine">Page {{ page }} of {{ pages }}</span>
            <Button icon="pi pi-chevron-right" text rounded aria-label="Next page" :disabled="page >= pages" @click="leaf(page + 1)" />
        </div>
    </section>
    <GatePassForm v-model:visible="adding" />
</template>
