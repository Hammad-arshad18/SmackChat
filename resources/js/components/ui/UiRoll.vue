<script setup>
/** A figure whose digits roll to the next one, for a clock that runs (Counter of Vue Bits). It stands still for whoever wants no movement. */
import Counter from '@/components/bits/Counter/Counter.vue';
import { useUiStore } from '@/stores/ui';

defineProps({ value: { type: Number, required: true }, digits: { type: Number, default: 1 } });
const ui = useUiStore();
</script>

<template>
    <span v-if="ui.still">{{ String(value).padStart(digits, '0') }}</span>
    <Counter v-else :value="value" :min-digits="digits" font-size="1em" direction="up" :fade="0.12" :tabular="false" />
</template>
