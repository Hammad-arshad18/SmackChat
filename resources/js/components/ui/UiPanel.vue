<script setup>
/**
 * The surface things sit on in V2: a card, a form, a section of a page.
 * `tone` says how far it stands out from the page, `pad` how much room it gives.
 */
defineProps({
    as: { type: String, default: 'section' },
    tone: { type: String, default: 'raised', validator: (value) => ['flat', 'raised', 'lifted', 'sunken'].includes(value) },
    pad: { type: String, default: 'md', validator: (value) => ['none', 'sm', 'md', 'lg'].includes(value) },
});
</script>

<template>
    <component :is="as" class="ui-panel" :class="[`is-${tone}`, `pad-${pad}`]">
        <header v-if="$slots.title || $slots.actions" class="ui-panel-head">
            <div class="ui-panel-title"><slot name="title" /></div>
            <div v-if="$slots.actions" class="ui-panel-actions"><slot name="actions" /></div>
        </header>
        <slot />
    </component>
</template>

<style scoped>
.ui-panel {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: var(--gap-4);
    min-width: 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    background: var(--surface);
    color: var(--text);
}

.ui-panel.is-flat { box-shadow: none; }
.ui-panel.is-raised { box-shadow: var(--shadow-sm); }
.ui-panel.is-lifted { border-radius: var(--radius-xl); box-shadow: var(--shadow); }
.ui-panel.is-sunken { background: var(--surface-2); box-shadow: none; }

.ui-panel.pad-none { padding: 0; }
.ui-panel.pad-sm { padding: var(--gap-3); }
.ui-panel.pad-md { padding: var(--gap-5); }
.ui-panel.pad-lg { padding: clamp(var(--gap-5), 3vw, 36px); }

.ui-panel-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--gap-3);
    min-width: 0;
}

.ui-panel-title {
    display: grid;
    gap: var(--gap-1);
    min-width: 0;
}

.ui-panel-title :deep(:is(h1, h2, h3)) {
    font-size: var(--type-xl);
    line-height: 1.1;
    letter-spacing: -0.04em;
    color: var(--ink);
}

.ui-panel-title :deep(p) {
    max-width: 60ch;
    color: var(--muted);
    font-size: var(--type-sm);
    line-height: 1.5;
}

.ui-panel-actions {
    display: flex;
    flex: none;
    gap: var(--gap-2);
}
</style>
