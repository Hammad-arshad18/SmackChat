<script setup>
/** The company: its logo, what it works by, the head of its papers, its phones, and how messages arrive. */
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import PaperDetails from '@/components/PaperDetails.vue';
import QrCode from '@/components/QrCode.vue';
import LiveDelivery from '@/components/settings/LiveDelivery.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { companyAddress } from '@/lib/phoneApp';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { minutesLabel } from '@/time';
import { useToast } from '@/toast';

const auth = useAuthStore();
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();
const origin = window.location.origin;
const logoBusy = ref(false);
const picker = ref(null);
const manages = computed(() => office.can('workspace.manage'));
const role = computed(() => ({ owner: 'the owner', admin: 'an admin' }[office.workspace.role] || 'a member'));
const archived = computed(() => office.workspace.plan === 'archive');
const facts = computed(() => {
    const space = office.workspace;

    return [
        { label: 'Office hours', value: `${space.work_start} to ${space.work_end}${space.hours_name ? ` (${space.hours_name})` : ''}` },
        { label: 'Working days', value: `${space.work_days?.length || 5} days a week` },
        { label: 'Expected day', value: minutesLabel(space.standard_day_minutes || 480) },
        { label: 'Break allowance', value: space.break_allowance_minutes ? minutesLabel(space.break_allowance_minutes) : 'None' },
        { label: 'Timezone', value: space.timezone },
        { label: 'History', value: archived.value ? 'Kept forever' : `${space.retention_days} days` },
        { label: 'Calls', value: !space.calls?.channels ? 'In direct messages' : archived.value ? `Groups up to ${space.calls.limit}` : 'One to one (free)' },
    ];
});

async function changeLogo(action, done) {
    logoBusy.value = true;
    try {
        await action();
        await auth.fetchMe();
        toast.add({ severity: 'success', life: 2800, ...done() });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Company logo', detail: errorText(error), life: 3500 });
    } finally {
        logoBusy.value = false;
    }
}
async function upload(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (file) await changeLogo(() => office.updateLogo(file), () => ({ summary: 'Logo updated', detail: 'Company logo has been saved.', person: { name: office.workspace?.name, avatar_url: office.workspace?.logo_url } }));
}
const removeLogo = () => changeLogo(() => office.removeLogo(), () => ({ summary: 'Logo removed' }));

function leaveWorkspace() {
    confirm.require({
        message: 'Leave this workspace? You can only rejoin with an invite.',
        header: 'Leave workspace',
        rejectProps: { label: 'Stay', severity: 'secondary' },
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
</script>

<template>
    <div class="parts">
        <SettingsSection title="Workspace" :about="manages ? 'The office everyone here shares.' : 'The office you share. Owners and admins manage it.'">
            <template #end>
                <Button label="Schedule" severity="secondary" size="small" @click="router.push(`/w/${office.slug}/hours`)" />
                <Button label="People" severity="secondary" size="small" @click="router.push(`/w/${office.slug}/members`)" />
                <Button v-if="office.manages" label="Plans" severity="secondary" size="small" @click="router.push(`/w/${office.slug}/billing`)" />
            </template>
            <div class="record-head company">
                <img v-if="office.workspace.logo_url" :src="office.workspace.logo_url" alt="" class="logo">
                <span v-else class="logo" aria-hidden="true">{{ office.workspace.name.slice(0, 1) }}</span>
                <div>
                    <h2>{{ office.workspace.name }}</h2>
                    <p>{{ office.workspace.seats }} {{ office.workspace.seats === 1 ? 'person' : 'people' }}, and you are {{ role }}</p>
                </div>
                <div v-if="manages" class="does">
                    <input ref="picker" type="file" :accept="`image/jpeg,image/png,image/webp,image/gif,${HEIC_ACCEPT}`" aria-label="Company logo" hidden @change="upload">
                    <Button label="Upload logo" aria-label="Upload company logo" size="small" severity="secondary" :loading="logoBusy" @click="picker?.click()" />
                    <Button v-if="office.workspace.logo_url" label="Remove" aria-label="Remove company logo" size="small" severity="secondary" :disabled="logoBusy" @click="removeLogo" />
                </div>
            </div>
            <UiFacts :items="facts" class="known" />
        </SettingsSection>

        <PaperDetails v-if="manages" />

        <SettingsSection title="Phone app" about="Connect the SmackChat app to this company. Each phone scans the code once.">
            <div class="phone">
                <QrCode :value="companyAddress(origin)" label="QR code that connects the SmackChat app to this company" />
                <div>
                    <ol>
                        <li>Open the SmackChat app and choose <strong>Scan QR code</strong>.</li>
                        <li>Scan this code, or type <strong>{{ origin }}</strong>.</li>
                        <li>Sign in with your own email and password.</li>
                    </ol>
                    <p class="muted">The code only holds this address, so everyone can use the same one. Someone who has no account yet needs an invite.</p>
                </div>
            </div>
        </SettingsSection>

        <LiveDelivery />

        <SettingsSection title="Leaving">
            <SettingRow v-if="!office.isOwner" label="Leave this workspace" help="Your messages stay. You lose access until you are invited again.">
                <Button label="Leave workspace" severity="danger" text size="small" @click="leaveWorkspace" />
            </SettingRow>
            <SettingRow v-else label="You own this workspace" help="The owner stays with it. Transfer of ownership is not available yet." />
        </SettingsSection>
    </div>
</template>

<style scoped>
.company {
    flex-wrap: wrap;
    padding: 16px 0;
}

.company > div:not(.does) { flex: 1 1 12rem; }

.logo {
    display: grid;
    flex: none;
    place-items: center;
    width: 48px;
    height: 48px;
    border-radius: var(--radius-md);
    background: var(--primary);
    color: var(--on-primary);
    font-size: var(--type-xl);
    font-weight: 600;
    object-fit: cover;
}

img.logo { background: transparent; }
.known { border-top: 1px solid var(--line-soft); }

.does {
    display: flex;
    flex: none;
    gap: 8px;
}

.phone {
    display: grid;
    grid-template-columns: 148px minmax(0, 1fr);
    align-items: center;
    gap: 24px;
    padding-top: 16px;
}

.phone ol {
    display: grid;
    gap: 6px;
    margin: 0 0 12px;
    padding-left: 1.3em;
    line-height: 1.5;
}

.phone strong {
    font-weight: 500;
    overflow-wrap: anywhere;
}

@container settings (max-width: 520px) {
    .phone {
        grid-template-columns: minmax(0, 1fr);
        justify-items: center;
    }
}
</style>
