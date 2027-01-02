<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiState from '@/components/ui/UiState.vue';
import UiSteps from '@/components/ui/UiSteps.vue';
import { createPoll } from '@/lib/poll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

const storage = ref(null);
const failed = ref('');
const problem = ref('');
const busy = ref('');
const editing = ref(false);
const form = reactive({ account: '', bucket: '', access_key_id: '', secret_access_key: '' });

const ready = computed(() => Object.values(form).every((value) => value.trim()));
const total = computed(() => storage.value.files + storage.value.waiting_total);
const percent = computed(() => (total.value ? Math.floor((storage.value.files / total.value) * 100) : 100));
/* What the last round could not move. Those are not on their way. */
const stuck = computed(() => Math.min(storage.value.waiting_total, storage.value.missing + storage.value.failed));
/* Browsers reaching the bucket is worth having, not needed: the files move without it. */
const STEPS = computed(() => ['Connect a bucket', storage.value?.encrypted ? 'Move and encrypt older files' : 'Move older files', 'Turn on direct uploads']);
const at = computed(() => (!storage.value.connected ? 0 : storage.value.waiting_total ? 1 : storage.value.direct ? 3 : 2));
const facts = computed(() => [
    { label: 'Bucket', value: storage.value.bucket },
    { label: 'Access key', value: storage.value.key },
    { label: 'Files in it', value: storage.value.files.toLocaleString() },
    { label: 'Uploads', value: storage.value.direct ? 'Straight to the bucket' : 'Through the server' },
    ...(storage.value.encrypted ? [{ label: 'Encryption', value: 'Each file with a key of its own' }] : []),
]);
const policy = JSON.stringify([{
    AllowedOrigins: [window.location.origin],
    AllowedMethods: ['PUT', 'GET'],
    AllowedHeaders: ['content-type'],
    MaxAgeSeconds: 3600,
}], null, 2);

const url = (path = '') => `/workspaces/${office.slug}/storage${path}`;
const count = (value, one, many = `${one}s`) => `${value.toLocaleString()} ${value === 1 ? one : many}`;

const poll = createPoll(refresh, ({ hidden }) => {
    if (hidden || !storage.value?.waiting_total) return null;

    return stuck.value === storage.value.waiting_total ? 120000 : 15000;
});

onMounted(load);
onUnmounted(() => poll.stop());

function show(data) {
    storage.value = data.storage;
    if (office.workspace?.uploads) {
        // An encrypted file goes straight to the bucket too, once the browser has encrypted it.
        office.workspace.uploads.direct = data.storage.direct && !data.storage.encrypted;
        office.workspace.uploads.sealed = data.storage.direct && data.storage.encrypted;
    }
}

async function refresh() {
    show((await api.get(url())).data);
}

async function load() {
    try {
        await refresh();
        failed.value = '';
        poll.start();
    } catch (error) {
        failed.value = errorText(error);
    }
}

function edit() {
    problem.value = '';
    Object.assign(form, { account: storage.value.account || '', bucket: storage.value.bucket || '', access_key_id: '', secret_access_key: '' });
    editing.value = true;
}

async function connect() {
    if (busy.value || !ready.value) return;

    busy.value = 'connect';
    problem.value = '';
    try {
        const { data } = await api.put(url(), Object.fromEntries(Object.entries(form).map(([key, value]) => [key, value.trim()])));
        show(data);
        editing.value = false;
        Object.assign(form, { account: '', bucket: '', access_key_id: '', secret_access_key: '' });
        poll.retime();
        toast.add({ severity: 'success', summary: 'Storage connected', detail: 'New files now go to your bucket.', life: 3600 });
    } catch (error) {
        problem.value = errorText(error, 'Could not connect that bucket.');
    } finally {
        busy.value = '';
    }

    if (storage.value?.connected && !storage.value.direct && !problem.value) {
        await checkBrowser({ quiet: true });
    }
}

/** Sends a small file to the bucket and reads it back, as the composer will. */
async function reachesBucket(link) {
    try {
        const body = 'SmackChat';
        const sent = await fetch(link.upload_url, { method: 'PUT', headers: link.headers, body, credentials: 'omit' });
        const back = sent.ok && await fetch(link.download_url, { credentials: 'omit' });

        return Boolean(back?.ok) && await back.text() === body;
    } catch {
        // A missing policy looks like no connection at all: the browser says no more than that.
        return false;
    }
}

async function checkBrowser({ quiet = false } = {}) {
    if (busy.value) return;

    busy.value = 'check';
    try {
        const { data: link } = await api.post(url('/browser-check'));
        const ok = await reachesBucket(link);
        show((await api.put(url('/browser-check'), { ok })).data);

        if (storage.value.direct) {
            toast.add({ severity: 'success', summary: 'Direct uploads are on', detail: 'Files go straight from the browser to your bucket.', life: 3600 });
        } else if (!quiet) {
            toast.add({ severity: 'warn', summary: 'The browser cannot reach the bucket', detail: 'Save the CORS policy in Cloudflare, wait half a minute and check again.', life: 6000 });
        }
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Storage', detail: errorText(error), life: 4200 });
    } finally {
        busy.value = '';
    }
}

async function copyPolicy() {
    try {
        await navigator.clipboard.writeText(policy);
        toast.add({ severity: 'success', summary: 'Policy copied', life: 2000 });
    } catch {
        toast.add({ severity: 'warn', summary: 'Could not copy', detail: 'Select the policy and copy it yourself.', life: 3200 });
    }
}

function disconnect() {
    confirm.require({
        message: 'Stop using this bucket? New files will be kept on the SmackChat server.',
        header: 'Disconnect storage',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Disconnect', severity: 'danger' },
        accept: async () => {
            try {
                show((await api.delete(url())).data);
                editing.value = false;
                toast.add({ severity: 'success', summary: 'Storage disconnected', life: 2600 });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Storage', detail: errorText(error), life: 6000 });
            }
        },
    });
}
</script>

<template>
    <SettingsWait v-if="failed || !storage" :failed="failed" @retry="load" />
    <div v-else class="parts">
        <SettingsSection title="Company storage" about="Chat files, pictures and documents of the feed, employee documents, expense receipts, photos and invoices of assets, the letterhead, the logo and profile photos are kept in your company's own Cloudflare R2 bucket.">
            <template #end><UiState :tone="storage.connected ? 'in' : 'warn'">{{ storage.connected ? 'In your bucket' : 'On the SmackChat server' }}</UiState></template>
            <div v-if="at < STEPS.length" class="way"><UiSteps :steps="STEPS" :at="at" /></div>
            <UiFacts v-if="storage.connected" :items="facts" />

            <SettingRow v-if="storage.connected && storage.waiting_total" label="Older files" stacked>
                <template #help>
                    <span v-if="storage.waiting_total > stuck" role="status">{{ storage.files.toLocaleString() }} of {{ total.toLocaleString() }} are in your bucket{{ storage.encrypted ? ' and encrypted' : '' }}. They keep opening while the others are {{ storage.encrypted ? 'moved and encrypted' : 'moved' }}. </span>
                    <template v-if="stuck">{{ count(stuck, 'older file') }} could not be moved{{ storage.missing ? `, of which ${storage.missing.toLocaleString()} could not be found where ${storage.missing === 1 ? 'it' : 'they'} should be` : '' }}. SmackChat tries again every hour.</template>
                </template>
                <ProgressBar :value="percent" :show-value="false" class="moved" aria-label="Files moved" />
            </SettingRow>
            <SettingRow v-if="storage.old_copies" label="Originals of moved files">
                <template #help>
                    {{ count(storage.old_copies, 'moved file') }} still {{ storage.old_copies === 1 ? 'has its original' : 'have their originals' }} in the old place{{ storage.encrypted ? ', as it was stored before: not encrypted' : '' }}. Deleting a file deletes its original too.
                    Whoever runs the server can delete them all with <code class="code">php artisan smackchat:delete-old-copies</code>.
                </template>
            </SettingRow>

            <form v-if="!storage.connected || editing" class="form-stack" autocomplete="off" @submit.prevent="connect">
                <p>In Cloudflare, make a private R2 bucket. Then create an R2 API token with “Object Read &amp; Write” for that bucket only, and copy its keys here.</p>
                <div class="form-grid two">
                    <div class="field">
                        <label for="r2-account">Account ID or S3 API address</label>
                        <InputText id="r2-account" v-model="form.account" autocomplete="off" spellcheck="false" placeholder="https://….r2.cloudflarestorage.com" fluid />
                    </div>
                    <div class="field">
                        <label for="r2-bucket">Bucket name</label>
                        <InputText id="r2-bucket" v-model="form.bucket" autocomplete="off" spellcheck="false" placeholder="company-files" fluid />
                    </div>
                    <div class="field">
                        <label for="r2-key">Access Key ID</label>
                        <InputText id="r2-key" v-model="form.access_key_id" autocomplete="off" spellcheck="false" fluid />
                    </div>
                    <div class="field">
                        <label for="r2-secret">Secret Access Key</label>
                        <Password v-model="form.secret_access_key" input-id="r2-secret" :input-props="{ autocomplete: 'new-password', 'aria-describedby': 'r2-secret-help' }" toggle-mask :feedback="false" fluid />
                    </div>
                </div>
                <p id="r2-secret-help" class="fine">Both keys are stored encrypted and never shown again.</p>
                <UiNotice v-if="problem" tone="danger" role="alert">{{ problem }}</UiNotice>
                <div class="does">
                    <Button v-if="editing" label="Cancel" severity="secondary" @click="editing = false" />
                    <Button type="submit" label="Test and connect" :loading="busy === 'connect'" :disabled="!ready" />
                </div>
            </form>
            <SettingRow v-else label="Keys and bucket" help="With new keys for the same bucket nothing moves. Another bucket gets all the files.">
                <Button label="Change" aria-label="Change keys or bucket" severity="secondary" size="small" @click="edit" />
                <Button label="Disconnect" severity="danger" text size="small" @click="disconnect" />
            </SettingRow>
        </SettingsSection>

        <SettingsSection v-if="storage.connected" title="Direct uploads" about="With this CORS policy on the bucket, browsers send files straight to it. Without it files go through the SmackChat server and still end up in your bucket.">
            <template #end><UiState :tone="storage.direct ? 'in' : 'off'">{{ storage.direct ? 'On' : 'Off' }}</UiState></template>
            <div class="policy">
                <p class="muted">Paste it in Cloudflare, under R2, your bucket, Settings, CORS policy.</p>
                <pre class="code" tabindex="0" aria-label="CORS policy">{{ policy }}</pre>
                <div class="does">
                    <Button label="Copy policy" icon="pi pi-copy" size="small" severity="secondary" @click="copyPolicy" />
                    <Button label="Check from this browser" size="small" severity="secondary" :loading="busy === 'check'" @click="checkBrowser()" />
                </div>
            </div>
        </SettingsSection>
    </div>
</template>

<style scoped>
form p { max-width: 66ch; line-height: 1.5; }
.way { padding: 16px 0; }
:is(.way + *, .facts ~ form) { border-top: 1px solid var(--line-soft); }
.moved.p-progressbar { height: 6px; }

.does {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.policy {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding-top: 12px;
}

pre {
    overflow-x: auto;
    margin: 0;
    padding: 12px 14px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface-2);
    line-height: 1.55;
}
</style>
