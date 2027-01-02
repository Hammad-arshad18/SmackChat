<script setup>
/**
 * A line of the sidebar: a page, a channel or a person. The one that is open lies on a white tile, which
 * glides from the last one. The sidebar says which tile is its own (`navTile`): the drawer has another.
 */
import { Motion } from 'motion-v';
import { inject } from 'vue';
import { useUiStore } from '@/stores/ui';

defineProps({
    to: { type: String, required: true },
    label: { type: String, required: true },
    icon: { type: String, default: '' },
    active: { type: Boolean, default: false },
    count: { type: Number, default: 0 },
    // What the count counts, for a screen reader.
    countLabel: { type: String, default: 'unread' },
});
const tile = inject('navTile', 'nav');
const ui = useUiStore();
</script>

<template>
    <RouterLink :to="to" class="nav-link" :class="{ 'is-active': active, 'has-count': count }" :aria-current="active ? 'page' : undefined">
        <Motion v-if="active" as="span" class="nav-tile" :layout-id="ui.still ? undefined : tile" :transition="{ type: 'spring', stiffness: 520, damping: 40, mass: 0.8 }" aria-hidden="true" />
        <slot><i :class="icon" aria-hidden="true" /></slot>
        <span class="nav-label">{{ label }}</span>
        <span v-if="count" class="unread-count" :aria-label="`${count} ${countLabel}`">{{ count > 99 ? '99+' : count }}</span>
    </RouterLink>
</template>

<style scoped>
.nav-link {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    height: 32px;
    padding: 0 10px;
    border-radius: var(--radius-sm);
    color: var(--ink);
    text-decoration: none;
}

.nav-link > .pi,
.nav-link > .tock-icon {
    flex: none;
    width: 16px;
    color: var(--muted);
    font-size: 16px;
}

.nav-link:hover { background: var(--hover-strong); }
.nav-link:focus-visible { outline-offset: -2px; }

.nav-link.is-active { background: none; font-weight: 600; }

.nav-tile {
    position: absolute;
    inset: 0;
    z-index: 0;
    border-radius: var(--radius-sm);
    background: var(--tile);
    box-shadow: var(--lift);
}

.nav-link > :not(.nav-tile) { position: relative; z-index: 1; }

.nav-link.is-active > .pi,
.nav-link.is-active > .tock-icon { color: var(--primary); }
.nav-link.has-count { font-weight: 600; }

.nav-label {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

@media (pointer: coarse) {
    .nav-link { height: 40px; }
}
</style>
