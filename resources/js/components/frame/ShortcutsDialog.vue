<script setup>
/** The keys that do something, from anywhere (`?`). */
const visible = defineModel('visible', { type: Boolean, default: false });
const keys = [
    ['Search and jump', ['⌘', 'K']],
    ['Open a channel', ['⌘', 'K', '↵']],
    ['Attendance', ['⌘', 'K', '⇧', 'A']],
    ['Send message', ['↵']],
    ['New line', ['⇧', '↵']],
    ['Bold', ['⌘', 'B']],
    ['Italic', ['⌘', 'I']],
    ['Keyboard shortcuts', ['?']],
];
</script>

<template>
    <Dialog v-model:visible="visible" modal header="Keyboard shortcuts" :style="{ width: '26rem' }" class="smack-dialog">
        <div class="keys rows">
            <div v-for="[what, press] in keys" :key="what"><span>{{ what }}</span><kbd v-for="key in press" :key="key">{{ key }}</kbd></div>
        </div>
    </Dialog>
</template>

<style scoped>
.keys > div {
    display: flex;
    align-items: center;
    gap: 4px;
    height: 36px;
}

.keys span { margin-right: auto; }

.keys kbd {
    min-width: 22px;
    padding: 1px 6px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-xs);
    background: var(--surface-2);
    text-align: center;
}
</style>
