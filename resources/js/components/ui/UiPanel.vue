<script setup>
/**
 * A card: a line around it, its title and what can be done with it on top. `flush` is for a card that
 * holds rows or a table, which reach its edges with a line between them.
 */
defineProps({
    as: { type: String, default: 'section' },
    title: { type: String, default: '' },
    flush: { type: Boolean, default: false },
});
</script>

<template>
    <component :is="as" class="ui-panel" :class="{ flush }">
        <header v-if="title || $slots.title || $slots.actions" class="ui-panel-head">
            <div class="ui-panel-title"><slot name="title"><h2>{{ title }}</h2></slot></div>
            <div v-if="$slots.actions" class="ui-panel-actions"><slot name="actions" /></div>
        </header>
        <slot />
    </component>
</template>

<style scoped>
.ui-panel {
    min-width: 0;
    padding: 18px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
}

.ui-panel.flush {
    padding: 0;
    overflow: hidden;
}

.ui-panel-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 12px;
    min-width: 0;
    margin-bottom: 12px;
}

.flush > .ui-panel-head {
    min-height: 54px;
    margin: 0;
    padding: 11px 18px;
    border-bottom: 1px solid var(--line-soft);
}

.ui-panel-title {
    min-width: 0;
}

.ui-panel-title :deep(:is(h1, h2, h3)) {
    font-size: 15.5px;
    letter-spacing: -0.018em;
}

.ui-panel-title :deep(p) {
    max-width: 60ch;
    color: var(--muted);
}

.ui-panel-actions {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
</style>
