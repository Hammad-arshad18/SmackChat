<script setup>
/** One day of the whole office beside the month: how many were in, what they worked, and who was on leave. */
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import { formatFullDay, minutesLabel } from '@/time';

defineProps({
    date: { type: String, required: true },
    people: { type: Number, default: 0 },
    minutes: { type: Number, default: 0 },
    // { id, name, person, half }
    away: { type: Array, default: () => [] },
});
defineEmits(['close', 'ledger']);
</script>

<template>
    <UiPeek :title="formatFullDay(date)" @close="$emit('close')">
        <section class="peek-part first">
            <UiFacts :items="[
                { label: 'People in', value: people || 'Nobody' },
                people && { label: 'Worked', value: minutesLabel(minutes) },
                people > 1 && { label: 'On average', value: minutesLabel(minutes / people) },
            ]" />
        </section>
        <section v-if="away.length" class="peek-part">
            <h3>On leave</h3>
            <div v-for="entry in away" :key="entry.id" class="who away"><PersonAvatar :person="entry.person" :name="entry.name" /><span class="two-lines"><strong>{{ entry.name }}</strong><small v-if="entry.half">The {{ entry.half }}</small></span></div>
        </section>
        <div v-if="people" class="peek-part peek-actions"><Button label="Show each person" severity="secondary" @click="$emit('ledger')" /></div>
    </UiPeek>
</template>

<style scoped>
.away { padding: 6px 0; }
</style>
