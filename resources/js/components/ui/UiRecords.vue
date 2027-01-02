<script setup>
/**
 * The table of a list that useRecords (records.js) loads: the rows, a page at a time, and what is there
 * instead of them while they load, when they could not be loaded, and when there are none (`empty`).
 * The columns are PrimeVue's, in the slot. They sort only while everything is on one page: the rest is
 * not here to be sorted with. A press on a row says `open`.
 */
import { computed, ref } from 'vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';

const props = defineProps({
    // { rows, failed, page, total, perPage, load, turn }
    list: { type: Object, required: true },
    // The `ref` of the one that is open beside the table.
    opened: { type: String, default: null },
    icon: { type: String, default: 'pi pi-inbox' },
    empty: { type: String, default: 'Nothing here yet.' },
    // Rows that lead nowhere.
    plain: { type: Boolean, default: false },
    minWidth: { type: String, default: '720px' },
});
defineEmits(['open']);

const root = ref(null);
const paged = computed(() => props.list.total > props.list.perPage);
/** The pages are turned below the table, and the next one is read from its top. */
async function leaf({ page }) {
    await props.list.turn(page + 1);
    root.value?.scrollIntoView({ block: 'start' });
}
</script>

<template>
    <UiNotice v-if="list.failed" tone="danger">{{ list.failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="list.load" /></template></UiNotice>
    <div v-else ref="root" class="table-wrap">
        <div v-if="!list.rows" class="waiting" aria-busy="true"><Skeleton v-for="row in 6" :key="row" height="14px" /></div>
        <UiEmpty v-else-if="!list.rows.length" kind="state" :icon="icon">{{ empty }}</UiEmpty>
        <DataTable
            v-else
            :value="list.rows"
            data-key="ref"
            :class="{ opens: !plain }"
            :lazy="paged"
            :paginator="paged"
            :rows="list.perPage"
            :first="(list.page - 1) * list.perPage"
            :total-records="list.total"
            :table-style="{ minWidth }"
            :row-class="(row) => ({ 'is-open': row.ref === opened })"
            @row-click="({ data }) => $emit('open', data)"
            @page="leaf"
        >
            <slot :sortable="!paged" />
        </DataTable>
    </div>
</template>

<style scoped>
.waiting {
    display: grid;
    gap: 30px;
    padding: 22px var(--edge);
}
</style>
