<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import GatePassForm from '@/components/assets/GatePassForm.vue';
import PassPeek from '@/components/assets/PassPeek.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { passReason, passStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';
import { openBeside } from '@/page';

/** What is out now, the most overdue first, and the gate passes that are done, with the one that is open beside them. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const show = ref('out');
const adding = ref(false);
const today = computed(() => isoDateInZone(office.workspace.timezone));
const list = useRecords('smack-assets', { path: () => `/workspaces/${office.slug}/gate-passes`, params: () => ({ show: show.value }), key: 'passes' });
const filters = computed(() => [{ value: 'out', label: 'Out now', count: list.data?.counts.out }, { value: 'done', label: 'Done' }]);
const empty = computed(() => (list.words ? 'No gate passes match.' : show.value === 'out' ? 'Nothing is out at the moment.' : 'No gate passes are done yet.'));

const things = (row) => row.assets.map((asset) => asset.name).slice(0, 3).join(', ') + (row.assets.length > 3 ? ` and ${row.assets.length - 3} more` : '');
const back = (row) => (row.status === 'out' && row.assets.length > 1 ? `${row.assets.filter((asset) => !asset.open).length} of ${row.assets.length} back` : '');
const status = (row) => passStatus(row, today.value);

const opened = computed(() => route.query.pass || null);
const open = (ref) => openBeside(router, route, 'pass', ref);
</script>

<template>
    <UiSplit>
        <UiBar>
            <slot />
            <template #end><Button v-if="office.can('assets.passes')" label="New gate pass" icon="pi pi-plus" @click="adding = true" /></template>
        </UiBar>
        <UiBar>
            <UiSearch v-model="list.words" placeholder="Number, place, person or asset" />
            <UiSegment v-model="show" :options="filters" aria-label="Which gate passes" />
            <span v-if="list.data?.counts.late" class="count-note late">{{ list.data.counts.late === 1 ? '1 is late' : `${list.data.counts.late} are late` }}</span>
        </UiBar>
        <UiRecords v-slot="{ sortable }" :list="list" :opened="opened" icon="pi pi-sign-out" :empty="empty" :min-width="opened ? '700px' : '820px'" @open="(row) => open(row.ref)">
            <Column field="number" header="Number" :sortable="sortable" class="nowrap">
                <template #body="{ data }"><button type="button" class="who" :aria-label="`Open ${data.number}`" @click.stop="open(data.ref)"><strong>{{ data.number }}</strong></button></template>
            </Column>
            <Column header="Assets" style="min-width: 190px"><template #body="{ data }"><span class="two-lines"><span>{{ things(data) }}</span><small v-if="back(data)">{{ back(data) }}</small></span></template></Column>
            <Column field="reason" header="Reason" :sortable="sortable" class="nowrap"><template #body="{ data }">{{ passReason(data.reason) }}</template></Column>
            <Column field="destination" header="Going to" :sortable="sortable" style="min-width: 150px" />
            <Column v-if="!opened" field="carried_by" header="Carried by" :sortable="sortable" />
            <Column field="issued_on" header="Left" :sortable="sortable" class="nowrap"><template #body="{ data }">{{ shortDay(data.issued_on) }}</template></Column>
            <Column field="expected_on" header="Due" :sortable="sortable" class="nowrap"><template #body="{ data }"><span class="two-lines"><UiState :tone="toneOf(status(data).severity)">{{ status(data).label }}</UiState><small v-if="data.expected_on" class="under" :class="{ late: data.late }">{{ shortDay(data.expected_on) }}</small></span></template></Column>
        </UiRecords>

        <template v-if="opened" #peek><PassPeek :key="opened" :pass="opened" @close="open()" @changed="list.load()" /></template>
    </UiSplit>
    <GatePassForm v-model:visible="adding" />
</template>

<style scoped>
.late,
.two-lines > .late { color: var(--danger); }
</style>
