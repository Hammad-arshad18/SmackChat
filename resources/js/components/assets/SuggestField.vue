<script setup>
defineOptions({ inheritAttrs: false });
/** Free text that offers what was typed before. The browser shows the list, so it never covers the next field. */
defineProps({ inputId: { type: String, required: true }, suggestions: { type: Array, default: () => [] }, maxlength: { type: Number, default: 120 }, placeholder: { type: String, default: undefined } });
const model = defineModel({ type: String, default: '' });
</script>

<template>
    <InputText :id="inputId" v-model="model" :list="`${inputId}-list`" :maxlength="maxlength" :placeholder="placeholder" autocomplete="off" fluid v-bind="$attrs" />
    <datalist :id="`${inputId}-list`"><option v-for="text in suggestions" :key="text" :value="text" /></datalist>
</template>
