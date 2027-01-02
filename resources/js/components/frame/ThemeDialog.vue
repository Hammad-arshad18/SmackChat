<script setup>
/** The theme of the app without leaving the page: from the account menu and from ⌘K. Settings, Appearance has the same and more. */
import ThemePicker from '@/components/settings/ThemePicker.vue';
import { useOfficeStore } from '@/stores/office';

const visible = defineModel('visible', { type: Boolean, default: false });
const office = useOfficeStore();
</script>

<template>
    <Dialog v-model:visible="visible" modal dismissable-mask :pt="{ mask: { class: 'see-through' } }" :style="{ width: '40rem' }">
        <template #header><div class="dialog-title"><div><strong>Theme and colours</strong><small>Only for you, on this device. It changes right away.</small></div></div></template>
        <ThemePicker />
        <p class="more"><RouterLink :to="`/w/${office.slug}/settings#appearance`" class="text-link" @click="visible = false">More in Settings</RouterLink></p>
    </Dialog>
</template>

<style scoped>
.more { margin-top: 20px; }
</style>
