<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import {
    ai,
    aiEngineLabel,
    initAiCapabilities,
    prepareModel,
    redownloadLocalModel,
    removeDownloadedLocalModel,
} from '@/ai';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { ASSISTANT } from '@/lib/assistant';
import AssetSettings from '@/components/AssetSettings.vue';
import RecruitmentSettings from '@/components/RecruitmentSettings.vue';
import SupplySettings from '@/components/SupplySettings.vue';
import FeedSettings from '@/components/FeedSettings.vue';
import FeatureSettings from '@/components/FeatureSettings.vue';
import PaperDetails from '@/components/PaperDetails.vue';
import HrSettings from '@/components/HrSettings.vue';
import AssistantSettings from '@/components/AssistantSettings.vue';
import AttendanceSettings from '@/components/AttendanceSettings.vue';
import LeaveSettings from '@/components/LeaveSettings.vue';
import PayrollSettings from '@/components/PayrollSettings.vue';
import QrCode from '@/components/QrCode.vue';
import StorageSettings from '@/components/StorageSettings.vue';
import { companyAddress } from '@/lib/phoneApp';
import { RINGTONES, previewRingtone } from '@/lib/ringtone';
import { disablePush, ensurePush } from '@/push';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { minutesLabel, timeAgo } from '@/time';

const auth = useAuthStore();
const office = useOfficeStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();

const pageEl = ref(null);
const origin = window.location.origin;
const busy = ref(false);
const avatarBusy = ref(false);
const receiptsBusy = ref(false);
const avatarInput = ref(null);
const logoBusy = ref(false);
const logoInput = ref(null);
const aiBusy = ref(false);
const deleteOpen = ref(false);
const deletePassword = ref('');
const deleting = ref(false);
const zones = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['UTC', 'Asia/Dubai', 'Europe/London', 'America/New_York'];
const form = reactive({
    name: '',
    title: '',
    status_emoji: '',
    status_text: '',
    timezone: 'UTC',
});

/** A company that does not use something has no section for it. It is turned on under Features, whose links open one that is off. */
const uses = (key) => () => Boolean(office.workspace?.[key]?.enabled) || route.hash === `#${key}`;
/* One section shows at a time. The hash names it, so a refresh or a shared link opens the same one. */
const allSections = [
    { id: 'profile', label: 'Profile', icon: 'pi pi-user' },
    { id: 'appearance', label: 'Appearance', icon: 'pi pi-palette' },
    { id: 'notifications', label: 'Notifications', icon: 'pi pi-bell' },
    { id: 'ai', label: 'On-device AI', icon: 'pi pi-microchip-ai' },
    { id: 'workspace', label: 'Workspace', icon: 'pi pi-building' },
    { id: 'features', label: 'Features', icon: 'pi pi-th-large', shown: () => office.manages || ['hr.setup', 'payroll.setup', 'assets.setup', 'supplies.setup', 'recruitment.setup', 'feed.setup'].some((key) => office.can(key)) },
    { id: 'hr', label: 'HR', icon: 'pi pi-briefcase', needs: 'hr.setup', shown: uses('hr') },
    { id: 'attendance', label: 'Attendance', icon: 'pi pi-stopwatch', needs: 'attendance.setup' },
    { id: 'leave', label: 'Leave', icon: 'pi pi-calendar-minus', needs: 'leave.manage' },
    { id: 'payroll', label: 'Payroll', icon: 'pi pi-wallet', needs: 'payroll.setup', shown: uses('payroll') },
    { id: 'assets', label: 'Assets', icon: 'pi pi-box', needs: 'assets.setup', shown: uses('assets') },
    { id: 'supplies', label: 'Supplies', icon: 'pi pi-shopping-bag', needs: 'supplies.setup', shown: uses('supplies') },
    { id: 'recruitment', label: 'Recruitment', icon: 'pi pi-user-plus', needs: 'recruitment.setup', shown: uses('recruitment') },
    { id: 'feed', label: 'Feed', icon: 'pi pi-images', needs: 'feed.setup', shown: uses('feed') },
    // Its set-up is for the owner and admins. Its button is for everyone, once it is on.
    { id: 'assistant', label: ASSISTANT, icon: 'tock-icon', shown: () => office.manages || Boolean(office.workspace?.assistant?.enabled) },
    { id: 'storage', label: 'Storage', icon: 'pi pi-database', owner: true },
    { id: 'account', label: 'Account', icon: 'pi pi-shield' },
];
const sections = computed(() => allSections.filter((item) => (!item.needs || office.can(item.needs)) && (!item.owner || office.isOwner) && (!item.shown || item.shown())));
const current = computed(() => sections.value.find((item) => `#${item.id}` === route.hash) || sections.value[0]);

watch(() => current.value.id, () => pageEl.value?.scrollTo({ top: 0 }));

const themeOptions = [
    { label: 'Light', value: 'light', icon: 'pi pi-sun', tones: ['light'] },
    { label: 'Dark', value: 'dark', icon: 'pi pi-moon', tones: ['dark'] },
    { label: 'System', value: 'system', icon: 'pi pi-desktop', tones: ['light', 'dark'] },
];
const densityOptions = [
    { label: 'Comfortable', value: 'comfortable' },
    { label: 'Compact', value: 'compact' },
];
const statusPresets = [
    { emoji: '🎯', text: 'Heads down' },
    { emoji: '📅', text: 'In a meeting' },
    { emoji: '☕', text: 'Coffee break' },
    { emoji: '🌴', text: 'On leave' },
    { emoji: '🧠', text: 'Deep work' },
    { emoji: '💬', text: 'Available' },
];

const locale = Intl.DateTimeFormat().resolvedOptions().locale;
const roleLabel = computed(() => (office.workspace?.role || 'member').replace(/^\w/, (letter) => letter.toUpperCase()));
const roleWithArticle = computed(() => ({ owner: 'the owner', admin: 'an admin' }[office.workspace?.role] || 'a member'));
const archived = computed(() => office.workspace?.plan === 'archive');
/* The label of a local model ends with its size, which has its own line here. */
const aiEngineName = computed(() => aiEngineLabel().replace(/\s*\(.*\)$/, ''));
const aiStatusLabel = computed(() => {
    if (ai.engine === 'unavailable') {
        return 'Not supported here';
    }

    if (ai.modelState === 'ready') {
        return 'Ready';
    }

    if (ai.modelState === 'downloading') {
        return `Downloading ${ai.downloadPercent}%`;
    }

    return 'Not downloaded';
});
const aiCanDownload = computed(() => ai.engine === 'transformers-local' && ai.modelState === 'not-downloaded');
const aiCanDelete = computed(() => ai.engine === 'transformers-local' && (ai.modelState === 'ready' || ai.hasLocalCache));
const aiCanRedownload = computed(() => ai.engine === 'transformers-local' && ai.modelState === 'ready');
const ablyKey = ref('');
const ablyBusy = ref(false);
const ablyTesting = ref(false);
const realtimeMode = computed(() => office.workspace?.realtime?.mode || 'polling');
const realtimeLabel = computed(() => ({
    workspace: 'Your Ably app',
    server: 'Server Ably key',
    polling: 'Polling (no Ably key)',
}[realtimeMode.value] || 'Polling (no Ably key)'));
const realtimeTagLabel = computed(() => ({
    workspace: 'Own key',
    server: 'Server key',
    polling: 'Polling',
}[realtimeMode.value] || 'Polling'));
const realtimeTagSeverity = computed(() => ({
    workspace: 'success',
    server: 'secondary',
    polling: 'warn',
}[realtimeMode.value] || 'warn'));

onMounted(async () => {
    try {
        await initAiCapabilities();
    } catch {
        /* the section just reports "not supported" */
    }
});

async function downloadAiModel() {
    if (aiBusy.value) {
        return;
    }

    aiBusy.value = true;
    const downloading = ai.modelState !== 'ready';
    const stop = downloading
        ? toast.followPercent('ai-model', 'Downloading model', () => ai.downloadPercent)
        : null;

    try {
        await prepareModel();
        stop?.();
        if (downloading) {
            toast.finish('ai-model', {
                summary: 'Offline AI ready',
                detail: 'The model is cached on this device. Future sessions reuse it.',
                life: 3200,
            });
        } else {
            toast.add({
                severity: 'success',
                summary: 'Offline AI ready',
                detail: 'The model is cached on this device. Future sessions reuse it.',
                life: 3200,
            });
        }
    } catch (error) {
        stop?.();
        const failed = {
            severity: 'warn',
            summary: 'Offline AI',
            detail: errorText(error, 'Could not start the offline AI model on this device.'),
            life: 4600,
        };
        if (downloading) {
            toast.finish('ai-model', failed);
        } else {
            toast.add(failed);
        }
    } finally {
        aiBusy.value = false;
    }
}

function deleteAiModel() {
    confirm.require({
        message: 'Delete the downloaded offline AI model from this device? Your messages are untouched, and you can download it again later.',
        header: 'Delete downloaded model',
        icon: 'pi pi-trash',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            await removeDownloadedLocalModel();
            toast.add({ severity: 'success', summary: 'Model deleted', detail: 'Disk space is free again.', life: 2600 });
        },
    });
}

function redownloadAiModel() {
    confirm.require({
        message: 'Delete the downloaded model and download the fastest one for this browser? The model downloads again, once.',
        header: 'Re-download offline AI',
        icon: 'pi pi-refresh',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        acceptProps: { label: 'Re-download', severity: 'primary' },
        accept: async () => {
            aiBusy.value = true;
            const stop = toast.followPercent('ai-model', 'Downloading model', () => ai.downloadPercent);

            try {
                await redownloadLocalModel();
                stop();
                toast.finish('ai-model', {
                    summary: 'Offline AI ready',
                    detail: 'The fastest model for this browser is cached on this device.',
                    life: 3200,
                });
            } catch (error) {
                stop();
                toast.finish('ai-model', {
                    severity: 'warn',
                    summary: 'Offline AI',
                    detail: errorText(error, 'Could not start the offline AI model on this device.'),
                    life: 4600,
                });
            } finally {
                aiBusy.value = false;
            }
        },
    });
}

function savedProfile() {
    return {
        name: auth.user?.name || '',
        title: auth.user?.title || '',
        status_emoji: auth.user?.status_emoji || '',
        status_text: auth.user?.status_text || '',
        timezone: auth.user?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    };
}

const profileDirty = computed(() => Object.entries(savedProfile()).some(([key, value]) => (form[key] || '') !== value));

function syncForm() {
    Object.assign(form, savedProfile());
}

watch(() => auth.user, syncForm, { immediate: true });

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
        icon: 'pi pi-times',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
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

async function saveProfile() {
    busy.value = true;
    try {
        await auth.updateProfile({ ...form });
        await office.refreshMembers();
        toast.add({ severity: 'success', summary: 'Profile saved', detail: 'Your teammates will see the update.', life: 2500 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Profile', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}

async function uploadAvatar(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) {
        return;
    }

    avatarBusy.value = true;
    try {
        await auth.updateAvatar(file);
        await office.refreshMembers();
        toast.add({
            severity: 'success',
            summary: 'Photo updated',
            detail: 'Your profile picture is saved.',
            person: auth.user,
            life: 2800,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Profile photo', detail: errorText(error), life: 3500 });
    } finally {
        avatarBusy.value = false;
    }
}

async function removeAvatar() {
    avatarBusy.value = true;
    try {
        await auth.removeAvatar();
        await office.refreshMembers();
        toast.add({ severity: 'success', summary: 'Photo removed', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Profile photo', detail: errorText(error), life: 3500 });
    } finally {
        avatarBusy.value = false;
    }
}

async function uploadLogo(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) {
        return;
    }

    logoBusy.value = true;
    try {
        await office.updateLogo(file);
        await auth.fetchMe();
        toast.add({
            severity: 'success',
            summary: 'Logo updated',
            detail: 'Company logo has been saved.',
            person: { name: office.workspace?.name, avatar_url: office.workspace?.logo_url },
            life: 2800,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Company logo', detail: errorText(error), life: 3500 });
    } finally {
        logoBusy.value = false;
    }
}

async function removeLogo() {
    logoBusy.value = true;
    try {
        await office.removeLogo();
        await auth.fetchMe();
        toast.add({ severity: 'success', summary: 'Logo removed', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Company logo', detail: errorText(error), life: 3500 });
    } finally {
        logoBusy.value = false;
    }
}

function isStatus(preset) {
    return form.status_emoji === preset.emoji && form.status_text === preset.text;
}

async function applyStatus(preset) {
    form.status_emoji = preset.emoji;
    form.status_text = preset.text;
    await saveProfile();
}

/** Applies right away: a switch about privacy must not wait for Save. */
async function setReadReceipts(on) {
    receiptsBusy.value = true;
    try {
        await auth.updateProfile({ read_receipts: on });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Read receipts', detail: errorText(error), life: 3500 });
    } finally {
        receiptsBusy.value = false;
    }
}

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

function leaveWorkspace() {
    confirm.require({
        message: 'Leave this workspace? You can only rejoin with an invite.',
        header: 'Leave workspace',
        icon: 'pi pi-sign-out',
        rejectProps: { label: 'Stay', severity: 'secondary', text: true },
        acceptProps: { label: 'Leave', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(`/workspaces/${office.slug}/members/${auth.user.id}`);
                await auth.fetchMe();
                router.push('/app');
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Leave workspace', detail: errorText(error), life: 3500 });
            }
        },
    });
}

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
    <div ref="pageEl" class="page settings-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Settings <span class="dot-sep">·</span> {{ current.label }}</p>
                <h1 class="display-title">Make SmackChat yours</h1>
            </div>
        </header>

        <div class="settings-frame">
            <div class="settings-layout">
                <nav class="settings-nav" aria-label="Settings sections">
                    <RouterLink
                        v-for="item in sections"
                        :key="item.id"
                        :to="{ query: route.query, hash: `#${item.id}` }"
                        replace
                        class="settings-link"
                        :class="{ active: item.id === current.id }"
                        :aria-current="item.id === current.id ? 'page' : undefined"
                    >
                        <i :class="item.icon" aria-hidden="true" />
                        <span>{{ item.label }}</span>
                        <em v-if="item.id === 'profile' && profileDirty" class="settings-unsaved" title="Unsaved changes"><span class="p-hidden-accessible">Unsaved changes</span></em>
                    </RouterLink>
                </nav>

                <div class="settings-body">
                    <form v-if="current.id === 'profile'" class="panel settings-card" @submit.prevent="saveProfile">
                        <header class="settings-card-head">
                            <div>
                                <h2>Profile</h2>
                                <p>How you show up to your teammates.</p>
                            </div>
                            <Tag :value="roleLabel" severity="secondary" />
                        </header>

                        <div class="settings-identity">
                            <span class="presence-avatar online">
                                <PersonAvatar :person="auth.user" :name="auth.user.name" size="xlarge" />
                            </span>
                            <div class="settings-identity-copy">
                                <strong>{{ form.name || auth.user.name }}</strong>
                                <span>{{ form.status_emoji }} {{ form.status_text || form.title || 'Available' }}</span>
                                <small>{{ auth.user.email }}</small>
                            </div>
                            <div class="settings-actions">
                                <input ref="avatarInput" type="file" :accept="`image/jpeg,image/png,image/webp,image/gif,${HEIC_ACCEPT}`" aria-label="Profile photo" hidden @change="uploadAvatar">
                                <Button label="Upload photo" icon="pi pi-image" size="small" severity="secondary" outlined :loading="avatarBusy" @click="avatarInput?.click()" />
                                <Button v-if="auth.user.avatar_url" label="Remove" aria-label="Remove photo" size="small" severity="secondary" text :disabled="avatarBusy" @click="removeAvatar" />
                            </div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy"><label for="set-name">Display name</label></div>
                            <div class="setting-control wide"><InputText id="set-name" v-model="form.name" autocomplete="name" fluid /></div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy"><label for="set-title">Role title</label></div>
                            <div class="setting-control wide"><InputText id="set-title" v-model="form.title" placeholder="e.g. Design lead" fluid /></div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <label for="set-timezone">Timezone</label>
                                <small>Yours, not the workspace's.</small>
                            </div>
                            <div class="setting-control wide"><Select v-model="form.timezone" label-id="set-timezone" aria-label="Timezone" :options="zones" filter reset-filter-on-hide fluid /></div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <label for="set-status">Status</label>
                                <small>Shown beside your name.</small>
                            </div>
                            <div class="setting-control wide status-fields">
                                <InputText v-model="form.status_emoji" class="status-emoji" maxlength="4" placeholder="🎯" aria-label="Status emoji" />
                                <InputText id="set-status" v-model="form.status_text" placeholder="What are you up to?" fluid />
                            </div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <label id="set-receipts" for="set-receipts-input">Read receipts</label>
                                <small>Let people see which of their messages you have seen. While this is off, you cannot see theirs either. Applies right away.</small>
                            </div>
                            <div class="setting-control">
                                <ToggleSwitch input-id="set-receipts-input" aria-labelledby="set-receipts" :model-value="auth.user.read_receipts" :disabled="receiptsBusy" @update:model-value="setReadReceipts" />
                            </div>
                        </div>

                        <div class="setting stacked">
                            <div class="setting-copy">
                                <strong id="set-quick">Quick status</strong>
                                <small>Pick one to set it right away.</small>
                            </div>
                            <div class="chip-row" role="group" aria-labelledby="set-quick">
                                <button
                                    v-for="preset in statusPresets"
                                    :key="preset.text"
                                    type="button"
                                    class="status-chip"
                                    :class="{ active: isStatus(preset) }"
                                    :aria-pressed="isStatus(preset)"
                                    :disabled="busy"
                                    @click="applyStatus(preset)"
                                >
                                    <span aria-hidden="true">{{ preset.emoji }}</span> {{ preset.text }}
                                </button>
                            </div>
                        </div>

                        <footer class="settings-card-foot">
                            <span role="status">{{ profileDirty ? 'You have unsaved changes.' : '' }}</span>
                            <Button type="submit" label="Save profile" icon="pi pi-check" :loading="busy" />
                        </footer>
                    </form>

                    <section v-else-if="current.id === 'appearance'" class="panel settings-card">
                        <header class="settings-card-head">
                            <div>
                                <h2>Appearance</h2>
                                <p>How the app looks on this device. Changes apply right away.</p>
                            </div>
                        </header>

                        <div class="setting stacked">
                            <div class="setting-copy"><strong id="set-theme">Theme</strong></div>
                            <div class="theme-options" role="group" aria-labelledby="set-theme">
                                <button
                                    v-for="option in themeOptions"
                                    :key="option.value"
                                    type="button"
                                    class="theme-card"
                                    :class="{ active: ui.theme === option.value }"
                                    :aria-pressed="ui.theme === option.value"
                                    @click="ui.setTheme(option.value)"
                                >
                                    <span class="theme-preview" aria-hidden="true">
                                        <span v-for="tone in option.tones" :key="tone" class="theme-mini" :class="tone"><i /><b /><b /></span>
                                    </span>
                                    <span class="theme-name">
                                        <i :class="option.icon" aria-hidden="true" /> {{ option.label }}
                                        <i v-if="ui.theme === option.value" class="pi pi-check theme-check" aria-hidden="true" />
                                    </span>
                                </button>
                            </div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <strong id="set-density">Message density</strong>
                                <small>Compact fits more messages on the screen.</small>
                            </div>
                            <div class="setting-control">
                                <SelectButton
                                    :model-value="ui.density"
                                    :options="densityOptions"
                                    option-label="label"
                                    option-value="value"
                                    :allow-empty="false"
                                    aria-labelledby="set-density"
                                    @update:model-value="ui.setDensity"
                                />
                            </div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <label id="set-motion" for="set-motion-input">Reduce motion</label>
                                <small>Turn off transitions and animated flourishes.</small>
                            </div>
                            <div class="setting-control">
                                <ToggleSwitch input-id="set-motion-input" aria-labelledby="set-motion" :model-value="ui.reduceMotion" @update:model-value="ui.setReduceMotion" />
                            </div>
                        </div>
                    </section>

                    <section v-else-if="current.id === 'notifications'" class="panel settings-card">
                        <header class="settings-card-head">
                            <div>
                                <h2>Notifications</h2>
                                <p>What reaches you on this device. Changes apply right away.</p>
                            </div>
                        </header>

                        <div class="setting">
                            <div class="setting-copy">
                                <label id="set-push" for="set-push-input">Notifications</label>
                                <small>Alert you for new messages and thread replies, including when SmackChat is closed.</small>
                            </div>
                            <div class="setting-control">
                                <ToggleSwitch input-id="set-push-input" aria-labelledby="set-push" :model-value="ui.preferences.desktopNotifications" @update:model-value="setNotifications" />
                            </div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <label id="set-sounds" for="set-sounds-input">Message sounds</label>
                                <small>A soft chime when a teammate messages you.</small>
                            </div>
                            <div class="setting-control">
                                <ToggleSwitch input-id="set-sounds-input" aria-labelledby="set-sounds" :model-value="ui.preferences.messageSounds" @update:model-value="ui.setPreference('messageSounds', $event)" />
                            </div>
                        </div>

                        <div class="setting">
                            <div class="setting-copy">
                                <strong id="set-ringtone">Ringtone</strong>
                                <small>What you hear when someone calls you. Pick one to listen.</small>
                            </div>
                            <div class="setting-control">
                                <SelectButton
                                    :model-value="ui.preferences.ringtone"
                                    :options="RINGTONES"
                                    option-label="label"
                                    option-value="value"
                                    :allow-empty="false"
                                    aria-labelledby="set-ringtone"
                                    @update:model-value="chooseRingtone"
                                />
                                <Button
                                    icon="pi pi-play"
                                    severity="secondary"
                                    text
                                    rounded
                                    aria-label="Play the ringtone"
                                    v-tooltip.top="'Play'"
                                    @click="previewRingtone(ui.preferences.ringtone)"
                                />
                            </div>
                        </div>
                    </section>

                    <AttendanceSettings v-else-if="current.id === 'attendance'" />

                    <LeaveSettings v-else-if="current.id === 'leave'" />

                    <PayrollSettings v-else-if="current.id === 'payroll'" />

                    <FeatureSettings v-else-if="current.id === 'features'" />

                    <HrSettings v-else-if="current.id === 'hr'" />

                    <AssetSettings v-else-if="current.id === 'assets'" />

                    <SupplySettings v-else-if="current.id === 'supplies'" />
                    <RecruitmentSettings v-else-if="current.id === 'recruitment'" />
                    <FeedSettings v-else-if="current.id === 'feed'" />

                    <AssistantSettings v-else-if="current.id === 'assistant'" />

                    <StorageSettings v-else-if="current.id === 'storage'" />

                    <section v-else-if="current.id === 'ai'" class="panel settings-card">
                        <header class="settings-card-head">
                            <div>
                                <h2>On-device AI</h2>
                                <p>Rewrites, drafts, summaries, and Ask AI run inside this browser tab.</p>
                            </div>
                            <Tag :value="aiStatusLabel" :severity="ai.modelState === 'ready' ? 'success' : 'secondary'" />
                        </header>

                        <dl class="settings-facts">
                            <div><dt>Engine</dt><dd>{{ aiEngineName }}</dd></div>
                            <div v-if="ai.engine === 'transformers-local'"><dt>Model size</dt><dd>{{ ai.modelSizeHint }}</dd></div>
                            <div><dt>Data leaving your device</dt><dd>None</dd></div>
                        </dl>

                        <div v-if="ai.modelState === 'downloading'" class="ai-download-row">
                            <div class="ai-download-copy">
                                <i class="pi pi-cloud-download" aria-hidden="true" />
                                <span>{{ ai.downloadLabel }}</span>
                            </div>
                            <ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" aria-label="Model download" />
                        </div>

                        <p v-if="ai.engine === 'gemini-nano' && ai.modelState === 'not-downloaded'" class="fine">
                            SmackChat offers to download Chrome's model the first time you use an AI tool in a chat.
                        </p>

                        <div v-if="aiCanDownload" class="setting">
                            <div class="setting-copy">
                                <strong>Offline model</strong>
                                <small>Downloads once and stays in this browser.</small>
                            </div>
                            <div class="setting-control">
                                <Button label="Download offline AI" icon="pi pi-download" size="small" :loading="aiBusy" @click="downloadAiModel" />
                            </div>
                        </div>

                        <div v-if="aiCanRedownload" class="setting">
                            <div class="setting-copy">
                                <strong>Start fresh</strong>
                                <small>Deletes the model, then downloads the fastest one this browser can run.</small>
                            </div>
                            <div class="setting-control">
                                <Button label="Delete and re-download" icon="pi pi-refresh" severity="secondary" outlined size="small" :disabled="aiBusy" @click="redownloadAiModel" />
                            </div>
                        </div>

                        <div v-if="aiCanDelete" class="setting">
                            <div class="setting-copy">
                                <strong>Free up space</strong>
                                <small>Removes the model from this device. You can download it again later.</small>
                            </div>
                            <div class="setting-control">
                                <Button label="Delete downloaded model" icon="pi pi-trash" severity="danger" outlined size="small" :disabled="aiBusy" @click="deleteAiModel" />
                            </div>
                        </div>

                        <p class="settings-note">
                            <i class="pi pi-lock" aria-hidden="true" />
                            <span>
                                Message text is end-to-end encrypted and is never sent to the server for the model to read.
                                When you ask AI to draft a message it is posted, and a clock change runs immediately.
                            </span>
                        </p>
                    </section>

                    <template v-else-if="current.id === 'workspace'">
                        <section class="panel settings-card">
                            <header class="settings-card-head">
                                <div>
                                    <h2>Workspace</h2>
                                    <p>{{ office.can('workspace.manage') ? 'The office everyone here shares.' : 'The office you share. Owners and admins manage it.' }}</p>
                                </div>
                                <Tag :value="archived ? 'Forever archive' : `${office.workspace.retention_days}-day history`" :severity="archived ? 'success' : 'secondary'" />
                            </header>

                            <div class="settings-identity">
                                <Avatar
                                    :image="office.workspace.logo_url || undefined"
                                    :label="!office.workspace.logo_url ? office.workspace.name.slice(0, 1) : undefined"
                                    shape="circle"
                                    size="xlarge"
                                    class="ws-mark"
                                />
                                <div class="settings-identity-copy">
                                    <strong>{{ office.workspace.name }}</strong>
                                    <small>You are {{ roleWithArticle }} · {{ office.workspace.seats }} seats · {{ office.workspace.timezone }}</small>
                                </div>
                                <div v-if="office.can('workspace.manage')" class="settings-actions">
                                    <input ref="logoInput" type="file" :accept="`image/jpeg,image/png,image/webp,image/gif,${HEIC_ACCEPT}`" aria-label="Company logo" hidden @change="uploadLogo">
                                    <Button label="Upload company logo" icon="pi pi-image" size="small" severity="secondary" outlined :loading="logoBusy" @click="logoInput?.click()" />
                                    <Button v-if="office.workspace.logo_url" label="Remove" aria-label="Remove company logo" size="small" severity="secondary" text :disabled="logoBusy" @click="removeLogo" />
                                </div>
                            </div>

                            <dl class="settings-facts">
                                <div><dt>Office hours</dt><dd>{{ office.workspace.work_start }}–{{ office.workspace.work_end }}<template v-if="office.workspace.hours_name"> ({{ office.workspace.hours_name }})</template></dd></div>
                                <div><dt>Working days</dt><dd>{{ office.workspace.work_days?.length || 5 }} days a week</dd></div>
                                <div><dt>Expected day</dt><dd>{{ minutesLabel(office.workspace.standard_day_minutes || 480) }}</dd></div>
                                <div><dt>Break allowance</dt><dd>{{ office.workspace.break_allowance_minutes ? minutesLabel(office.workspace.break_allowance_minutes) : 'None' }}</dd></div>
                                <div><dt>History</dt><dd>{{ archived ? 'Kept forever' : `${office.workspace.retention_days} days` }}</dd></div>
                                <div><dt>Calls</dt><dd>{{ !office.workspace.calls?.channels ? 'In direct messages' : archived ? `Groups up to ${office.workspace.calls.limit}` : 'One to one (free)' }}</dd></div>
                            </dl>

                            <footer class="settings-card-foot links">
                                <Button label="Schedule" icon="pi pi-calendar" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/hours`)" />
                                <Button label="People" icon="pi pi-users" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/members`)" />
                                <Button v-if="office.manages" label="Plans" icon="pi pi-sparkles" severity="secondary" outlined size="small" @click="router.push(`/w/${office.slug}/billing`)" />
                            </footer>
                        </section>

                        <PaperDetails v-if="office.can('workspace.manage')" />

                        <section class="panel settings-card">
                            <header class="settings-card-head">
                                <div>
                                    <h2>Phone app</h2>
                                    <p>Connect the SmackChat app to this company. Each phone scans the code once.</p>
                                </div>
                            </header>

                            <div class="phone-app">
                                <QrCode :value="companyAddress(origin)" label="QR code that connects the SmackChat app to this company" />
                                <div>
                                    <ol>
                                        <li>Open the SmackChat app and choose <strong>Scan QR code</strong>.</li>
                                        <li>Scan this code, or type <strong>{{ origin }}</strong>.</li>
                                        <li>Sign in with your own email and password.</li>
                                    </ol>
                                    <p class="fine">The code only holds this address, so everyone can use the same one. Someone who has no account yet needs an invite.</p>
                                </div>
                            </div>
                        </section>

                        <section class="panel settings-card">
                            <header class="settings-card-head">
                                <div>
                                    <h2>Live delivery</h2>
                                    <p>How messages and calls arrive. If the live connection drops, chat falls back to polling and keeps working.</p>
                                </div>
                                <Tag :value="realtimeTagLabel" :severity="realtimeTagSeverity" />
                            </header>

                            <dl class="settings-facts">
                                <div><dt>Messages and calls</dt><dd>{{ realtimeLabel }}</dd></div>
                                <div v-if="office.workspace.realtime?.masked"><dt>Workspace key</dt><dd>{{ office.workspace.realtime.masked }}</dd></div>
                            </dl>

                            <form v-if="office.isOwner" class="setting stacked" @submit.prevent="saveAblyKey">
                                <div class="setting-copy">
                                    <label for="set-ably">Your own Ably key</label>
                                    <small id="set-ably-help">
                                        Stored encrypted, never shown again, and only used to mint short-lived tokens for people in this
                                        workspace. Without one, the server key is used, or polling when there is none.
                                    </small>
                                </div>
                                <Password
                                    v-model="ablyKey"
                                    input-id="set-ably"
                                    :input-props="{ autocomplete: 'off', 'aria-describedby': 'set-ably-help' }"
                                    toggle-mask
                                    :feedback="false"
                                    placeholder="appId.keyId:secret"
                                    fluid
                                />
                                <div class="settings-actions">
                                    <Button type="submit" label="Save key" icon="pi pi-check" size="small" :loading="ablyBusy" :disabled="!ablyKey.trim()" />
                                    <Button label="Test connection" icon="pi pi-bolt" severity="secondary" outlined size="small" :loading="ablyTesting" v-tooltip.top="'Checks the saved key'" @click="testRealtime" />
                                    <Button v-if="office.workspace.realtime?.custom" label="Remove key" icon="pi pi-trash" severity="danger" text size="small" @click="removeAblyKey" />
                                </div>
                            </form>
                            <p v-else class="fine">Only the workspace owner can change the Ably key.</p>
                        </section>

                        <section v-if="!office.isOwner" class="panel settings-card danger">
                            <div class="setting">
                                <div class="setting-copy">
                                    <h2>Leave this workspace</h2>
                                    <small>Your messages stay. You lose access until you are invited again.</small>
                                </div>
                                <div class="setting-control">
                                    <Button label="Leave" icon="pi pi-sign-out" severity="danger" outlined size="small" @click="leaveWorkspace" />
                                </div>
                            </div>
                        </section>
                        <p v-else class="fine settings-aside">The owner stays with the workspace. Transfer ownership is not available yet.</p>
                    </template>

                    <template v-else>
                        <section class="panel settings-card">
                            <header class="settings-card-head">
                                <div>
                                    <h2>Account</h2>
                                    <p>Your sign-in and the data that belongs to you.</p>
                                </div>
                            </header>

                            <dl class="settings-facts account-facts">
                                <div><dt>Email</dt><dd>{{ auth.user.email }}</dd></div>
                                <div><dt>Workspaces</dt><dd>{{ auth.user.workspaces?.length || 1 }}</dd></div>
                                <div><dt>Last seen</dt><dd>{{ auth.user.last_seen_at ? timeAgo(auth.user.last_seen_at) : 'Just now' }}</dd></div>
                                <div><dt>Locale</dt><dd>{{ locale }}</dd></div>
                            </dl>

                            <div class="setting">
                                <div class="setting-copy">
                                    <strong>Your data</strong>
                                    <small>Your profile, messages, and attendance in one JSON file.</small>
                                </div>
                                <div class="setting-control">
                                    <Button label="Download my data" icon="pi pi-download" severity="secondary" outlined size="small" @click="downloadMyData" />
                                </div>
                            </div>

                            <div class="setting">
                                <div class="setting-copy">
                                    <strong>Command palette</strong>
                                    <small>Search messages and people, or jump to any page.</small>
                                </div>
                                <div class="setting-control">
                                    <Button label="Open command palette" icon="pi pi-search" severity="secondary" outlined size="small" @click="ui.openCommand()" />
                                </div>
                            </div>

                            <p class="settings-note">
                                <i class="pi pi-lock" aria-hidden="true" />
                                <span>
                                    Message text is encrypted on this device before it is sent. The server stores and delivers the
                                    ciphertext, and only devices in the conversation can read it. The history window is controlled by
                                    the workspace plan.
                                </span>
                            </p>
                        </section>

                        <section class="panel settings-card danger">
                            <div class="setting">
                                <div class="setting-copy">
                                    <h2>Delete account</h2>
                                    <small>Removes your profile and signs you out everywhere. This cannot be undone.</small>
                                </div>
                                <div class="setting-control">
                                    <Button label="Delete account" icon="pi pi-trash" severity="danger" outlined size="small" @click="deleteOpen = true" />
                                </div>
                            </div>
                        </section>
                    </template>
                </div>
            </div>
        </div>

        <Dialog v-model:visible="deleteOpen" modal header="Delete account" :style="{ width: 'min(92vw, 440px)' }">
            <form id="delete-account" class="form-stack" @submit.prevent="deleteAccount">
                <p>
                    This removes your profile and signs you out everywhere. Workspaces where you are the only member are deleted.
                    Messages you sent stay in their conversations without your name.
                </p>
                <div class="field">
                    <label for="delete-password">Confirm with your password</label>
                    <Password v-model="deletePassword" input-id="delete-password" :input-props="{ autocomplete: 'current-password' }" toggle-mask :feedback="false" placeholder="Current password" fluid />
                </div>
            </form>
            <template #footer>
                <Button label="Cancel" text severity="secondary" @click="deleteOpen = false" />
                <Button type="submit" form="delete-account" label="Delete account" severity="danger" :loading="deleting" :disabled="!deletePassword" />
            </template>
        </Dialog>
    </div>
</template>
