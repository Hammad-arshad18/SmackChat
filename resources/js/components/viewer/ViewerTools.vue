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
    <div class="viewer-tools" role="toolbar" aria-label="Document tools">
        <template v-if="pages > 1">
            <button type="button" aria-label="Previous page" v-tooltip.top="'Previous page'" :disabled="page <= 1" @click="emit('go', page - 1)"><i class="pi pi-chevron-up" aria-hidden="true" /></button>
            <label class="viewer-place"><span class="sr-only">Page</span><input v-model="typed" inputmode="numeric" autocomplete="off" @focus="$event.target.select()" @keydown.enter.prevent="jump" @change="jump"> of {{ pages }}</label>
            <button type="button" aria-label="Next page" v-tooltip.top="'Next page'" :disabled="page >= pages" @click="emit('go', page + 1)"><i class="pi pi-chevron-down" aria-hidden="true" /></button>
            <span class="viewer-line" aria-hidden="true" />
        </template>
        <button type="button" aria-label="Smaller" v-tooltip.top="'Smaller'" @click="zoom = zoomStep(scale, -1)"><i class="pi pi-minus" aria-hidden="true" /></button>
        <button type="button" class="viewer-size" :aria-label="`${Math.round(scale * 100)} percent. Fit to the window`" v-tooltip.top="'Fit to the window'" @click="zoom = null">{{ Math.round(scale * 100) }}%</button>
        <button type="button" aria-label="Larger" v-tooltip.top="'Larger'" @click="zoom = zoomStep(scale, 1)"><i class="pi pi-plus" aria-hidden="true" /></button>
        <span class="viewer-line" aria-hidden="true" />
        <button type="button" aria-label="Turn it" v-tooltip.top="'Turn it'" @click="emit('turn')"><i class="pi pi-refresh" aria-hidden="true" /></button>
    </div>
</template>
