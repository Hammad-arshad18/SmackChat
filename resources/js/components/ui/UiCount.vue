<script setup>
/** A figure that shows when it changes: the new one comes up from below, quickly. A screen reader only gets the figure. */
import { useUiStore } from '@/stores/ui';

defineProps({ value: { type: [String, Number], default: '' } });
const ui = useUiStore();
</script>

<template>
    <span v-if="ui.still">{{ value }}</span>
    <span v-else class="count"><Transition name="count" mode="out-in"><span :key="value">{{ value }}</span></Transition></span>
</template>

<style scoped>
.count,
.count > span { display: inline-block; }

.count-enter-active { transition: opacity var(--motion-fast) ease, transform var(--motion-base) var(--curve-out); }
.count-leave-active { transition: opacity 60ms ease; }
.count-enter-from { opacity: 0; transform: translateY(5px); }
.count-leave-to { opacity: 0; }
</style>
