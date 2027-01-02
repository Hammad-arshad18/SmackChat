<script setup>
/** How messages and calls arrive, and the company's own Ably key, which only the owner changes. */
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import UiState from '@/components/ui/UiState.vue';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const ablyKey = ref('');
const ablyBusy = ref(false);
const ablyTesting = ref(false);
const mode = computed(() => ({
    workspace: { label: 'Live, with your own Ably key', tone: 'in' },
    server: { label: 'Live, with the key of this server', tone: 'in' },
}[office.workspace?.realtime?.mode] || { label: 'Checking for news every few seconds', tone: 'warn' }));

async function saveAblyKey() {
    if (ablyBusy.value || !ablyKey.value.trim()) {
        return;
    }

    ablyBusy.value = true;

    try {
        const { data } = await api.put(`/workspaces/${office.slug}/realtime`, {
            ably_key: ablyKey.value.trim(),
        });
        office.workspace = { ...office.workspace, realtime: data.realtime };
        ablyKey.value = '';
        office.reconnectRealtime();
        toast.add({
            severity: 'success',
            summary: 'Realtime key saved',
            detail: 'This workspace now uses its own Ably app. Teammates pick it up when they reload.',
            life: 4600,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Ably key', detail: errorText(error, 'Could not save that key.'), life: 4200 });
    } finally {
        ablyBusy.value = false;
    }
}

function removeAblyKey() {
    confirm.require({
        message: 'Go back to the server Ably key? Live messages keep working, but the workspace stops using its own Ably app.',
        header: 'Remove workspace Ably key',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Remove', severity: 'danger' },
        accept: async () => {
            try {
                const { data } = await api.delete(`/workspaces/${office.slug}/realtime`);
                office.workspace = { ...office.workspace, realtime: data.realtime };
                office.reconnectRealtime();
                toast.add({ severity: 'success', summary: 'Key removed', life: 2600 });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Ably key', detail: errorText(error), life: 4000 });
            }
        },
    });
}

async function testRealtime() {
    if (ablyTesting.value) {
        return;
    }

    ablyTesting.value = true;

    try {
        const { data } = await api.get('/realtime/token', { params: { workspace: office.slug } });

        if (data.enabled && data.token) {
            toast.add({
                severity: 'success',
                summary: 'Realtime is live',
                detail: data.source === 'workspace' ? 'Ably accepted the workspace key.' : 'Ably accepted the server key.',
                life: 3600,
            });
        } else {
            toast.add({
                severity: 'warn',
                summary: 'No live connection',
                detail: 'Ably did not return a token. Chat still works by polling. Check the key format appId.keyId:secret.',
                life: 5200,
            });
        }
    } catch (error) {
        toast.add({ severity: 'warn', summary: 'Realtime test', detail: errorText(error), life: 4200 });
    } finally {
        ablyTesting.value = false;
    }
}
</script>

<template>
    <SettingsSection title="Live delivery" about="How messages and calls arrive. If the live connection drops, chat keeps checking by itself and goes on working.">
        <SettingRow label="Messages and calls"><UiState :tone="mode.tone">{{ mode.label }}</UiState></SettingRow>
        <SettingRow v-if="office.workspace.realtime?.masked" label="Workspace key"><span class="code">{{ office.workspace.realtime.masked }}</span></SettingRow>
        <form v-if="office.isOwner" @submit.prevent="saveAblyKey">
            <SettingRow
                label="Your own Ably key"
                help="Stored encrypted, never shown again, and only used to make short-lived passes for people in this workspace. Without one the key of this server is used, or none when there is none."
                for="set-ably"
                help-id="set-ably-help"
                stacked
            >
                <Password v-model="ablyKey" input-id="set-ably" :input-props="{ autocomplete: 'off', 'aria-describedby': 'set-ably-help' }" toggle-mask :feedback="false" placeholder="appId.keyId:secret" fluid />
                <div class="does">
                    <Button type="submit" label="Save key" size="small" :severity="ablyKey.trim() ? undefined : 'secondary'" :loading="ablyBusy" :disabled="!ablyKey.trim()" />
                    <Button label="Test connection" severity="secondary" size="small" :loading="ablyTesting" v-tooltip.top="'Checks the saved key'" @click="testRealtime" />
                    <Button v-if="office.workspace.realtime?.custom" label="Remove key" severity="danger" text size="small" @click="removeAblyKey" />
                </div>
            </SettingRow>
        </form>
        <SettingRow v-else label="Ably key" help="Only the owner of the workspace can change it." />
    </SettingsSection>
</template>

<style scoped>
.does {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
</style>
