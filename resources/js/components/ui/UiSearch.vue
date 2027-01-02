<script setup>
/** The field that searches a list. What is typed only filters what is on the screen, unless the page asks for more. */
defineProps({ placeholder: { type: String, default: 'Find' } });
const model = defineModel({ type: String, default: '' });
</script>

<template>
    <label class="find">
        <i class="pi pi-search" aria-hidden="true" />
        <InputText v-model="model" type="search" :placeholder="placeholder" :aria-label="placeholder" autocomplete="off" />
    </label>
</template>
