<script setup>
/** The person's own sign-in and data, and deleting the account. */
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { useAuthStore } from '@/stores/auth';
import { useUiStore } from '@/stores/ui';
import { timeAgo } from '@/time';
import { useToast } from '@/toast';

const auth = useAuthStore();
const ui = useUiStore();
const router = useRouter();
const toast = useToast();
const deleteOpen = ref(false);
const deletePassword = ref('');
const deleting = ref(false);
const facts = computed(() => [
    { label: 'Email', value: auth.user.email },
    { label: 'Workspaces', value: auth.user.workspaces?.length || 1 },
    { label: 'Last seen', value: auth.user.last_seen_at ? timeAgo(auth.user.last_seen_at) : 'Just now' },
    { label: 'Language and region', value: Intl.DateTimeFormat().resolvedOptions().locale },
]);

async function downloadMyData() {
    try {
        const response = await api.get('/me/export', { responseType: 'blob' });
        const url = URL.createObjectURL(response.data);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'smackchat-export.json';
        link.rel = 'noreferrer';
        link.click();
        URL.revokeObjectURL(url);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Export failed', detail: errorText(error, 'Could not build your export.'), life: 3500 });
    }
}

async function deleteAccount() {
    if (!deletePassword.value) {
        return;
    }

    deleting.value = true;
    try {
        await api.delete('/me', { data: { password: deletePassword.value } });
        deleteOpen.value = false;
        deletePassword.value = '';
        try {
            await auth.logout();
        } catch {
            /* the session is already gone */
        }
        auth.user = null;
        router.push('/login');
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Not deleted', detail: errorText(error, 'Could not delete the account.'), life: 4000 });
    } finally {
        deleting.value = false;
    }
}
</script>

<template>
    <div class="parts">
        <SettingsSection title="Account" about="Your sign-in and the data that belongs to you.">
            <UiFacts :items="facts" />
            <SettingRow label="Your data" help="Your profile, messages and attendance in one JSON file.">
                <Button label="Download my data" severity="secondary" size="small" @click="downloadMyData" />
            </SettingRow>
            <SettingRow label="Command palette" help="Search messages and people, or go to any page.">
                <Button label="Open command palette" severity="secondary" size="small" @click="ui.openCommand()" />
            </SettingRow>
            <SettingRow
                label="Encryption"
                help="Message text is encrypted on this device before it is sent. The server stores and delivers it without being able to read it: only devices in the conversation can. How long history is kept depends on the plan of the workspace."
            />
        </SettingsSection>
        <SettingsSection title="Deleting">
            <SettingRow label="Delete account" help="Removes your profile and signs you out everywhere. This cannot be undone.">
                <Button label="Delete account" severity="danger" text size="small" @click="deleteOpen = true" />
            </SettingRow>
        </SettingsSection>

        <Dialog v-model:visible="deleteOpen" modal header="Delete account" :style="{ width: 'min(92vw, 440px)' }">
            <form id="delete-account" class="form-stack" @submit.prevent="deleteAccount">
                <p>
                    This removes your profile and signs you out everywhere. Workspaces where you are the only member are deleted.
                    Messages you sent stay in their conversations without your name.
                </p>
                <div class="field">
                    <label for="delete-password">Confirm with your password</label>
                    <Password v-model="deletePassword" input-id="delete-password" :input-props="{ autocomplete: 'current-password' }" toggle-mask :feedback="false" fluid />
                </div>
            </form>
            <template #footer>
                <Button label="Cancel" severity="secondary" @click="deleteOpen = false" />
                <Button type="submit" form="delete-account" label="Delete account" severity="danger" :loading="deleting" :disabled="!deletePassword" />
            </template>
        </Dialog>
    </div>
</template>
