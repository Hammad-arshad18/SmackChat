<script setup>
/**
 * One figure in a UiStats band: what it counts, and the figure under it. The icon is small and at
 * the side: it helps to find a figure again, it does not carry it. What stands in the slot (a tag
 * that something is live) comes after the figure.
 */
defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], default: '' },
    icon: { type: String, default: '' },
    // The colour of the icon: '', amber, blue, rose or green.
    tone: { type: String, default: '' },
});
</script>

<template>
    <div class="stat-card">
        <span v-if="icon" class="stat-icon" :class="tone"><i :class="icon" aria-hidden="true" /></span>
        <div>
            <strong><slot name="value">{{ value }}</slot></strong>
            <small>{{ label }}</small>
        </div>
        <slot />
    </div>
</template>
