<script setup>
/** The figures of a page, as one band divided by lines. Put a UiStat in it for each figure. */
defineProps({
    busy: { type: Boolean, default: false },
});
</script>

<template>
    <div class="stat-strip" :aria-busy="busy || undefined">
        <slot />
    </div>
</template>
