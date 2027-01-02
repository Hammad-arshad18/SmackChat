<script setup>
/** One period after the other: the month, the year. A press on the name goes back to now. */
defineProps({
    label: { type: String, required: true },
    what: { type: String, default: 'month' },
});
defineEmits(['step', 'now']);
</script>

<template>
    <div class="stepper">
        <button type="button" class="arrow" :aria-label="`Previous ${what}`" @click="$emit('step', -1)"><i class="pi pi-chevron-left" aria-hidden="true" /></button>
        <button type="button" class="name" v-tooltip.bottom="`Back to this ${what}`" @click="$emit('now')">{{ label }}</button>
        <button type="button" class="arrow" :aria-label="`Next ${what}`" @click="$emit('step', 1)"><i class="pi pi-chevron-right" aria-hidden="true" /></button>
    </div>
</template>

<style scoped>
.stepper {
    display: inline-flex;
    flex: none;
    height: var(--control);
    overflow: hidden;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
}

button {
    display: grid;
    place-items: center;
    padding: 0;
    border: 0;
    background: none;
    color: var(--text);
    font: inherit;
    font-weight: 500;
    cursor: pointer;
}

button:hover { background: var(--hover-strong); }
button:focus-visible { outline-offset: -2px; }

.arrow { width: 30px; color: var(--muted); }
.arrow .pi { font-size: 14px; }

.name {
    min-width: 7.5rem;
    padding: 0 8px;
    border: solid var(--line);
    border-width: 0 1px;
}

@media (pointer: coarse) {
    .stepper { height: 40px; }
    .arrow { width: 40px; }
}
</style>
