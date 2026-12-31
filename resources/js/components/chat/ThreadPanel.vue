<script setup>
/**
 * The column a thread is read and answered in. On a wide screen it stands beside the conversation,
 * under 1080px it covers the screen. What is in it belongs to the page: this is where it goes.
 */
defineProps({
    title: { type: String, default: '' },
});
defineEmits(['close']);
</script>

<template>
    <aside class="thread-panel" aria-label="Thread">
        <header class="thread-head">
            <h2>Thread</h2>
            <p>{{ title }}</p>
            <button type="button" class="icon-btn" aria-label="Close thread" @click="$emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
        </header>
        <slot />
        <footer class="thread-composer"><slot name="composer" /></footer>
    </aside>
</template>

<style scoped>
.thread-panel {
    display: grid;
    flex: none;
    grid-template-rows: auto minmax(0, 1fr) auto;
    grid-template-columns: minmax(0, 1fr);
    width: clamp(340px, 23.6vw, 380px);
    min-height: 0;
    overflow: hidden;
    border-left: 1px solid var(--line);
    background: var(--canvas);
    animation: thread var(--motion-base) var(--curve-out);
}

@keyframes thread {
    from { opacity: 0; transform: translateX(20px); }
}

.thread-head {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    height: 44px;
    padding: 0 8px 0 18px;
    border-bottom: 1px solid var(--line);
}

/* The top bar says where this is, until the thread covers it. */
.thread-head p {
    display: none;
    overflow: hidden;
    color: var(--muted);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.thread-head .icon-btn { margin-left: auto; }

.thread-composer {
    position: relative;
    min-width: 0;
    padding: 6px 18px 20px;
}

@media (max-width: 1080px) {
    .thread-panel {
        position: fixed;
        inset: 0;
        z-index: 80;
        width: auto;
        border-left: 0;
    }

    .thread-head {
        height: calc(var(--bar-height) + env(safe-area-inset-top));
        padding-top: env(safe-area-inset-top);
    }

    .thread-head p { display: block; }
    .thread-composer { padding-bottom: calc(20px + env(safe-area-inset-bottom)); }
}

.reduce-motion .thread-panel { animation: none; }
@media (prefers-reduced-motion: reduce) { .thread-panel { animation: none; } }
</style>
