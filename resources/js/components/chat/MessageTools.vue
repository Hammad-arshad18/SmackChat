<script setup>
/**
 * What can be done with a message. It floats on the upper edge of its row while the pointer or the
 * keyboard is on it, and on a touch screen after a tap on the message (`shown`). It takes no room.
 */
defineProps({
    // Reactions one press away.
    quick: { type: Array, default: () => [] },
    canReply: { type: Boolean, default: false },
    replies: { type: Number, default: 0 },
    shown: { type: Boolean, default: false },
});
defineEmits(['react', 'pick', 'reply', 'more']);
</script>

<template>
    <div class="tools" :class="{ shown }" role="toolbar" aria-label="Message">
        <button v-for="emoji in quick" :key="emoji" type="button" class="quick" :aria-label="`React with ${emoji}`" @click.stop="$emit('react', emoji)">{{ emoji }}</button>
        <button type="button" aria-label="Choose a reaction" v-tooltip.top="'React'" @click.stop="$emit('pick', $event)"><i class="pi pi-face-smile" aria-hidden="true" /></button>
        <button v-if="canReply" type="button" :aria-label="replies ? `Open thread, ${replies} replies` : 'Reply in thread'" v-tooltip.top="'Reply in thread'" @click.stop="$emit('reply')"><i class="pi pi-comment" aria-hidden="true" /></button>
        <button type="button" aria-label="More" aria-haspopup="menu" v-tooltip.top="'More'" @click.stop="$emit('more', $event)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
    </div>
</template>

<style scoped>
.tools {
    position: absolute;
    top: -14px;
    right: var(--side-room);
    z-index: 4;
    display: flex;
    padding: 3px;
    border-radius: 14px;
    background: var(--glass);
    box-shadow: var(--float);
    backdrop-filter: blur(16px) saturate(1.7);
    opacity: 0;
    pointer-events: none;
    transition: opacity var(--motion-fast) ease;
}

.tools.shown,
.tools:focus-within,
.tools:has([aria-expanded="true"]) {
    opacity: 1;
    pointer-events: auto;
}

@media (hover: hover) {
    .msg-row:hover .tools {
        opacity: 1;
        pointer-events: auto;
    }
}

button {
    display: grid;
    place-items: center;
    width: 30px;
    height: 30px;
    padding: 0;
    border: 0;
    border-radius: var(--radius-xs);
    background: transparent;
    color: var(--muted);
    line-height: 1;
    cursor: pointer;
}

button:hover {
    background: var(--hover-strong);
    color: var(--ink);
}

button:focus-visible { outline-offset: -2px; }
.quick { font-size: var(--type-md); }

@media (pointer: coarse) {
    .tools { top: -26px; }

    button {
        width: 42px;
        height: 40px;
    }

    .quick { font-size: var(--type-xl); }
}
</style>
