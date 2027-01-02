<script setup>
/** What a job is and what it asks for, beside its candidates. */
import { computed } from 'vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import { EMPLOYMENT_TYPES, labelOf, shortDay } from '@/lib/employees';

const props = defineProps({ opening: { type: Object, required: true } });
defineEmits(['close']);
const facts = computed(() => [
    { label: 'Department', value: props.opening.department },
    { label: 'Office', value: props.opening.office?.name },
    { label: 'Employment', value: labelOf(EMPLOYMENT_TYPES, props.opening.employment_type) },
    { label: 'Hired', value: `${props.opening.stages.hired} of ${props.opening.positions}` },
    { label: 'Open since', value: shortDay(props.opening.opened_on) },
    { label: 'Closed on', value: shortDay(props.opening.closed_on) },
    { label: 'Added by', value: props.opening.added_by },
]);
</script>

<template>
    <UiPeek title="About the job" wide @close="$emit('close')">
        <div class="peek-part first"><UiFacts :items="facts" /></div>
        <section v-if="opening.description" class="peek-part"><h3>What the job is</h3><p class="text">{{ opening.description }}</p></section>
        <section v-if="opening.requirements" class="peek-part"><h3>What it asks for</h3><p class="text">{{ opening.requirements }}</p></section>
        <p v-if="!opening.description && !opening.requirements" class="peek-part muted">Nobody has written yet what the job is and what it asks for.</p>
    </UiPeek>
</template>

<style scoped>
.text {
    line-height: 1.5;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
