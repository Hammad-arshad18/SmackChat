<script setup>
import UiCount from '@/components/ui/UiCount.vue';

/** One figure in a UiStats row: what it counts above it, and below it what it is made of, if that helps. */
defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], default: '' },
    note: { type: String, default: '' },
});
</script>

<template>
    <div class="stat-card">
        <small>{{ label }}</small>
        <strong><slot name="value"><UiCount :value="value" /></slot></strong>
        <span v-if="note || $slots.default" class="stat-note"><slot>{{ note }}</slot></span>
    </div>
</template>
