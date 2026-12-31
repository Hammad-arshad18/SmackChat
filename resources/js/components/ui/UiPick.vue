<script setup>
/**
 * A filter of a list as a button: what it filters and what is chosen, with the choices under it.
 * `multiple` lets several be ticked; the model is then an array, and empty means everything. For
 * short, fixed lists: a list of people, or one to search in, stays a Select.
 */
import { computed, nextTick, onBeforeUnmount, reactive, ref, useId } from 'vue';

const props = defineProps({
    label: { type: String, required: true },
    // { label, value, icon?, count? }
    options: { type: Array, required: true },
    multiple: { type: Boolean, default: false },
    // The value that means "not filtered": the chip is quiet while it is chosen.
    none: { type: [String, Number, Boolean], default: null },
    disabled: { type: Boolean, default: false },
});
const model = defineModel({ type: [String, Number, Boolean, Array], default: null });

const id = useId();
const open = ref(false);
const root = ref(null);
const chip = ref(null);
const list = ref(null);
const active = ref(0);
const spot = reactive({ top: '0px', left: '0px', minWidth: '0px', up: false });
const isOn = (option) => (props.multiple ? (model.value || []).includes(option.value) : option.value === model.value);
const chosen = computed(() => props.options.find(isOn));
const filtered = computed(() => Boolean(chosen.value) && (props.multiple || model.value !== props.none));
const said = computed(() => {
    if (!filtered.value) return '';
    const many = props.multiple ? props.options.filter(isOn).length : 1;

    return many > 1 ? `${many} chosen` : chosen.value.label;
});

function light(index) {
    active.value = index;
    const row = list.value?.querySelectorAll('[role="option"]')[index];
    if (!row) return;
    row.scrollIntoView({ block: 'nearest' });
}

/** Under the chip, or above it when there is no room, and never past the edge of the screen. */
function settle() {
    const box = chip.value.getBoundingClientRect();
    const height = Math.min(list.value?.offsetHeight || props.options.length * 32 + 10, 320);
    const width = Math.max(list.value?.offsetWidth || 0, box.width, 180);
    spot.up = box.bottom + height + 12 > window.innerHeight && box.top > height;
    spot.top = `${spot.up ? box.top - height - 6 : box.bottom + 6}px`;
    spot.left = `${Math.max(8, Math.min(box.left, window.innerWidth - width - 8))}px`;
    spot.minWidth = `${Math.max(box.width, 180)}px`;
}

async function show() {
    if (props.disabled) return;
    settle();
    open.value = true;
    window.addEventListener('pointerdown', outside, true);
    window.addEventListener('resize', close);
    window.addEventListener('scroll', scrolled, true);
    await nextTick();
    settle();
    light(Math.max(props.options.indexOf(chosen.value), 0));
    list.value?.focus({ preventScroll: true });
}

function close() {
    open.value = false;
    window.removeEventListener('pointerdown', outside, true);
    window.removeEventListener('resize', close);
    window.removeEventListener('scroll', scrolled, true);
}

const outside = (event) => {
    if (!root.value?.contains(event.target) && !list.value?.contains(event.target)) close();
};
const scrolled = (event) => {
    if (!list.value?.contains(event.target)) close();
};

function choose(option) {
    if (!option) return;
    if (props.multiple) {
        const now = model.value || [];
        model.value = isOn(option) ? now.filter((value) => value !== option.value) : [...now, option.value];
        return;
    }
    model.value = option.value;
    close();
    chip.value?.focus();
}

function onKey(event) {
    const last = props.options.length - 1;
    const to = { ArrowDown: Math.min(active.value + 1, last), ArrowUp: Math.max(active.value - 1, 0), Home: 0, End: last }[event.key];

    if (to !== undefined) light(to);
    else if (event.key === 'Enter' || event.key === ' ') choose(props.options[active.value]);
    else if (event.key === 'Escape') {
        // Only the list closes, not the dialog it may be in.
        event.stopPropagation();
        close();
        chip.value?.focus();
    } else if (event.key === 'Tab') {
        close();
        return;
    } else if (event.key.length === 1) {
        const index = props.options.findIndex((option) => option.label.toLowerCase().startsWith(event.key.toLowerCase()));
        if (index >= 0) light(index);
        return;
    } else return;
    event.preventDefault();
}

onBeforeUnmount(close);
</script>

<template>
    <span ref="root" class="pick">
        <button
            ref="chip"
            type="button"
            class="pick-chip"
            :class="{ filtered, open }"
            aria-haspopup="listbox"
            :aria-expanded="open"
            :aria-controls="open ? id : undefined"
            :disabled="disabled"
            @click="open ? close() : show()"
            @keydown.down.prevent="show"
        >
            <i class="pi pi-filter" aria-hidden="true" />
            <span class="pick-label">{{ label }}<template v-if="said">: {{ said }}</template></span>
            <i class="pi pi-chevron-down" aria-hidden="true" />
        </button>
        <Teleport to="body">
            <Transition name="pick">
                <div v-if="open" class="pick-pop floats" :style="{ top: spot.top, left: spot.left, minWidth: spot.minWidth }">
                    <div :id="id" ref="list" class="pick-list" role="listbox" tabindex="-1" :aria-label="label" :aria-multiselectable="multiple || undefined" :aria-activedescendant="`${id}-${active}`" @keydown="onKey">
                        <div
                            v-for="(option, index) in options"
                            :id="`${id}-${index}`"
                            :key="String(option.value)"
                            class="pick-row"
                            :class="{ lit: index === active }"
                            role="option"
                            :aria-selected="isOn(option)"
                            @pointermove="active !== index && light(index)"
                            @click="choose(option)"
                        >
                            <span v-if="multiple" class="pick-box"><i v-if="isOn(option)" class="pi pi-check" aria-hidden="true" /></span>
                            <i v-else-if="option.icon" :class="option.icon" aria-hidden="true" />
                            <span class="pick-name">{{ option.label }}</span>
                            <span v-if="option.count !== undefined" class="pick-count">{{ option.count }}</span>
                            <i v-if="!multiple && isOn(option)" class="pi pi-check pick-tick" aria-hidden="true" />
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </span>
</template>

<style scoped>
.pick {
    display: inline-flex;
    min-width: 0;
}

.pick-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
    height: var(--control);
    padding: 0 10px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    font-weight: 500;
    cursor: pointer;
    transition: background var(--motion-fast) ease, border-color var(--motion-fast) ease;
}

.pick-chip:hover:not(:disabled),
.pick-chip.open { background: var(--hover-strong); }
.pick-chip:disabled { opacity: 0.55; cursor: default; }
.pick-chip.filtered { border-color: var(--primary); }
.pick-chip .pi { color: var(--muted); font-size: 14px; }

.pick-label,
.pick-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pick-pop {
    position: fixed;
    z-index: 2200;
    max-width: calc(100vw - 16px);
}

.pick-list {
    max-height: 320px;
    overflow-y: auto;
    padding: 4px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--float);
    outline: none;
}

.pick-row {
    display: flex;
    align-items: center;
    gap: 9px;
    min-height: 32px;
    padding: 0 8px;
    border-radius: var(--radius-xs);
    color: var(--text);
    cursor: pointer;
}

.pick-row.lit { background: var(--hover-strong); }
.pick-row > .pi { color: var(--muted); }
.pick-name { flex: 1; }
.pick-count { color: var(--muted); }
.pick-row > .pick-tick { color: var(--primary); font-size: 14px; }

.pick-box {
    display: grid;
    flex: none;
    place-items: center;
    width: 14px;
    height: 14px;
    border: 1.5px solid var(--faint);
    border-radius: var(--radius-xs);
}

.pick-row[aria-selected="true"] .pick-box { border-color: var(--primary); background: var(--primary); color: var(--on-primary); }
.pick-box .pi { font-size: 11px; }

.pick-enter-active,
.pick-leave-active { transition: opacity var(--motion-fast) ease, transform var(--motion-fast) var(--curve-out); }
.pick-enter-from,
.pick-leave-to { opacity: 0; transform: translateY(-4px); }
.reduce-motion :is(.pick-enter-active, .pick-leave-active) { transition: none; }

@media (pointer: coarse) {
    .pick-chip,
    .pick-row { min-height: 40px; }
}
</style>
