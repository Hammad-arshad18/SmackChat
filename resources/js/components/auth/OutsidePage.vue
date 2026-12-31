<script setup>
/**
 * What every page outside the app stands on: signing in, an invite, an offer, and an account without a
 * workspace. The name at the top left, one narrow column with a title, and with a `pane` slot a quiet
 * half beside it on a wide screen. These pages scroll themselves, the app does not.
 */
import { RouterLink } from 'vue-router';
import BrandMark from '@/components/BrandMark.vue';

defineProps({
    title: { type: String, default: '' },
    // Whether the name leads to the front page.
    home: { type: Boolean, default: false },
});
</script>

<template>
    <div class="outside" :class="{ paned: $slots.pane }">
        <div class="outside-main">
            <header>
                <component :is="home ? RouterLink : 'span'" :to="home ? '/' : undefined" class="outside-name"><BrandMark size="sm" alt="" />SmackChat</component>
            </header>
            <main>
                <div v-if="title || $slots.lead" class="outside-head">
                    <h1>{{ title }}</h1>
                    <slot name="lead" />
                </div>
                <slot />
            </main>
        </div>
        <aside v-if="$slots.pane" class="outside-pane"><slot name="pane" /></aside>
    </div>
</template>

<style scoped>
.outside {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    min-height: 100dvh;
    background: var(--canvas);
}

.outside-main {
    display: grid;
    grid-template-rows: auto 1fr;
    grid-template-columns: minmax(0, 1fr);
    padding: env(safe-area-inset-top) 0 env(safe-area-inset-bottom);
}

header {
    display: flex;
    align-items: center;
    height: 64px;
    padding: 0 var(--edge);
}

.outside-name {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    color: var(--ink);
    font-size: var(--type-lg);
    font-weight: 600;
    text-decoration: none;
}

main {
    display: grid;
    grid-template-columns: minmax(0, 380px);
    align-content: center;
    justify-content: center;
    gap: 20px;
    /* As much under it as the name takes above it, so that the column is in the middle of the page. */
    padding: 16px var(--edge) 80px;
}

.outside-head {
    display: grid;
    gap: 4px;
}

h1 {
    font-size: var(--type-2xl);
    letter-spacing: -0.015em;
    overflow-wrap: anywhere;
}

.outside-head :slotted(p) {
    color: var(--muted);
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.outside-head :slotted(p) :deep(strong) { color: var(--text); }
.outside-pane { display: none; }

@media (min-width: 1081px) {
    .paned { grid-template-columns: minmax(480px, 1fr) minmax(0, 1.25fr); }

    .outside-pane {
        position: sticky;
        top: 0;
        display: grid;
        grid-template-columns: minmax(0, 680px);
        align-content: center;
        justify-content: center;
        gap: 16px;
        height: 100dvh;
        padding: 40px;
        overflow: hidden;
        border-left: 1px solid var(--line);
        background: var(--side);
    }
}

@media (max-width: 700px) {
    main {
        align-content: start;
        padding-top: 24px;
        padding-bottom: 40px;
    }
}
</style>
