<script setup>
/**
 * A choice between a few views or values: a grey track with the chosen one raised on it, which slides
 * to the next choice. Every tab row and every small either-or of the app is this one.
 *
 * Options are `{ label, value, icon?, count? }`. The `option` slot draws one another way.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, useAttrs, watch } from 'vue';
import { useUiStore } from '@/stores/ui';

defineOptions({ inheritAttrs: false });
const props = defineProps({
    options: { type: Array, required: true },
    disabled: { type: Boolean, default: false },
    // A second press takes the choice back.
    clearable: { type: Boolean, default: false },
    size: { type: String, default: 'md', validator: (value) => ['sm', 'md'].includes(value) },
});
const model = defineModel({ type: [String, Number, Boolean, Object], default: null });

const ui = useUiStore();
const attrs = useAttrs();
/** A class and a style are for the whole of it, a label for the group. */
const labels = computed(() => Object.fromEntries(Object.entries(attrs).filter(([key]) => key !== 'class' && key !== 'style')));
const track = ref(null);
const buttons = ref([]);
const chosen = computed(() => props.options.findIndex((option) => option.value === model.value));
const mark = reactive({ left: 0, width: 0, slides: false });
let observer;

function place(slides = false) {
    const button = buttons.value[chosen.value];
    mark.slides = slides && mark.width > 0;
    mark.left = button?.offsetLeft ?? 0;
    mark.width = button?.offsetWidth ?? 0;
    if (button) show(button);
}

/** A row that is wider than its place moves to the choice. Only the row: `scrollIntoView` would stop a page that is scrolling. */
function show({ offsetLeft: left, offsetWidth: width }) {
    const row = track.value?.parentElement;
    if (!row || row.scrollWidth <= row.clientWidth) return;
    const room = 28;
    const right = left + width;
    const to = left - room < row.scrollLeft ? left - room : right + room > row.scrollLeft + row.clientWidth ? right + room - row.clientWidth : null;
    if (to !== null) row.scrollTo({ left: to, behavior: ui.still ? 'instant' : 'smooth' });
}

function choose(option) {
    if (option.value !== model.value) model.value = option.value;
    else if (props.clearable) model.value = null;
}

/** The arrows move between them and choose, as in any group of radio buttons. */
function onKey(event) {
    const last = props.options.length - 1;
    const at = Math.max(chosen.value, 0);
    const next = {
        ArrowRight: Math.min(at + 1, last), ArrowDown: Math.min(at + 1, last),
        ArrowLeft: Math.max(at - 1, 0), ArrowUp: Math.max(at - 1, 0),
        Home: 0, End: last,
    }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    model.value = props.options[next].value;
    buttons.value[next]?.focus();
}

watch(chosen, () => place(true), { flush: 'post' });
watch(() => props.options.map((option) => `${option.label}${option.count ?? ''}`).join('|'), () => place(), { flush: 'post' });

onMounted(() => {
    place();
    // Its words get another width when the font arrives, and all of it when the page does.
    observer = new ResizeObserver(() => place(mark.slides));
    observer.observe(track.value);
});
onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
    <div class="segment" :class="[$attrs.class, `is-${size}`, { disabled }]" :style="$attrs.style">
        <div ref="track" class="segment-track" role="radiogroup" v-bind="labels" @keydown="onKey">
            <span v-show="mark.width" class="segment-mark" :class="{ slides: mark.slides }" :style="{ width: `${mark.width}px`, transform: `translateX(${mark.left}px)` }" aria-hidden="true" />
            <button
                v-for="(option, index) in options"
                :key="String(option.value)"
                ref="buttons"
                type="button"
                role="radio"
                class="segment-option"
                :aria-checked="index === chosen"
                :tabindex="index === Math.max(chosen, 0) ? 0 : -1"
                :disabled="disabled"
                @click="choose(option)"
            >
                <slot name="option" :option="option">
                    <i v-if="option.icon" :class="option.icon" aria-hidden="true" />
                    {{ option.label }}
                    <span v-if="option.count !== undefined" class="segment-count">{{ option.count }}</span>
                </slot>
            </button>
        </div>
    </div>
</template>

<style scoped>
.segment {
    display: inline-block;
    min-width: 0;
    max-width: 100%;
    overflow-x: auto;
    border-radius: 12px;
    background: var(--surface-3);
    scrollbar-width: none;
    vertical-align: middle;
}

.segment::-webkit-scrollbar { display: none; }
.segment.disabled { opacity: 0.55; }

.segment-track {
    position: relative;
    display: flex;
    width: max-content;
    min-width: 100%;
    padding: 3px;
}

.segment-mark {
    position: absolute;
    top: 3px;
    bottom: 3px;
    left: 0;
    border-radius: 9px;
    background: var(--raised);
    box-shadow: var(--lift);
}

/* A little past the choice and back, like something with a weight. */
.segment-mark.slides { transition: transform 420ms var(--curve-spring), width 420ms var(--curve-spring); }
.reduce-motion .segment-mark.slides { transition: none; }

.segment-option {
    position: relative;
    display: inline-flex;
    flex: 1 0 auto;
    align-items: center;
    justify-content: center;
    gap: 6px;
    height: 28px;
    padding: 0 12px;
    border: 0;
    border-radius: 9px;
    background: none;
    color: var(--muted-strong);
    font: inherit;
    font-weight: 500;
    white-space: nowrap;
    cursor: pointer;
}

.is-sm .segment-option {
    height: 24px;
    padding: 0 9px;
}

.segment-option .pi { color: var(--muted); font-size: 15px; }
.segment-option[aria-checked="true"] { color: var(--ink); }
.segment-option:disabled { cursor: default; }
.segment-option:focus-visible { outline-offset: -2px; }
.segment-count { color: var(--muted); font-weight: 500; }

@media (pointer: coarse) {
    .segment-option { height: 36px; }
}

@media (prefers-reduced-motion: reduce) {
    .segment-mark.slides { transition: none; }
}
</style>
