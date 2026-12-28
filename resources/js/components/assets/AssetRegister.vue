<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import { useAssetRefresh } from '@/assets';
import AssetForm from '@/components/assets/AssetForm.vue';
import GatePassForm from '@/components/assets/GatePassForm.vue';
import { assetStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';

/** Everything the company owns. */
const office = useOfficeStore();
const router = useRouter();
const data = ref(null);
const failed = ref('');
const show = ref('all');
const words = ref('');
const page = ref(1);
const adding = ref(false);
const sending = ref(false);

const filters = computed(() => {
    const counts = data.value?.counts || {};
    const all = (counts.stock || 0) + (counts.in_use || 0) + (counts.out || 0);

    return [
        { value: 'all', label: 'All', count: all },
        { value: 'in_use', label: 'In use', count: counts.in_use },
        { value: 'stock', label: 'In stock', count: counts.stock },
        { value: 'out', label: 'Out', count: counts.out },
        // Only there while something needs doing.
        ...(counts.problem || show.value === 'problem' ? [{ value: 'problem', label: 'Problems', count: counts.problem }] : []),
        ...(counts.to_return || show.value === 'to_return' ? [{ value: 'to_return', label: 'To be returned', count: counts.to_return }] : []),
        { value: 'retired', label: 'Retired', count: counts.retired },
    ];
});
const pages = computed(() => Math.max(1, Math.ceil((data.value?.total || 0) / (data.value?.per_page || 1))));

useAssetRefresh(load);
let typing = null;
watch(words, () => {
    clearTimeout(typing);
    typing = setTimeout(() => turn(1), 250);
});
watch(show, () => turn(1));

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
        const { data: answer } = await api.get(`/workspaces/${office.slug}/assets`, { params: { page: page.value, q: words.value.trim() || undefined, show: show.value === 'all' ? undefined : show.value } });
        // Something else was typed or chosen meanwhile.
        if (mine !== asked) return true;
        data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !data.value) failed.value = errorText(error);

        return false;
    }
}

const detail = (row) => [row.tag, row.category, row.serial, row.office].filter(Boolean).join(' · ');
const where = (row) => (row.out ? `${row.out.destination}${row.out.expected_on ? `, back by ${shortDay(row.out.expected_on)}` : ''}` : '');
const open = (ref) => router.push(`/w/${office.slug}/assets/${ref}`);
</script>

<template>
    <Teleport defer to="#asset-tools">
        <Button v-if="office.can('assets.passes')" label="Gate pass" icon="pi pi-sign-out" severity="secondary" outlined @click="sending = true" />
        <Button v-if="office.can('assets.manage')" label="Add asset" icon="pi pi-plus" @click="adding = true" />
    </Teleport>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></section>
    <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />
    <section v-else ref="panel" class="panel asset-panel">
        <div class="asset-filters">
            <SelectButton v-model="show" :options="filters" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Which assets">
                <template #option="{ option }">{{ option.label }}<span class="asset-count">{{ option.count || 0 }}</span></template>
            </SelectButton>
            <InputText v-model="words" class="asset-search" type="search" placeholder="Name, tag, serial number or person" aria-label="Search assets" maxlength="120" />
        </div>
        <ul v-if="data.assets.length" class="asset-list">
            <li v-for="row in data.assets" :key="row.ref">
                <RouterLink :to="`/w/${office.slug}/assets/${row.ref}`" class="asset-line">
                    <span class="stat-icon"><i class="pi pi-box" aria-hidden="true" /></span>
                    <div class="setting-copy">
                        <strong>{{ row.name }}</strong>
                        <small>{{ detail(row) }}</small>
                        <small v-if="row.problem && row.status !== 'retired'" class="asset-problem">{{ row.problem }}</small>
                    </div>
                    <span v-if="row.holder" class="asset-holder">
                        <PersonAvatar :person="row.holder" />
                        <span>{{ row.holder.name }}<small v-if="!row.holder.here">Left the company</small></span>
                    </span>
                    <span class="asset-state">
                        <Tag :value="assetStatus(row).label" :severity="assetStatus(row).severity" />
                        <small v-if="row.out">{{ where(row) }}</small>
                    </span>
                </RouterLink>
            </li>
        </ul>
        <div v-else class="empty-mini">
            <i class="pi pi-box" />
            <p>{{ words || show !== 'all' ? 'No assets match.' : office.can('assets.manage') ? 'Nothing here yet. Add what the company owns, and say who uses it.' : 'Nothing here yet.' }}</p>
        </div>
        <div v-if="pages > 1" class="asset-pages">
            <Button icon="pi pi-chevron-left" text rounded aria-label="Previous page" :disabled="page <= 1" @click="leaf(page - 1)" />
            <span class="fine">Page {{ page }} of {{ pages }}</span>
            <Button icon="pi pi-chevron-right" text rounded aria-label="Next page" :disabled="page >= pages" @click="leaf(page + 1)" />
        </div>
    </section>
    <AssetForm v-model:visible="adding" @saved="(asset, more) => (more ? load() : open(asset.ref))" />
    <GatePassForm v-model:visible="sending" />
</template>
