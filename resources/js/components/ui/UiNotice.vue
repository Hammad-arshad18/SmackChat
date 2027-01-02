<script setup>
/** Something to know before going on, as a line across the page, with what to do about it in `end`. */
defineProps({
    tone: { type: String, default: 'info', validator: (value) => ['info', 'warn', 'danger', 'good'].includes(value) },
    icon: { type: String, default: '' },
});
const icons = { info: 'pi pi-info-circle', warn: 'pi pi-exclamation-triangle', danger: 'pi pi-exclamation-circle', good: 'pi pi-check-circle' };
</script>

<template>
    <div class="notice" :class="`is-${tone}`">
        <i :class="icon || icons[tone]" aria-hidden="true" />
        <div><slot /></div>
        <div v-if="$slots.end" class="notice-end"><slot name="end" /></div>
    </div>
</template>
