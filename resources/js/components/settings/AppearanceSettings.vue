<script setup>
/** How the app looks on this device. Everything here applies right away. */
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { useUiStore } from '@/stores/ui';

const ui = useUiStore();
const themes = [
    { label: 'Light', value: 'light', looks: ['app-light'] },
    { label: 'Dark', value: 'dark', looks: ['app-dark'] },
    { label: 'Same as the device', value: 'system', looks: ['app-light', 'app-dark'] },
];
const densities = [
    { label: 'Comfortable', value: 'comfortable' },
    { label: 'Compact', value: 'compact' },
];
</script>

<template>
    <SettingsSection title="Appearance" about="How the app looks on this device. Changes apply right away.">
        <SettingRow label="Theme" label-id="set-theme" stacked>
            <div class="themes" role="group" aria-labelledby="set-theme">
                <button v-for="theme in themes" :key="theme.value" type="button" class="theme" :aria-pressed="ui.theme === theme.value" @click="ui.setTheme(theme.value)">
                    <!-- The app in small. Each half takes its colours from the theme it shows. -->
                    <span class="screen" aria-hidden="true"><span v-for="look in theme.looks" :key="look" class="look" :class="look"><i><b /><b /><b /></i><u><s /><b /><b /><b /></u></span></span>
                    <span>{{ theme.label }}</span>
                </button>
            </div>
        </SettingRow>
        <SettingRow label="Density" help="Compact fits more messages and rows on the screen." label-id="set-density">
            <UiSegment :model-value="ui.density" :options="densities" aria-labelledby="set-density" @update:model-value="ui.setDensity" />
        </SettingRow>
        <SettingRow label="Reduce motion" help="Turn off transitions and animations." for="set-motion-input" label-id="set-motion">
            <ToggleSwitch input-id="set-motion-input" aria-labelledby="set-motion" :model-value="ui.reduceMotion" @update:model-value="ui.setReduceMotion" />
        </SettingRow>
    </SettingsSection>
</template>

<style scoped>
.themes {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
}

.theme {
    display: grid;
    gap: 7px;
    min-width: 0;
    padding: 0;
    border: 0;
    background: none;
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.theme[aria-pressed="true"] {
    color: var(--ink);
    font-weight: 600;
}

.screen {
    position: relative;
    display: block;
    height: 104px;
    overflow: hidden;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-md);
}

.theme:hover .screen { border-color: var(--faint); }

.theme[aria-pressed="true"] .screen {
    border-color: var(--primary);
    box-shadow: 0 0 0 1px var(--primary);
}

.look {
    position: absolute;
    inset: 0;
    display: flex;
    background: var(--canvas);
}

.look + .look { clip-path: inset(0 0 0 50%); }

.look i,
.look u {
    display: grid;
    align-content: start;
    gap: 7px;
    padding: 12px 10px;
}

.look i {
    width: 30%;
    border-right: 1px solid var(--line);
    background: var(--side);
}

.look u { flex: 1; text-decoration: none; }

.look b {
    height: 5px;
    border-radius: 2px;
    background: var(--surface-4);
}

.look s {
    width: 26px;
    height: 9px;
    margin-left: auto;
    border-radius: 2px;
    background: var(--primary);
}
</style>
