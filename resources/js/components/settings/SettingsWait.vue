<script setup>
/** While a settings page loads, and when it could not. */
import UiNotice from '@/components/ui/UiNotice.vue';

defineProps({ failed: { type: String, default: '' } });
defineEmits(['retry']);
</script>

<template>
    <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="$emit('retry')" /></template></UiNotice>
    <div v-else class="waits" aria-busy="true" aria-label="Loading"><Skeleton height="1.1rem" width="9rem" /><Skeleton v-for="row in 4" :key="row" height="2.4rem" /></div>
</template>

<style scoped>
.waits {
    display: grid;
    gap: 14px;
}
</style>
