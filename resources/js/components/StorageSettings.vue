<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { createPoll } from '@/lib/poll';
import { useOfficeStore } from '@/stores/office';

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
        office.workspace.uploads.direct = data.storage.direct;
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
        icon: 'pi pi-times',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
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
    <section v-if="failed" class="panel settings-card">
        <p class="fine">{{ failed }}</p>
        <div class="settings-actions"><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></div>
    </section>

    <section v-else-if="!storage" class="panel settings-card" aria-busy="true"><Skeleton height="9rem" /></section>

    <template v-else>
        <section class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Company storage</h2>
                    <p>Chat files, pictures and documents of the feed, employee documents, expense receipts, photos and invoices of assets, the letterhead, the logo and profile photos are kept in your company's own Cloudflare R2 bucket.</p>
                </div>
                <Tag :value="storage.connected ? 'Your R2 bucket' : 'SmackChat server'" :severity="storage.connected ? 'success' : 'warn'" />
            </header>

            <dl v-if="storage.connected" class="settings-facts account-facts">
                <div><dt>Bucket</dt><dd>{{ storage.bucket }}</dd></div>
                <div><dt>Access key</dt><dd>{{ storage.key }}</dd></div>
                <div><dt>Files in it</dt><dd>{{ storage.files.toLocaleString() }}</dd></div>
                <div><dt>Uploads</dt><dd>{{ storage.direct ? 'Straight to the bucket' : 'Through the server' }}</dd></div>
            </dl>

            <div v-if="storage.connected && storage.waiting_total" class="storage-move">
                <ProgressBar :value="percent" :show-value="false" aria-label="Files moved" />
                <p v-if="storage.waiting_total > stuck" class="fine" role="status">
                    Moving older files: {{ storage.files.toLocaleString() }} of {{ total.toLocaleString() }} are in your bucket. They keep opening while they are moved.
                </p>
                <p v-if="stuck" class="fine">
                    {{ count(stuck, 'older file') }} could not be moved{{ storage.missing ? `, of which ${storage.missing.toLocaleString()} could not be found where ${storage.missing === 1 ? 'it' : 'they'} should be` : '' }}. SmackChat tries again every hour.
                </p>
            </div>

            <p v-if="storage.old_copies" class="settings-note">
                <i class="pi pi-copy" aria-hidden="true" />
                <span>
                    The originals of {{ count(storage.old_copies, 'moved file') }} are still in the old place. Deleting a file deletes its original too.
                    Whoever runs the server can delete them all with <code>php artisan smackchat:delete-old-copies</code>.
                </span>
            </p>

            <form v-if="!storage.connected || editing" class="form-stack storage-form" autocomplete="off" @submit.prevent="connect">
                <p class="fine">
                    In Cloudflare, make a private R2 bucket. Then create an R2 API token with "Object Read &amp; Write" for that bucket only, and copy its keys here.
                </p>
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
                    <small id="r2-secret-help" class="fine">Both keys are stored encrypted and never shown again.</small>
                </div>
                <p v-if="problem" class="storage-problem" role="alert">{{ problem }}</p>
                <div class="settings-actions">
                    <Button type="submit" label="Test and connect" icon="pi pi-check" size="small" :loading="busy === 'connect'" :disabled="!ready" />
                    <Button v-if="editing" label="Cancel" size="small" severity="secondary" text @click="editing = false" />
                </div>
            </form>
            <footer v-else class="settings-card-foot links">
                <Button label="Change keys or bucket" icon="pi pi-key" severity="secondary" outlined size="small" @click="edit" />
                <Button label="Disconnect" severity="danger" text size="small" @click="disconnect" />
            </footer>
        </section>

        <section v-if="storage.connected" class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Direct uploads</h2>
                    <p>With this CORS policy on the bucket, browsers send files straight to it. Without it files go through the SmackChat server and still end up in your bucket.</p>
                </div>
                <Tag :value="storage.direct ? 'On' : 'Off'" :severity="storage.direct ? 'success' : 'secondary'" />
            </header>
            <pre class="storage-policy" tabindex="0" aria-label="CORS policy">{{ policy }}</pre>
            <p class="fine">Cloudflare → R2 → your bucket → Settings → CORS policy.</p>
            <div class="settings-actions storage-policy-actions">
                <Button label="Copy policy" icon="pi pi-copy" size="small" severity="secondary" outlined @click="copyPolicy" />
                <Button label="Check from this browser" icon="pi pi-bolt" size="small" severity="secondary" outlined :loading="busy === 'check'" @click="checkBrowser()" />
            </div>
        </section>
    </template>
</template>
