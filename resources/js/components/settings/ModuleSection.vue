<script setup>
/**
 * A part of SmackChat that a company turns on: whether it is on, how much is in it, and its settings.
 * While it is off the green button under the settings turns it on.
 */
import SettingsSection from '@/components/settings/SettingsSection.vue';
import UiState from '@/components/ui/UiState.vue';

defineProps({
    title: { type: String, required: true },
    about: { type: String, required: true },
    on: { type: Boolean, required: true },
    // What is in it: "3 assets".
    count: { type: String, default: '' },
    turnOn: { type: String, required: true },
    busy: { type: Boolean, default: false },
});
defineEmits(['on', 'off']);
</script>

<template>
    <SettingsSection :title="title" :about="about">
        <template #end>
            <UiState :tone="on ? 'in' : 'off'">{{ on ? ['On', count].filter(Boolean).join(', ') : 'Off' }}</UiState>
            <Button v-if="on" label="Turn off" size="small" severity="secondary" :loading="busy" @click="$emit('off')" />
        </template>
        <slot />
        <div v-if="!on" class="turn-on"><Button :label="turnOn" :loading="busy" @click="$emit('on')" /></div>
    </SettingsSection>
</template>

<style scoped>
.turn-on { padding-top: 14px; }
.part :deep(.state:not(:last-child)) { margin-right: 6px; }
</style>
