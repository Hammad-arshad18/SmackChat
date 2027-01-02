<script setup>
/** How someone shows up to the people they work with. The form is held by the page (profileForm.js). */
import { ref } from 'vue';
import { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import UiSaveBar from '@/components/ui/UiSaveBar.vue';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const props = defineProps({ profile: { type: Object, required: true } });
const auth = useAuthStore();
const office = useOfficeStore();
const toast = useToast();
const form = props.profile.form;
const photoBusy = ref(false);
const receiptsBusy = ref(false);
const picker = ref(null);
const zones = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['UTC', 'Asia/Dubai', 'Europe/London', 'America/New_York'];
const role = { owner: 'Owner', admin: 'Admin' }[office.workspace?.role] || 'Member';
const presets = [
    { emoji: '🎯', text: 'Heads down' },
    { emoji: '📅', text: 'In a meeting' },
    { emoji: '☕', text: 'Coffee break' },
    { emoji: '🌴', text: 'On leave' },
    { emoji: '🧠', text: 'Deep work' },
    { emoji: '💬', text: 'Available' },
];
const isStatus = (preset) => form.status_emoji === preset.emoji && form.status_text === preset.text;

async function applyStatus(preset) {
    form.status_emoji = preset.emoji;
    form.status_text = preset.text;
    await props.profile.save();
}

async function changePhoto(action, done) {
    photoBusy.value = true;
    try {
        await action();
        await office.refreshMembers();
        toast.add({ severity: 'success', life: 2800, ...done() });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Profile photo', detail: errorText(error), life: 3500 });
    } finally {
        photoBusy.value = false;
    }
}
async function upload(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (file) await changePhoto(() => auth.updateAvatar(file), () => ({ summary: 'Photo updated', detail: 'Your profile picture is saved.', person: auth.user }));
}
const removePhoto = () => changePhoto(() => auth.removeAvatar(), () => ({ summary: 'Photo removed' }));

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
</script>

<template>
    <form class="parts" @submit.prevent="profile.dirty && profile.save()">
        <SettingsSection title="Profile" about="How you show up to the people you work with.">
            <div class="record-head me">
                <PersonAvatar :person="auth.user" :name="auth.user.name" size="xlarge" />
                <div>
                    <h2>{{ form.name || auth.user.name }}</h2>
                    <p>{{ auth.user.email }}</p>
                    <p>{{ role }} of {{ office.workspace.name }}</p>
                </div>
                <div class="photo">
                    <input ref="picker" type="file" :accept="`image/jpeg,image/png,image/webp,image/gif,${HEIC_ACCEPT}`" aria-label="Profile photo" hidden @change="upload">
                    <Button label="Upload photo" size="small" severity="secondary" :loading="photoBusy" @click="picker?.click()" />
                    <Button v-if="auth.user.avatar_url" label="Remove" aria-label="Remove photo" size="small" severity="secondary" :disabled="photoBusy" @click="removePhoto" />
                </div>
            </div>
            <SettingRow label="Display name" for="set-name" wide><InputText id="set-name" v-model="form.name" autocomplete="name" /></SettingRow>
            <SettingRow label="Job title" for="set-title" wide><InputText id="set-title" v-model="form.title" placeholder="Such as Design lead" /></SettingRow>
            <SettingRow label="Timezone" help="Yours, not the workspace's." for="set-timezone" wide>
                <Select v-model="form.timezone" label-id="set-timezone" aria-label="Timezone" :options="zones" filter reset-filter-on-hide />
            </SettingRow>
        </SettingsSection>

        <SettingsSection title="Status" about="Shown beside your name.">
            <SettingRow label="Your status" for="set-status" wide>
                <InputText v-model="form.status_emoji" class="emoji" maxlength="4" aria-label="Status emoji" />
                <InputText id="set-status" v-model="form.status_text" placeholder="What are you doing?" />
            </SettingRow>
            <SettingRow label="Quick status" help="Pick one to set it right away." label-id="set-quick" stacked>
                <div class="presets" role="group" aria-labelledby="set-quick">
                    <Button v-for="preset in presets" :key="preset.text" type="button" size="small" severity="secondary" :class="{ chosen: isStatus(preset) }" :aria-pressed="isStatus(preset)" :disabled="profile.busy" @click="applyStatus(preset)">
                        <span aria-hidden="true">{{ preset.emoji }}</span> {{ preset.text }}
                    </Button>
                </div>
            </SettingRow>
        </SettingsSection>

        <SettingsSection title="Privacy">
            <SettingRow label="Read receipts" help="Let people see which of their messages you have seen. While this is off, you cannot see theirs either. Applies right away." for="set-receipts-input" label-id="set-receipts">
                <ToggleSwitch input-id="set-receipts-input" aria-labelledby="set-receipts" :model-value="auth.user.read_receipts" :disabled="receiptsBusy" @update:model-value="setReadReceipts" />
            </SettingRow>
        </SettingsSection>
        <button type="submit" hidden />
        <UiSaveBar :shown="profile.dirty" label="Save profile" :busy="profile.busy" @save="profile.save()" @discard="profile.reset()" />
    </form>
</template>

<style scoped>
.me {
    flex-wrap: wrap;
    padding: 16px 0;
}

.me > div:not(.photo, .p-avatar) { flex: 1 1 12rem; }

.photo {
    display: flex;
    flex: none;
    gap: 8px;
}

.emoji.p-inputtext {
    flex: 0 0 52px;
    text-align: center;
}

.presets {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.presets .chosen.p-button.p-component {
    border-color: var(--primary);
    background: var(--selected);
}
</style>
