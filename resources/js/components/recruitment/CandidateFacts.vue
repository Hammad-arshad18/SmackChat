<script setup>
/** Who a candidate is and how to reach them. Only people who recruit get this. */
import { computed } from 'vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { sourceLabel } from '@/lib/recruitment';

const props = defineProps({ candidate: { type: Object, required: true } });
const facts = computed(() => [
    { label: 'Email', value: props.candidate.email },
    { label: 'Phone', value: props.candidate.phone },
    { label: 'Current job', value: props.candidate.headline },
    { label: 'Lives in', value: props.candidate.location },
    { label: 'Came from', value: sourceLabel(props.candidate.source) },
]);
const known = computed(() => facts.value.some((fact) => fact.value) || props.candidate.link);
</script>

<template>
    <UiFacts v-if="known" :items="facts">
        <div v-if="candidate.link"><dt>Link</dt><dd><a :href="candidate.link" target="_blank" rel="noopener noreferrer" class="text-link">{{ candidate.link }}</a></dd></div>
    </UiFacts>
    <p v-if="candidate.notes" class="record-note">{{ candidate.notes }}</p>
    <p v-if="!known && !candidate.notes" class="fine">Nothing but the name yet.</p>
</template>
