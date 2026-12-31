<script setup>
/** A line of the sidebar: a page, a channel or a person. It lights up white with a line around it while it is open. */
defineProps({
    to: { type: String, required: true },
    label: { type: String, required: true },
    icon: { type: String, default: '' },
    active: { type: Boolean, default: false },
    count: { type: Number, default: 0 },
    // What the count counts, for a screen reader.
    countLabel: { type: String, default: 'unread' },
});
</script>

<template>
    <RouterLink :to="to" class="nav-link" :class="{ 'is-active': active, 'has-count': count }" :aria-current="active ? 'page' : undefined">
        <slot><i :class="icon" aria-hidden="true" /></slot>
        <span class="nav-label">{{ label }}</span>
        <span v-if="count" class="unread-count" :aria-label="`${count} ${countLabel}`">{{ count > 99 ? '99+' : count }}</span>
    </RouterLink>
</template>

<style scoped>
.nav-link {
    display: flex;
    align-items: center;
    gap: 9px;
    height: 30px;
    padding: 0 8px;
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

.nav-link.is-active {
    background: var(--canvas);
    box-shadow: 0 0 0 1px var(--line);
    font-weight: 600;
}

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
