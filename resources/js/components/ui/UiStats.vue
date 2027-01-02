<script setup>
/** The figures of a page as one ruled row, not a card for each. Put a UiStat in it for each figure. */
defineProps({
    busy: { type: Boolean, default: false },
});
</script>

<template>
    <section class="stat-strip" aria-label="Totals" :aria-busy="busy || undefined">
        <slot />
    </section>
</template>
