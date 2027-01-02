<script setup>
/** What comes next: holidays, the person's own leave, and who else will be away, by date. */
import UiDateLeaf from '@/components/ui/UiDateLeaf.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPanel from '@/components/ui/UiPanel.vue';

// { key, date, title, detail, to }
defineProps({ items: { type: Array, required: true }, slug: { type: String, required: true } });
</script>

<template>
    <UiPanel flush title="Coming up">
        <template #actions><RouterLink :to="`/w/${slug}/hours`" class="text-link">Schedule</RouterLink></template>
        <UiEmpty v-if="!items.length" icon="pi pi-calendar">No holidays or leave ahead.</UiEmpty>
        <div v-else class="rows">
            <RouterLink v-for="item in items" :key="item.key" :to="item.to" class="row-link"><UiDateLeaf :date="item.date" /><span class="two-lines"><strong>{{ item.title }}</strong><small>{{ item.detail }}</small></span></RouterLink>
        </div>
    </UiPanel>
</template>

<style scoped>
.two-lines small { font-size: var(--type-base); }
</style>
