<script setup>
import UiNotice from '@/components/ui/UiNotice.vue';

/** Where a part of HR will be: grey rows until it is there, or why it did not come and a button to ask again. */
defineProps({ failed: { type: String, default: '' }, again: { type: Boolean, default: true } });
defineEmits(['again']);
</script>

<template>
    <div class="wait" :aria-busy="!failed">
        <UiNotice v-if="failed" tone="danger">{{ failed }}<template v-if="again" #end><Button label="Try again" size="small" severity="secondary" @click="$emit('again')" /></template></UiNotice>
        <template v-else><Skeleton v-for="row in 6" :key="row" height="28px" /></template>
    </div>
</template>

<style scoped>
.wait {
    display: grid;
    gap: 16px;
    padding: 2px var(--edge) 0;
}
</style>
