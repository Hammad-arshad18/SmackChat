<script setup>
/**
 * The row under the top bar: tabs or filters from the left, and in `end` what can be done here, with
 * the main action last. Two of them stand close together: tabs and actions, then the filters.
 */
</script>

<template>
    <div class="bar">
        <slot />
        <div v-if="$slots.end" class="bar-end"><slot name="end" /></div>
    </div>
</template>
