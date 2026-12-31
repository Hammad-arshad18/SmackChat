<script setup>
/** What people made of a message: the emoji and how many. A green line says that the viewer is one of them. */
import UiCount from '@/components/ui/UiCount.vue';

defineProps({
    reactions: { type: Array, default: () => [] },
});
defineEmits(['react']);
</script>

<template>
    <button
        v-for="reaction in reactions"
        :key="reaction.emoji"
        type="button"
        class="reaction"
        :aria-pressed="Boolean(reaction.mine)"
        :aria-label="`${reaction.emoji} ${reaction.count}`"
        @click="$emit('react', reaction.emoji)"
    >
        <span class="emoji">{{ reaction.emoji }}</span><UiCount :value="reaction.count" />
    </button>
</template>

<style scoped>
.reaction {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 26px;
    padding: 0 9px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--ink);
    font-weight: 500;
    cursor: pointer;
    transition: border-color var(--motion-fast) ease, background var(--motion-fast) ease;
}

.reaction:hover { background: var(--surface-2); }

.reaction[aria-pressed="true"] {
    border-color: var(--primary);
    background: var(--primary-soft);
}

.emoji {
    font-size: var(--type-md);
    line-height: 1;
}

@media (pointer: coarse) {
    .reaction { height: 34px; padding: 0 11px; }
}
</style>
