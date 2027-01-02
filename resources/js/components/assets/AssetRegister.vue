<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssetForm from '@/components/assets/AssetForm.vue';
import AssetPeek from '@/components/assets/AssetPeek.vue';
import GatePassForm from '@/components/assets/GatePassForm.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { assetStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { openBeside } from '@/page';

/** Everything the company owns, as a table, with the asset that is open beside it. The tabs of the page are in the slot. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const show = ref('all');
const adding = ref(false);
const sending = ref(false);
const list = useRecords('smack-assets', {
    path: () => `/workspaces/${office.slug}/assets`,
    params: () => ({ show: show.value === 'all' ? undefined : show.value }),
    key: 'assets',
});

const filters = computed(() => {
    const counts = list.data?.counts || {};
    const count = (key) => counts[key] || 0;

    return [
        { value: 'all', label: 'All', count: count('stock') + count('in_use') + count('out') },
        { value: 'in_use', label: 'In use', count: count('in_use') },
        { value: 'stock', label: 'In stock', count: count('stock') },
        { value: 'out', label: 'Out', count: count('out') },
        // Only there while something needs doing.
        ...(count('problem') || show.value === 'problem' ? [{ value: 'problem', label: 'Problems', count: count('problem') }] : []),
        ...(count('to_return') || show.value === 'to_return' ? [{ value: 'to_return', label: 'To be returned', count: count('to_return') }] : []),
        { value: 'retired', label: 'Retired', count: count('retired') },
    ];
});
/** What needs doing is one press away, not only inside the filter. */
const urgent = computed(() => filters.value.filter((part) => ['problem', 'to_return'].includes(part.value)));
const offices = computed(() => new Set((list.rows || []).map((row) => row.office).filter(Boolean)).size > 1);
const empty = computed(() => (list.words || show.value !== 'all' ? 'No assets match.' : office.can('assets.manage') ? 'Add what the company owns, and say who uses it.' : 'Nothing here yet.'));
const where = (row) => (row.out ? `${row.out.destination}${row.out.expected_on ? `, back by ${shortDay(row.out.expected_on)}` : ''}` : '');

/** Which one is open is in the address, so that going back and a refresh return to it. */
const opened = computed(() => route.query.asset || null);
const open = (ref) => openBeside(router, route, 'asset', ref);
</script>

<template>
    <UiSplit>
        <UiBar>
            <slot />
            <template #end>
                <Button v-if="office.can('assets.passes')" label="Gate pass" icon="pi pi-sign-out" severity="secondary" @click="sending = true" />
                <Button v-if="office.can('assets.manage')" label="Add asset" icon="pi pi-plus" @click="adding = true" />
            </template>
        </UiBar>
        <UiBar>
            <UiSearch v-model="list.words" placeholder="Name, tag, serial number or person" />
            <UiPick v-model="show" label="Show" :options="filters" none="all" />
            <template v-if="show === 'all'"><Button v-for="part in urgent" :key="part.value" :label="`${part.label}: ${part.count}`" link @click="show = part.value" /></template>
            <span v-if="list.rows" class="count-note">{{ list.total === 1 ? '1 asset' : `${list.total} assets` }}</span>
        </UiBar>
        <UiRecords v-slot="{ sortable }" :list="list" :opened="opened" icon="pi pi-box" :empty="empty" :min-width="opened ? '760px' : '860px'" @open="(row) => open(row.ref)">
            <Column field="tag" header="Tag" :sortable="sortable" class="nowrap" />
            <Column field="name" header="Name" :sortable="sortable" class="wide-cell">
                <template #body="{ data }"><button type="button" class="who" :aria-label="`Open ${data.name}`" @click.stop="open(data.ref)"><span class="two-lines"><strong>{{ data.name }}</strong><small v-if="data.serial">{{ data.serial }}</small></span></button></template>
            </Column>
            <Column field="category" header="Type" :sortable="sortable" />
            <Column field="holder.name" header="Who has it" :sortable="sortable">
                <template #body="{ data }"><span v-if="data.holder" class="who"><PersonAvatar :person="data.holder" /><span class="two-lines"><span>{{ data.holder.name }}</span><small v-if="!data.holder.here" class="wrong">Left the company</small></span></span></template>
            </Column>
            <Column v-if="offices" field="office" header="Office" :sortable="sortable" />
            <Column field="status" header="State" :sortable="sortable">
                <template #body="{ data }">
                    <span class="two-lines">
                        <UiState :tone="toneOf(assetStatus(data).severity)">{{ assetStatus(data).label }}</UiState>
                        <small v-if="data.out" class="under">{{ where(data) }}</small>
                        <small v-if="data.problem && data.status !== 'retired'" class="under wrong">{{ data.problem }}</small>
                    </span>
                </template>
            </Column>
            <Column v-if="!opened" field="held_since" header="Since" :sortable="sortable" class="num nowrap" header-class="num"><template #body="{ data }">{{ data.holder ? shortDay(data.held_since) : '' }}</template></Column>
        </UiRecords>

        <template v-if="opened" #peek><AssetPeek :key="opened" :asset="opened" @close="open()" @changed="list.load()" /></template>
    </UiSplit>
    <AssetForm v-model:visible="adding" @saved="(asset, more) => { list.load(); if (!more) open(asset.ref); }" />
    <GatePassForm v-model:visible="sending" />
</template>
