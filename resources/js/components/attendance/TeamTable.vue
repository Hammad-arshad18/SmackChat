<script setup>
/** Everyone's month as a table, and what it comes to under it. A press opens the month of that person. */
import { computed } from 'vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiState from '@/components/ui/UiState.vue';
import { shareOf } from '@/lib/figures';
import { minutesLabel } from '@/time';

const props = defineProps({
    // { id, name, person, title, days, worked, overtime, breaks, leave, average, open }
    people: { type: Array, required: true },
    // Of all of them: { worked, overtime, breaks, leave }
    totals: { type: Object, default: () => ({}) },
    loading: { type: Boolean, default: false },
});
defineEmits(['pick']);
/** One person is their own total. */
const sums = computed(() => (props.people.length > 1 ? props.totals : null));
const longest = computed(() => Math.max(...props.people.map((person) => person.worked), 1));
</script>

<template>
    <div class="table-wrap team">
        <DataTable :value="people" data-key="id" :loading="loading" sort-field="worked" :sort-order="-1" class="opens" @row-click="$emit('pick', $event.data.id)">
            <Column field="name" header="Name" sortable :footer="sums ? 'Total' : undefined">
                <template #body="{ data }">
                    <button type="button" class="who" :aria-label="`Month of ${data.name}`" @click.stop="$emit('pick', data.id)">
                        <PersonAvatar :person="data.person" :name="data.name" /><span class="two-lines"><strong>{{ data.name }}</strong><small>{{ data.title }}</small></span>
                    </button>
                </template>
            </Column>
            <Column header="Now" class="now" header-class="now"><template #body="{ data }"><UiState v-if="data.open" tone="in">On the clock</UiState></template></Column>
            <Column field="days" header="Days" sortable class="num" header-class="num" />
            <Column header="" class="share"><template #body="{ data }"><span class="track" aria-hidden="true"><i :style="{ width: `${shareOf(data.worked - data.overtime, longest) * 100}%` }" /><i class="over" :style="{ width: `${shareOf(data.overtime, longest) * 100}%` }" /></span></template></Column>
            <Column field="worked" header="Worked" sortable class="num" header-class="num" footer-class="num" :footer="sums ? minutesLabel(sums.worked) : undefined"><template #body="{ data }"><strong>{{ minutesLabel(data.worked) }}</strong></template></Column>
            <Column field="overtime" header="Overtime" sortable class="num" header-class="num" footer-class="num" :footer="sums ? minutesLabel(sums.overtime) : undefined"><template #body="{ data }"><span :class="{ muted: !data.overtime }">{{ data.overtime ? minutesLabel(data.overtime) : '0' }}</span></template></Column>
            <Column field="breaks" header="Breaks" sortable class="num" header-class="num" footer-class="num" :footer="sums ? minutesLabel(sums.breaks) : undefined"><template #body="{ data }">{{ minutesLabel(data.breaks) }}</template></Column>
            <Column field="leave" header="Leave days" sortable class="num" header-class="num" footer-class="num" :footer="sums ? String(sums.leave || 0) : undefined"><template #body="{ data }"><span :class="{ muted: !data.leave }">{{ data.leave }}</span></template></Column>
            <Column field="average" header="Average a day" sortable class="num" header-class="num"><template #body="{ data }">{{ data.average ? minutesLabel(data.average) : '' }}</template></Column>
            <template #empty><UiEmpty v-if="!loading" kind="state" icon="pi pi-users" title="Nobody has hours in this month yet" /></template>
        </DataTable>
    </div>
</template>

<style scoped>
.track {
    display: flex;
    width: 100%;
    min-width: 90px;
    height: 10px;
    overflow: hidden;
    background: var(--bar-track);
    mask: repeating-linear-gradient(90deg, #000 0 3px, transparent 3px 5px);
}

.track i { background: var(--bar); }
.track .over { background: var(--bar-over); }
:deep(.share) { width: 18%; }
strong { font-weight: 600; }
.team { container-type: inline-size; }
.team :deep(:is(td, .p-datatable-column-footer)) { white-space: nowrap; }
.who { min-width: 150px; }

@container (max-width: 980px) {
    .team :deep(.share) { display: none; }
}

@container (max-width: 640px) {
    .team :deep(.now) { display: none; }
}
</style>
