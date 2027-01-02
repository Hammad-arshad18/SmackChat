<script setup>
/**
 * A part of the sidebar with its name above it, which folds it. What is open or has something new is
 * shown while it is folded too: the slot is told with `folded`.
 */
import { computed } from 'vue';
import { useUiStore } from '@/stores/ui';

const props = defineProps({ title: { type: String, required: true }, part: { type: String, required: true } });
const ui = useUiStore();
const folded = computed(() => ui.preferences.navFolded.includes(props.part));
</script>

<template>
    <section class="nav-part" :aria-label="title">
        <div class="nav-part-head">
            <button type="button" class="nav-fold" :aria-expanded="!folded" @click="ui.toggleNavPart(part)">{{ title }}<i class="pi pi-chevron-down" :class="{ folded }" aria-hidden="true" /></button>
            <slot name="tools" />
        </div>
        <slot :folded="folded" />
    </section>
</template>

<style scoped>
.nav-part-head {
    display: flex;
    align-items: center;
    height: 26px;
    margin-top: 12px;
    padding: 0 2px 0 8px;
}

.nav-fold {
    display: flex;
    flex: 1;
    align-items: center;
    gap: 4px;
    height: 100%;
    padding: 0;
    border: 0;
    background: none;
    color: var(--muted);
    font: inherit;
    font-size: var(--type-sm);
    font-weight: 500;
    text-align: left;
    cursor: pointer;
}

.nav-fold .pi {
    font-size: 12px;
    opacity: 0;
    transition: transform var(--motion-fast) ease, opacity var(--motion-fast) ease;
}

.nav-fold .folded {
    opacity: 1;
    transform: rotate(-90deg);
}

.nav-fold:is(:hover, :focus-visible) .pi { opacity: 1; }

@media (pointer: coarse) {
    .nav-part-head { height: 36px; }
    .nav-fold .pi { opacity: 1; }
}
</style>
