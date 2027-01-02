<script setup>
/** The end of a small form: it can be saved once something in it was changed. */
defineProps({
    changed: { type: Boolean, required: true },
    ready: { type: Boolean, default: true },
    busy: { type: Boolean, default: false },
});
</script>

<template>
    <div><Button label="Save" type="submit" size="small" :severity="changed ? undefined : 'secondary'" :loading="busy" :disabled="!changed || !ready" /></div>
</template>
