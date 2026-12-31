<script setup>
/** How the app looks on this device. Everything here applies right away. */
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import ThemePicker from '@/components/settings/ThemePicker.vue';
import { useUiStore } from '@/stores/ui';

const ui = useUiStore();
const grounds = [
    { label: 'Lit', value: 'lit' },
    { label: 'Plain', value: 'plain' },
];
const densities = [
    { label: 'Comfortable', value: 'comfortable' },
    { label: 'Compact', value: 'compact' },
];
</script>

<template>
    <SettingsSection title="Appearance" about="How the app looks on this device. Changes apply right away.">
        <SettingRow label="Theme and colour" stacked><ThemePicker /></SettingRow>
        <SettingRow label="Background" help="Lit lets some of your colour into the ground behind the pages." label-id="set-ground">
            <UiSegment :model-value="ui.ground" :options="grounds" aria-labelledby="set-ground" @update:model-value="ui.setGround" />
        </SettingRow>
        <SettingRow label="Density" help="Compact fits more messages and rows on the screen." label-id="set-density">
            <UiSegment :model-value="ui.density" :options="densities" aria-labelledby="set-density" @update:model-value="ui.setDensity" />
        </SettingRow>
        <SettingRow label="Reduce motion" help="Turn off transitions and animations." for="set-motion-input" label-id="set-motion">
            <ToggleSwitch input-id="set-motion-input" aria-labelledby="set-motion" :model-value="ui.reduceMotion" @update:model-value="ui.setReduceMotion" />
        </SettingRow>
    </SettingsSection>
</template>
