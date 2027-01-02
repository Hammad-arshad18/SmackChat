<script setup>
/**
 * Nothing here yet. `mini` is a line where rows will be, `state` a whole page or list that is empty,
 * with a title, a sentence about it in the slot, and what to do about it in `action`.
 */
defineProps({
    icon: { type: String, default: 'pi pi-inbox' },
    title: { type: String, default: '' },
    kind: { type: String, default: 'mini', validator: (value) => ['mini', 'state'].includes(value) },
});
</script>

<template>
    <div :class="kind === 'state' ? 'empty-state' : 'empty-mini'">
        <i :class="icon" aria-hidden="true" />
        <h2 v-if="kind === 'state' && title">{{ title }}</h2>
        <p v-if="$slots.default"><slot /></p>
        <slot name="action" />
    </div>
</template>
