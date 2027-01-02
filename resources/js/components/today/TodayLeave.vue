<script setup>
/** What this person has left of each kind of leave this year. The Leave page has the rest. */
import UiPanel from '@/components/ui/UiPanel.vue';
import UiTicks from '@/components/ui/UiTicks.vue';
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
                <UiTicks v-if="row.remaining > 0" class="all" :amount="row.remaining" :whole="row.quota + row.carried" :most="40" />
            </div>
        </div>
    </UiPanel>
</template>

<style scoped>
.kind {
    --tick: var(--leave);
    --tick-height: 10px;
    --tick-width: 8px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    padding: 12px 18px;
}

.all { flex: 1 1 100%; }
</style>
