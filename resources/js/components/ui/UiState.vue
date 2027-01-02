<script setup>
/** Where something stands: a dot and the word for it. `in` green, `leave` blue, `warn` amber, `danger` red, `off` grey. */
defineProps({
    tone: { type: String, default: 'off', validator: (value) => ['in', 'leave', 'warn', 'danger', 'off', 'primary'].includes(value) },
});
</script>

<template>
    <span class="state" :class="`is-${tone}`"><span><slot /></span></span>
</template>
