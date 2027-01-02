<script setup>
/** The first few of a group of people, side by side, and how many more there are. */
import { computed } from 'vue';

const props = defineProps({
    people: { type: Array, required: true },
    most: { type: Number, default: 4 },
    // Everyone who is there, when `people` is only the first of them.
    total: { type: Number, default: null },
});

const shown = computed(() => props.people.slice(0, props.most));
const rest = computed(() => Math.max((props.total ?? props.people.length) - shown.value.length, 0));
</script>

<template>
    <span class="faces" aria-hidden="true">
        <span v-for="person in shown" :key="person.id" class="face"><PersonAvatar :person="person" /></span>
        <span v-if="rest" class="face more">+{{ rest }}</span>
    </span>
</template>

<style scoped>
.faces {
    --face: 24px;
    display: inline-flex;
}

.face {
    display: grid;
    place-items: center;
    border-radius: 36%;
}

.face + .face { margin-left: 3px; }

.face :deep(.p-avatar) {
    width: var(--face);
    height: var(--face);
    font-size: 9px;
}

.more {
    padding: 0 4px;
    background: var(--surface-3);
    min-width: var(--face);
    height: var(--face);
    color: var(--muted);
    font-size: var(--type-sm);
}
</style>
