<script setup>
/**
 * What every page outside the app stands on: signing in, an invite, an offer, and an account without a
 * workspace. The name at the top left, one narrow column with a title, and with a `pane` slot a lit
 * half of pine beside it on a wide screen. These pages scroll themselves, the app does not.
 */
import { RouterLink } from 'vue-router';
import BrandMark from '@/components/BrandMark.vue';
import UiLight from '@/components/ui/UiLight.vue';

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
        <aside v-if="$slots.pane" class="outside-pane"><UiLight :rest="0" :scale="0.7" /><div class="outside-show"><slot name="pane" /></div></aside>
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
    gap: 10px;
}

h1 {
    font-size: 32px;
    font-weight: 600;
    line-height: 1.12;
    letter-spacing: -0.042em;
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
        top: 14px;
        display: grid;
        grid-template-columns: minmax(0, 660px);
        align-content: center;
        justify-content: center;
        height: calc(100dvh - 28px);
        margin: 14px 14px 14px 0;
        padding: 48px;
        overflow: hidden;
        border-radius: 28px;
        background: var(--pine);
        color: var(--pine-ink);
        isolation: isolate;
        --shade: linear-gradient(to top, color-mix(in srgb, var(--pine) 72%, transparent), transparent 60%);
    }

    .outside-show {
        position: relative;
        z-index: 1;
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 22px;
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
