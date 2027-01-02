<script setup>
/** What reaches someone on this device. Everything here applies right away. */
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { RINGTONES, previewRingtone } from '@/lib/ringtone';
import { disablePush, ensurePush } from '@/push';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

const ui = useUiStore();
const toast = useToast();

function chooseRingtone(tone) {
    ui.setPreference('ringtone', tone);
    previewRingtone(tone);
}

async function setNotifications(enabled) {
    if (!enabled) {
        ui.setPreference('desktopNotifications', false);
        await disablePush();
        return;
    }

    if (!('Notification' in window) || !('serviceWorker' in navigator)) {
        toast.add({ severity: 'warn', summary: 'Not supported', detail: 'This browser cannot show notifications.', life: 3000 });
        return;
    }

    const ready = await ensurePush({ prompt: true });
    ui.setPreference('desktopNotifications', ready);

    if (!ready) {
        toast.add({
            severity: 'warn',
            summary: 'Notifications are off',
            detail: 'Allow notifications for SmackChat. Installed apps also need that permission to alert you in the background.',
            life: 4200,
        });
    }
}
</script>

<template>
    <SettingsSection title="Notifications" about="What reaches you on this device. Changes apply right away.">
        <SettingRow label="Notifications" help="Alert you for new messages and thread replies, including when SmackChat is closed." for="set-push-input" label-id="set-push">
            <ToggleSwitch input-id="set-push-input" aria-labelledby="set-push" :model-value="ui.preferences.desktopNotifications" @update:model-value="setNotifications" />
        </SettingRow>
        <SettingRow label="Message sounds" help="A short sound when someone messages you." for="set-sounds-input" label-id="set-sounds">
            <ToggleSwitch input-id="set-sounds-input" aria-labelledby="set-sounds" :model-value="ui.preferences.messageSounds" @update:model-value="ui.setPreference('messageSounds', $event)" />
        </SettingRow>
        <SettingRow label="Ringtone" help="What you hear when someone calls you. Pick one to listen." label-id="set-ringtone">
            <UiSegment :model-value="ui.preferences.ringtone" :options="RINGTONES" aria-labelledby="set-ringtone" @update:model-value="chooseRingtone" />
            <Button icon="pi pi-play" severity="secondary" text aria-label="Play the ringtone" v-tooltip.top="'Play'" @click="previewRingtone(ui.preferences.ringtone)" />
        </SettingRow>
    </SettingsSection>
</template>
