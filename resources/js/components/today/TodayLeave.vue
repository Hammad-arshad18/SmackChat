<script setup>
/** What this person has left of each kind of leave this year. The Leave page has the rest. */
import UiPanel from '@/components/ui/UiPanel.vue';
import { leftLabel } from '@/lib/leave';

defineProps({ balances: { type: Array, required: true }, slug: { type: String, required: true } });
</script>

<template>
    <UiPanel flush title="Your leave">
        <template #actions><RouterLink :to="`/w/${slug}/leave`" class="text-link">Ask for leave</RouterLink></template>
        <div class="rows">
            <div v-for="row in balances" :key="row.type_id" class="kind">
                <span class="two-lines"><strong>{{ row.name }}</strong><small>{{ row.used }} used<template v-if="row.pending">, {{ row.pending }} waiting</template></small></span>
                <span>{{ leftLabel(row) }}</span>
            </div>
        </div>
    </UiPanel>
</template>

<style scoped>
.kind {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 9px 16px;
}
</style>
