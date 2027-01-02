<script setup>
/**
 * The parts of a long page: a narrow list at its left, or tabs above it where there is no room beside it.
 * A press scrolls there, and scrolling moves the mark. `scroller` is what scrolls, and each part has the
 * id of its value. The page around it is the container `record`.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useUiStore } from '@/stores/ui';

const props = defineProps({
    parts: { type: Array, required: true },
    scroller: { type: Object, default: null },
});

const ui = useUiStore();
const tabs = ref(null);
const at = ref(props.parts[0]?.value);
// While it scrolls to what was pressed, the parts it passes do not take the mark.
let going = 0;
let frame = 0;

/** Where a part begins to be read: the top of the page, or under the tabs while they are above it. */
const under = () => (tabs.value.offsetHeight ? tabs.value.getBoundingClientRect().bottom : props.scroller.getBoundingClientRect().top) + 20;

function look() {
    frame = 0;
    if (!tabs.value || Date.now() < going) return;
    const atEnd = props.scroller.scrollHeight - props.scroller.scrollTop - props.scroller.clientHeight < 8;
    const passed = props.parts.filter((part) => {
        const element = document.getElementById(part.value);

        return element && element.getBoundingClientRect().top <= under() + 16;
    });
    at.value = (atEnd ? props.parts.at(-1) : passed.at(-1) || props.parts[0])?.value;
}

const onScroll = () => {
    frame ||= requestAnimationFrame(look);
};

function go(value, behavior = ui.still ? 'instant' : 'smooth') {
    const element = document.getElementById(value);
    if (!element) return;
    at.value = value;
    going = Date.now() + 700;
    props.scroller.scrollTo({ top: props.scroller.scrollTop + element.getBoundingClientRect().top - under(), behavior });
}

/** For someone who was sent to a part: it stays there while what is on the page still arrives, until they scroll themself. */
let settling = null;
function arrive(value) {
    const element = document.getElementById(value);
    if (!element) return;
    settling = new ResizeObserver(() => go(value, 'instant'));
    settling.observe(element.parentElement);
    ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach((name) => props.scroller.addEventListener(name, () => settling?.disconnect(), { once: true, passive: true }));
    setTimeout(() => settling?.disconnect(), 3000);
}

defineExpose({ arrive });
onMounted(() => props.scroller?.addEventListener('scroll', onScroll, { passive: true }));
onBeforeUnmount(() => {
    settling?.disconnect();
    props.scroller?.removeEventListener('scroll', onScroll);
    cancelAnimationFrame(frame);
});
</script>

<template>
    <nav class="parts" aria-label="Parts of this page">
        <div class="list">
            <button v-for="part in parts" :key="part.value" type="button" :aria-current="part.value === at ? 'true' : undefined" @click="go(part.value)">{{ part.label }}</button>
        </div>
        <div ref="tabs" class="tabs"><UiSegment :model-value="at" :options="parts" aria-label="Go to" @update:model-value="go" /></div>
    </nav>
</template>

<style scoped>
.parts {
    position: sticky;
    top: 20px;
    align-self: start;
    min-width: 0;
}

.tabs { display: none; }

.list {
    display: grid;
    gap: 2px;
}

.list button {
    height: var(--control);
    padding: 0 10px;
    border: 0;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--muted-strong);
    font: inherit;
    text-align: left;
    cursor: pointer;
    transition: background var(--motion-fast) ease;
}

.list button:hover { background: var(--hover-strong); }

.list button[aria-current] {
    background: var(--surface-3);
    color: var(--ink);
    font-weight: 500;
}

@container record (max-width: 899px) {
    .parts {
        top: 0;
        z-index: 10;
        margin: -10px calc(-1 * var(--edge)) 0;
        padding: 10px var(--edge);
        background: var(--canvas);
    }

    .list { display: none; }
    .tabs { display: flex; }
}
</style>
