<script setup>
/**
 * The record that is open beside its list. Escape and the cross close it; `to` leads to its full page
 * where it has one. Give it a `:key` of the record, so that the next one starts at its top.
 */
import { Motion } from 'motion-v';
import { onBeforeUnmount, onMounted } from 'vue';
import { enter } from '@/lib/motion';
import { useUiStore } from '@/stores/ui';

defineProps({
    // Of the panel when it has no link to a full page, and its name for a screen reader.
    title: { type: String, required: true },
    to: { type: [String, Object], default: null },
    toLabel: { type: String, default: 'Open full record' },
    wide: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);
// Not even its first place, for whoever wants nothing to move.
const arrival = useUiStore().still ? {} : enter({ from: 'right', distance: 20 });

function onKey(event) {
    if (event.key !== 'Escape' || event.defaultPrevented) return;
    // Escape belongs to what floats above it first: a dialog, a menu, a list.
    if (document.querySelector('.p-dialog-mask, .p-menu-overlay, .p-popover, .p-select-overlay, .p-multiselect-overlay, .p-datepicker-panel, .pick-pop, .p-drawer-mask, .p-overlay-mask')) return;
    if (['INPUT', 'TEXTAREA'].includes(document.activeElement?.tagName) || document.activeElement?.isContentEditable) return;
    emit('close');
}
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Motion as="aside" class="peek" :class="{ 'is-wide': wide }" :aria-label="title" v-bind="arrival">
        <div class="peek-head">
            <RouterLink v-if="to" :to="to" class="text-link">{{ toLabel }}</RouterLink>
            <h2 v-else>{{ title }}</h2>
            <button type="button" class="icon-btn" aria-label="Close" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
        </div>
        <div class="peek-body"><slot /></div>
    </Motion>
</template>
