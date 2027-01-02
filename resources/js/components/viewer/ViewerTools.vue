<script setup>
/** The tools over a document: where one is in it, how large it is, and a turn. */
import { ref, watch } from 'vue';
import { zoomStep } from '@/lib/zoom';

const props = defineProps({
    page: { type: Number, default: 1 },
    // Nothing to turn with fewer than two.
    pages: { type: Number, default: 0 },
    // How large it is shown now, as a share of its real size.
    scale: { type: Number, default: 1 },
});
const emit = defineEmits(['go', 'turn']);
const zoom = defineModel('zoom', { type: Number, default: null });

const typed = ref(String(props.page));
watch(() => props.page, (page) => { typed.value = String(page); });

function jump() {
    const page = Number.parseInt(typed.value, 10);
    if (page >= 1 && page <= props.pages) emit('go', page);
    else typed.value = String(props.page);
}
</script>

<template>
    <div class="tools" role="toolbar" aria-label="Document tools">
        <template v-if="pages > 1">
            <button type="button" class="icon-btn" aria-label="Previous page" v-tooltip.top="'Previous page'" :disabled="page <= 1" @click="emit('go', page - 1)"><i class="pi pi-chevron-up" aria-hidden="true" /></button>
            <label class="place"><span class="sr-only">Page</span><input v-model="typed" inputmode="numeric" autocomplete="off" @focus="$event.target.select()" @keydown.enter.prevent="jump" @change="jump"> of {{ pages }}</label>
            <button type="button" class="icon-btn" aria-label="Next page" v-tooltip.top="'Next page'" :disabled="page >= pages" @click="emit('go', page + 1)"><i class="pi pi-chevron-down" aria-hidden="true" /></button>
            <span class="line" aria-hidden="true" />
        </template>
        <button type="button" class="icon-btn" aria-label="Smaller" v-tooltip.top="'Smaller'" @click="zoom = zoomStep(scale, -1)"><i class="pi pi-minus" aria-hidden="true" /></button>
        <button type="button" class="size" :aria-label="`${Math.round(scale * 100)} percent. Fit to the window`" v-tooltip.top="'Fit to the window'" @click="zoom = null">{{ Math.round(scale * 100) }}%</button>
        <button type="button" class="icon-btn" aria-label="Larger" v-tooltip.top="'Larger'" @click="zoom = zoomStep(scale, 1)"><i class="pi pi-plus" aria-hidden="true" /></button>
        <span class="line" aria-hidden="true" />
        <button type="button" class="icon-btn" aria-label="Turn it" v-tooltip.top="'Turn it'" @click="emit('turn')"><i class="pi pi-refresh" aria-hidden="true" /></button>
    </div>
</template>

<style scoped>
.tools {
    display: flex;
    align-items: center;
    gap: 2px;
    padding: 5px;
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--float);
    color: var(--muted);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.icon-btn:disabled { opacity: 0.4; cursor: default; }

.place {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 0 6px;
}

.place input {
    width: 38px;
    height: 26px;
    padding: 0 4px;
    border: 1px solid var(--line-field);
    border-radius: var(--radius-xs);
    background: var(--surface);
    color: var(--ink);
    font: inherit;
    text-align: center;
}

.size {
    min-width: 52px;
    height: 34px;
    padding: 0 6px;
    border: 0;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--ink);
    font: inherit;
    font-weight: 500;
    cursor: pointer;
}

.size:hover { background: var(--hover-strong); }

.line {
    width: 1px;
    height: 18px;
    margin: 0 5px;
    background: var(--line);
}

/* A finger needs more than a mouse. */
@media (pointer: coarse) {
    .tools .icon-btn { width: 40px; height: 40px; }
    .size { height: 40px; }
    .place input { height: 32px; font-size: 16px; }
}
</style>
