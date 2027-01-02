<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import CandidatePeek from '@/components/recruitment/CandidatePeek.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiRecords from '@/components/ui/UiRecords.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { shortDay } from '@/lib/employees';
import { SOURCES, sourceLabel, stageOf } from '@/lib/recruitment';
import { toneOf, useRecords } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { openBeside } from '@/page';

/** Everyone the company considered or considers, whichever opening it was for, with the one that is open beside them. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const source = ref(null);
const sources = [{ value: null, label: 'Any source' }, ...SOURCES];
const list = useRecords('smack-recruitment', { path: () => `/workspaces/${office.slug}/recruitment/candidates`, params: () => ({ source: source.value || undefined }), key: 'candidates' });
const empty = computed(() => (list.words || source.value ? 'No candidates match.' : 'Nobody is in the pool yet. Add a candidate, or drop a batch of CVs.'));

const opened = computed(() => route.query.candidate || null);
const open = (ref) => openBeside(router, route, 'candidate', ref);
</script>

<template>
    <UiSplit>
        <UiBar><slot /><template #end><slot name="end" /></template></UiBar>
        <UiBar>
            <UiSearch v-model="list.words" placeholder="Name, email, title or place" />
            <UiPick v-model="source" label="Source" :options="sources" />
            <span v-if="list.rows" class="count-note">{{ list.total === 1 ? '1 candidate' : `${list.total} candidates` }}</span>
        </UiBar>
        <UiRecords v-slot="{ sortable }" :list="list" :opened="opened" icon="pi pi-users" :empty="empty" :min-width="opened ? '560px' : '760px'" @open="(row) => open(row.ref)">
            <Column field="name" header="Name" :sortable="sortable" class="wide-cell">
                <template #body="{ data }"><button type="button" class="who" :aria-label="`Open ${data.name}`" @click.stop="open(data.ref)"><PersonAvatar :name="data.name" /><span class="two-lines"><strong>{{ data.name }}</strong><small v-if="data.headline">{{ data.headline }}</small></span></button></template>
            </Column>
            <Column header="Considered for">
                <template #body="{ data }">
                    <span v-for="application in data.applications" :key="application.ref" class="considered"><UiState :tone="toneOf(stageOf(application.stage).severity)">{{ stageOf(application.stage).label }}</UiState><small>{{ application.opening.title }}</small></span>
                    <span v-if="!data.applications.length" class="muted">In the pool</span>
                </template>
            </Column>
            <Column v-if="!opened" field="location" header="Lives in" :sortable="sortable" />
            <Column v-if="!opened" field="source" header="Source" :sortable="sortable"><template #body="{ data }">{{ sourceLabel(data.source) }}</template></Column>
            <Column field="has_cv" header="CV" :sortable="sortable" class="nowrap"><template #body="{ data }"><UiState v-if="!data.has_cv" tone="warn">No CV yet</UiState><template v-else>Yes</template></template></Column>
            <Column v-if="!opened" field="added_at" header="Added" :sortable="sortable" class="num nowrap" header-class="num"><template #body="{ data }">{{ shortDay(data.added_at?.slice(0, 10)) }}</template></Column>
        </UiRecords>

        <template v-if="opened" #peek><CandidatePeek :key="opened" :candidate="opened" @close="open()" @changed="list.load()" /></template>
    </UiSplit>
</template>

<style scoped>
.considered {
    display: flex;
    align-items: baseline;
    gap: 8px;
}

.considered small {
    overflow: hidden;
    max-width: 200px;
    color: var(--muted);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.considered .state { flex: none; }
</style>
