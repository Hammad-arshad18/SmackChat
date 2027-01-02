<script setup>
/** Where a gate pass leads, who carries it and when it is back. There is never a price on it. */
import { computed } from 'vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { passReason } from '@/lib/assets';
import { shortDay } from '@/lib/employees';

const props = defineProps({ pass: { type: Object, required: true } });
const facts = computed(() => [
    { label: 'Reason', value: passReason(props.pass.reason) },
    { label: 'Going to', value: props.pass.destination },
    { label: 'Contact', value: [props.pass.contact, props.pass.phone].filter(Boolean).join(', ') },
    { label: 'Carried by', value: props.pass.carried_by },
    { label: 'Left on', value: shortDay(props.pass.issued_on) },
    { label: 'Expected back', value: props.pass.comes_back ? shortDay(props.pass.expected_on) || 'Not known yet' : 'Not coming back' },
    { label: 'Issued by', value: props.pass.issued_by },
]);
</script>

<template>
    <UiFacts :items="facts" />
    <p v-if="pass.note" class="record-note">{{ pass.note }}</p>
</template>
