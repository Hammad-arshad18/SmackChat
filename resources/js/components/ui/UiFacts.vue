<script setup>
/**
 * What is known of a record, a line for each: `[{ label, value }]`. A value that is empty is left out.
 * A line that is more than words is written in the slot, as `<div><dt>…</dt><dd>…</dd></div>`.
 */
import { computed } from 'vue';

const props = defineProps({ items: { type: Array, default: () => [] } });
const shown = computed(() => props.items.filter((item) => item && item.value !== null && item.value !== undefined && item.value !== ''));
</script>

<template>
    <dl class="facts">
        <div v-for="item in shown" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div>
        <slot />
    </dl>
</template>
