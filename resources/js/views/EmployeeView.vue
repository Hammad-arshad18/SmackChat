<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import DocumentScan from '@/components/DocumentScan.vue';
import DepartureForm from '@/components/hr/DepartureForm.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import PayPerson from '@/components/payroll/PayPerson.vue';
import { DOCUMENT_CATEGORIES, EMPLOYEE_FIELDS, EMPLOYEE_SECTIONS, expiryOf, labelOf, shortDay, shownValue } from '@/lib/employees';
import { NUMBER_FIELD } from '@/lib/identity';
import { assetStatus } from '@/lib/assets';
import { isoDate } from '@/time';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const auth = useAuthStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();

const employee = ref(null);
const documents = ref([]);
const can = ref({});
const failed = ref('');
const saving = ref(false);
const photoBusy = ref(false);
const photoInput = ref(null);
const fileInput = ref(null);
const form = reactive({});
const uploadOpen = ref(false);
const scanOpen = ref(false);
/** What a document filled in and nobody has saved yet. */
const filled = ref(new Set());
const upload = reactive({ file: null, name: '', category: 'other', expires_on: '', busy: false });

/* The address holds a token, never the person's number. */
const member = computed(() => office.members.find((row) => row.ref === route.params.person) || null);
/** Someone who left is not in the list of people. Their file still opens for HR while offboarding is on. */
const gone = ref(null);
const person = computed(() => member.value || (gone.value?.ref === route.params.person ? gone.value : null));
const former = ref(null);
const writing = ref(false);
const leaving = ref(false);
const writesLetters = computed(() => office.hr('letters') && office.can('hr.letters') && (!isMe.value || office.isOwner));
const managesLeavers = computed(() => office.hr('offboarding') && office.can('hr.offboarding') && !isMe.value && person.value?.role !== 'owner');
const base = computed(() => `/workspaces/${office.slug}/employees/${person.value?.id}`);
const paySection = ref(null);
/** What they have from the company: for themself and for people who see assets. */
const assets = ref([]);
/** What runs out, soonest first. A probation that is over is no news. */
const dates = computed(() => EMPLOYEE_FIELDS
    .filter((field) => employee.value?.[field.key] && (field.expires || (field.key === 'probation_ends_on' && employee.value[field.key] >= isoDate())))
    .map((field) => ({ key: field.key, label: field.label, on: employee.value[field.key], tag: field.expires ? expiryOf(employee.value[field.key]) : null }))
    .sort((a, b) => a.on.localeCompare(b.on)));
const seesPay = computed(() => Boolean(office.workspace?.payroll?.enabled) && office.can('payroll.view'));
const isMe = computed(() => person.value?.id === auth.user?.id);
const managers = computed(() => office.members.filter((member) => member.id !== person.value?.id).map((member) => ({ value: member.id, label: member.name })));
const editable = (field) => Boolean(field.account ? can.value.edit_account : can.value.fields?.includes(field.key));
/** On their own page, what a person cannot change says so. */
const locked = (field) => isMe.value && !editable(field);
/** Someone who may change the numbers can have them read from the paper. */
const canScan = computed(() => Object.values(NUMBER_FIELD).some((key) => can.value.fields?.includes(key)));
const changes = computed(() => {
    if (!employee.value) return {};

    return Object.fromEntries(EMPLOYEE_FIELDS
        .filter((field) => editable(field) && clean(form[field.key]) !== clean(employee.value[field.key]))
        .map((field) => [field.key, clean(form[field.key])]));
});
const dirty = computed(() => Object.keys(changes.value).length > 0);
const formReady = computed(() => EMPLOYEE_FIELDS.every((field) => !field.required || clean(form[field.key]) !== null));

function clean(value) {
    const text = typeof value === 'string' ? value.trim() : value;

    return text === '' || text === undefined ? null : text;
}

/* The side column follows the page. One taller than the screen scrolls to its end first, then stays. */
const page = ref(null);
const side = ref(null);
const sideTop = ref(0);
const sideSize = new ResizeObserver(() => {
    if (!side.value) return;
    // `top` counts from inside the padding of the page.
    const room = page.value.clientHeight - parseFloat(getComputedStyle(page.value).paddingTop) - 16;
    sideTop.value = Math.min(0, room - side.value.offsetHeight);
});
watch(side, (element) => {
    sideSize.disconnect();
    if (element) [page.value, element].forEach((item) => sideSize.observe(item));
}, { flush: 'post' });
onBeforeUnmount(() => sideSize.disconnect());

let shownFor = null;
watch(() => person.value?.id, load, { immediate: true });
watch([() => route.params.person, member], async ([ref, here]) => {
    if (here || !ref || gone.value?.ref === ref || !office.hr('offboarding') || !office.can('employees.view')) return;
    const answer = await api.get(`/workspaces/${office.slug}/hr/former/${ref}`).catch(() => null);
    if (answer && ref === route.params.person) gone.value = answer.data.user;
}, { immediate: true });
// Access can change while this page is open.
watch(() => String(office.workspace?.permissions), () => load());

async function load() {
    if (!person.value) {
        employee.value = null;
        failed.value = 'This person is not in the workspace.';

        return;
    }

    try {
        const { data } = await api.get(base.value);
        const typed = dirty.value && employee.value?.user_id === data.employee.user_id ? { ...changes.value } : {};
        const scanned = new Set([...filled.value].filter((key) => key in typed));
        apply(data);
        Object.assign(form, typed);
        filled.value = scanned;
        const first = shownFor !== person.value?.id;
        shownFor = person.value?.id;
        failed.value = '';
        loadAssets(person.value.id);
        // Sent here for the pay, which is below their details.
        if (first && route.hash === '#pay') nextTick(showPay);
    } catch (error) {
        employee.value = null;
        failed.value = errorText(error);
    }
}

async function loadAssets(id) {
    if (!office.workspace.assets?.enabled || (!isMe.value && !office.can('assets.view'))) {
        assets.value = [];

        return;
    }
    const list = (await api.get(`/workspaces/${office.slug}/members/${id}/assets`).catch(() => null))?.data.assets || [];
    if (id === person.value?.id) assets.value = list;
}

const showPay = () => paySection.value?.scrollIntoView({ block: 'start' });

function apply(data) {
    employee.value = data.employee;
    documents.value = data.documents;
    can.value = data.can;
    // Saving answers with the whole file; Discard puts back what is on the page.
    if ('former' in data) former.value = data.former;
    filled.value = new Set();
    EMPLOYEE_FIELDS.forEach((field) => { form[field.key] = data.employee[field.key] ?? (field.options || field.type === 'person' ? null : ''); });
}

/** Names and photos show all over the app, so the people list has to follow. */
async function refreshPeople() {
    await office.refreshMembers();
    if (isMe.value) await auth.fetchMe();
}

async function save() {
    saving.value = true;
    try {
        const { data } = await api.put(base.value, changes.value);
        apply(data);
        toast.add({ severity: 'success', summary: data.employee.name, detail: 'Details saved.', life: 2400 });
        await refreshPeople();
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Employee details', detail: errorText(error), life: 4500 });
    } finally {
        saving.value = false;
    }
}

/** From the document into the form. The person looks it over and saves like anything typed. */
function fillIn(values, copies) {
    const keys = Object.keys(values);
    Object.assign(form, values);
    filled.value = new Set([...filled.value, ...keys]);
    const kept = copies ? `${copies === 1 ? 'The copy is' : 'The copies are'} in Documents.` : '';
    toast.add({
        severity: 'success',
        summary: keys.length ? `${keys.length} ${keys.length === 1 ? 'detail' : 'details'} filled in` : 'Copy kept',
        detail: [keys.length ? 'Check them, then save.' : '', kept].filter(Boolean).join(' '),
        life: 4500,
    });
}

/** Someone who cannot see documents does not see the copy they handed in either. */
function documentAdded(document) {
    if (can.value.documents) documents.value = [document, ...documents.value];
}

async function changePhoto(request) {
    photoBusy.value = true;
    try {
        const { data } = await request();
        employee.value = { ...employee.value, avatar_url: data.employee.avatar_url };
        await refreshPeople();
        toast.add({ severity: 'success', summary: 'Photo updated', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Photo', detail: errorText(error), life: 4500 });
    } finally {
        photoBusy.value = false;
    }
}

function uploadPhoto(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('avatar', file);
    changePhoto(() => api.post(`${base.value}/photo`, body));
}

function pickFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    Object.assign(upload, { file, name: file.name.replace(/\.[^.]+$/, '').slice(0, 120), category: 'other', expires_on: '', busy: false });
    uploadOpen.value = true;
}

async function sendDocument() {
    upload.busy = true;
    const body = new FormData();
    body.append('file', upload.file);
    body.append('name', upload.name.trim());
    body.append('category', upload.category);
    if (upload.expires_on) body.append('expires_on', upload.expires_on);
    try {
        const { data } = await api.post(`${base.value}/documents`, body);
        documents.value = [data.document, ...documents.value];
        uploadOpen.value = false;
        toast.add({ severity: 'success', summary: 'Document added', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Document', detail: errorText(error), life: 4500 });
    } finally {
        upload.busy = false;
    }
}

/** Inside the app and never kept: `private` skips the cache that chat files use. */
function openDocument(item) {
    ui.openMediaPreview({
        items: [{
            private: true,
            path: `${base.value}/documents/${item.id}`,
            name: item.name.toLowerCase().endsWith(`.${item.extension}`) ? item.name : `${item.name}.${item.extension}`,
            extension: item.extension,
            kind: ['jpg', 'jpeg', 'png', 'webp'].includes(item.extension) ? 'image' : 'file',
        }],
        index: 0,
    });
}

function removeDocument(item) {
    confirm.require({
        header: `Delete ${item.name}?`,
        message: 'The file is deleted from SmackChat and cannot be brought back.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(`${base.value}/documents/${item.id}`);
                documents.value = documents.value.filter((row) => row.id !== item.id);
                toast.add({ severity: 'success', summary: 'Document deleted', life: 2200 });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Document', detail: errorText(error), life: 4500 });
            }
        },
    });
}

function fileSize(bytes) {
    return bytes < 1048576 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1048576).toFixed(1)} MB`;
}

function keepTyping() {
    if (!dirty.value) return true;

    return new Promise((resolve) => {
        confirm.require({
            header: 'Leave without saving?',
            message: 'The changes you typed here will be lost.',
            rejectProps: { label: 'Stay', severity: 'secondary', text: true },
            acceptProps: { label: 'Leave', severity: 'danger' },
            accept: () => resolve(true),
            reject: () => resolve(false),
            onHide: () => resolve(false),
        });
    });
}
onBeforeRouteLeave(keepTyping);
onBeforeRouteUpdate((to) => to.params.person === route.params.person || keepTyping());
</script>

<template>
    <div ref="page" class="page employee-page">
        <Button v-if="former" label="Leaving" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push(`/w/${office.slug}/hr?tab=leaving`)" />
        <Button v-else label="People" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push({ path: `/w/${office.slug}/members`, query: office.can('employees.view') ? { view: 'table' } : {} })" />

        <section v-if="failed" class="panel settings-card"><p>{{ failed }}</p></section>
        <section v-else-if="!employee" class="panel settings-card" aria-busy="true"><Skeleton height="12rem" /></section>

        <div v-else class="employee-columns">
            <div class="employee-main">
                <header class="panel settings-card employee-head">
                    <PersonAvatar :person="employee" size="xlarge" />
                    <div class="employee-head-copy">
                        <h1>{{ employee.name }}</h1>
                        <p>{{ [employee.title, employee.department].filter(Boolean).join(' · ') || 'No job title yet' }}</p>
                        <p>{{ employee.email }}</p>
                        <p v-if="former" class="employee-left"><Tag :value="former.left_on ? `Left ${shortDay(former.left_on)}` : 'Former employee'" severity="secondary" /></p>
                    </div>
                    <Button v-if="seesPay" label="Pay" icon="pi pi-wallet" size="small" severity="secondary" outlined class="employee-pay" @click="showPay" />
                    <div v-if="can.edit_account" class="settings-actions">
                        <input ref="photoInput" type="file" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="Employee photo" hidden @change="uploadPhoto">
                        <Button label="Upload photo" icon="pi pi-image" size="small" severity="secondary" outlined :loading="photoBusy" @click="photoInput?.click()" />
                        <Button v-if="employee.avatar_url" label="Remove" aria-label="Remove photo" size="small" severity="secondary" text :disabled="photoBusy" @click="changePhoto(() => api.delete(`${base}/photo`))" />
                    </div>
                </header>
                <p v-if="can.edit && former" class="fine">They no longer work here. Their file is kept, and you can still add documents and change the details.</p>
                <p v-else-if="can.edit && !can.edit_account" class="fine">{{ employee.name }} is also in another workspace, so only they can change their name, title, and photo.</p>
                <p v-else-if="!can.edit && isMe" class="fine">Keep your own details up to date here. The ones with a lock are changed by the people who look after employee details, so ask them if one is wrong.</p>

                <section v-if="canScan" class="panel scan-start">
                    <span class="dialog-icon"><i class="pi pi-id-card" /></span>
                    <div class="setting-copy">
                        <strong>Fill in from a document</strong>
                        <small>Add a photo or PDF of a passport, ID or visa, and the details fill in by themselves.</small>
                    </div>
                    <Button label="Add document" icon="pi pi-camera" size="small" @click="scanOpen = true" />
                </section>

                <form class="employee-form" @submit.prevent="save">
                    <section v-for="section in EMPLOYEE_SECTIONS" :key="section.title" class="panel settings-card" :class="section.layout">
                        <h2>{{ section.title }}</h2>
                        <div class="employee-fields">
                            <div v-for="field in section.fields" :key="field.key" class="field" :class="{ wide: field.type === 'long', double: field.double, filled: filled.has(field.key) }">
                                <span class="employee-label">
                                    <component :is="editable(field) ? 'label' : 'span'" :for="editable(field) ? `employee-${field.key}` : undefined">{{ field.label }}</component>
                                    <i v-if="locked(field)" class="pi pi-lock" role="img" aria-label="Locked" v-tooltip.top="'Only the people who look after employee details can change this'" />
                                    <span v-if="filled.has(field.key)" class="filled-note">From document</span>
                                    <Tag v-else-if="field.expires && expiryOf(employee[field.key])" :value="expiryOf(employee[field.key]).label" :severity="expiryOf(employee[field.key]).severity" />
                                </span>
                                <strong v-if="!editable(field)" class="employee-value">{{ shownValue(field, employee[field.key], managers) || '—' }}</strong>
                                <Select
                                    v-else-if="field.options || field.type === 'person'"
                                    v-model="form[field.key]"
                                    :label-id="`employee-${field.key}`"
                                    :aria-label="field.label"
                                    :options="field.options || managers"
                                    option-label="label"
                                    option-value="value"
                                    :filter="field.type === 'person'"
                                    show-clear
                                    placeholder="Not set"
                                    fluid
                                />
                                <Textarea v-else-if="field.type === 'long'" :id="`employee-${field.key}`" v-model="form[field.key]" :maxlength="field.max" rows="2" auto-resize fluid />
                                <DateField v-else-if="field.type === 'date'" v-model="form[field.key]" :input-id="`employee-${field.key}`" />
                                <InputText v-else :id="`employee-${field.key}`" v-model="form[field.key]" :type="field.type || 'text'" :maxlength="field.max" autocomplete="off" fluid />
                            </div>
                        </div>
                    </section>

                    <div v-if="dirty" class="panel employee-save">
                        <span>You have unsaved changes.</span>
                        <Button label="Discard" text severity="secondary" type="button" :disabled="saving" @click="apply({ employee, documents, can })" />
                        <Button type="submit" label="Save details" icon="pi pi-check" :loading="saving" :disabled="!formReady" />
                    </div>
                </form>

                <section v-if="seesPay" ref="paySection" class="panel settings-card" aria-labelledby="employee-pay-title">
                    <header class="settings-card-head">
                        <div>
                            <h2 id="employee-pay-title">Pay</h2>
                            <p>The same as in Payroll, where the rules for everyone are. Only people with payroll access see this.</p>
                        </div>
                    </header>
                    <PayPerson :key="person.id" :row="{ user: person, member: !former }" />
                </section>
            </div>

            <aside ref="side" class="employee-side" aria-label="Dates, documents and assets" :style="{ top: `${sideTop}px` }">
                <section v-if="writesLetters || managesLeavers" class="panel settings-card">
                    <h2>HR</h2>
                    <div class="settings-actions">
                        <Button v-if="writesLetters" label="Write a letter" icon="pi pi-file-edit" size="small" severity="secondary" outlined @click="writing = true" />
                        <Button v-if="managesLeavers" :label="former ? 'Add leaving details' : 'They are leaving'" icon="pi pi-sign-out" size="small" severity="secondary" outlined @click="leaving = true" />
                    </div>
                    <LetterWrite v-if="writesLetters" v-model:visible="writing" :person="person" />
                    <DepartureForm v-if="managesLeavers" v-model:visible="leaving" :person="person" @saved="(row) => router.push(`/w/${office.slug}/hr/leaving/${row.ref}`)" />
                </section>

                <section class="panel settings-card">
                    <h2>Dates to watch</h2>
                    <ul v-if="dates.length" class="leave-list">
                        <li v-for="item in dates" :key="item.key">
                            <div class="setting-copy">
                                <strong>{{ item.label }}</strong>
                                <small>{{ shortDay(item.on) }}</small>
                            </div>
                            <Tag v-if="item.tag" :value="item.tag.label" :severity="item.tag.severity" />
                        </li>
                    </ul>
                    <p v-else class="employee-none">None yet. When a contract, ID, passport or visa ends shows here once the date is saved.</p>
                </section>

                <section v-if="can.documents" class="panel settings-card">
                    <header class="settings-card-head">
                        <h2>Documents</h2>
                        <input ref="fileInput" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx" aria-label="Document" hidden @change="pickFile">
                        <Button label="Upload" icon="pi pi-upload" size="small" @click="fileInput?.click()" />
                    </header>
                    <ul v-if="documents.length" class="employee-documents">
                        <li v-for="item in documents" :key="item.id">
                            <span class="stat-icon blue"><i :class="['pdf', 'doc', 'docx', 'xls', 'xlsx'].includes(item.extension) ? 'pi pi-file' : 'pi pi-image'" /></span>
                            <div class="setting-copy">
                                <strong>{{ item.name }}</strong>
                                <small>{{ labelOf(DOCUMENT_CATEGORIES, item.category) }} · {{ item.extension.toUpperCase() }}, {{ fileSize(item.size) }} · added {{ shortDay(item.uploaded_at.slice(0, 10)) }}<template v-if="item.uploaded_by"> by {{ item.uploaded_by }}</template><template v-if="item.expires_on"> · expires {{ shortDay(item.expires_on) }}</template></small>
                            </div>
                            <Tag v-if="expiryOf(item.expires_on)" :value="expiryOf(item.expires_on).label" :severity="expiryOf(item.expires_on).severity" />
                            <Button label="Open" size="small" severity="secondary" outlined :aria-label="`Open ${item.name}`" @click="openDocument(item)" />
                            <Button icon="pi pi-trash" text rounded size="small" severity="danger" :aria-label="`Delete ${item.name}`" @click="removeDocument(item)" />
                        </li>
                    </ul>
                    <p v-else class="employee-none">No documents yet. Add a contract, passport copy, or visa.</p>
                    <p class="fine">PDF, photo, Word or Excel, up to 10 MB each. Only admins and people given document access see them, and each opening is logged. People can add their own passport, ID and visa.</p>
                </section>

                <section v-if="assets.length" class="panel settings-card">
                    <h2>Assets</h2>
                    <ul class="asset-list">
                        <li v-for="item in assets" :key="item.ref">
                            <span class="stat-icon"><i class="pi pi-box" aria-hidden="true" /></span>
                            <div class="setting-copy">
                                <strong>{{ item.name }}</strong>
                                <small>{{ [item.tag, item.category, item.serial, item.held_since ? `since ${shortDay(item.held_since)}` : ''].filter(Boolean).join(' · ') }}</small>
                            </div>
                            <Tag :value="assetStatus(item).label" :severity="assetStatus(item).severity" />
                            <Button label="Open" size="small" severity="secondary" outlined :aria-label="`Open ${item.name}`" @click="router.push(office.can('assets.view') ? `/w/${office.slug}/assets/${item.ref}` : `/w/${office.slug}/assets?tab=mine`)" />
                        </li>
                    </ul>
                </section>
            </aside>
        </div>

        <DocumentScan
            v-if="employee && canScan"
            v-model:visible="scanOpen"
            :base="base"
            :current="form"
            :fields="can.fields"
            :categories="can.add_documents"
            :sees-documents="can.documents"
            @fill="fillIn"
            @added="documentAdded"
        />

        <Dialog v-model:visible="uploadOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Add a document">
            <form class="form-stack" @submit.prevent="sendDocument">
                <p class="fine">{{ upload.file?.name }} · {{ fileSize(upload.file?.size || 0) }}</p>
                <div class="field">
                    <label for="document-name">Name</label>
                    <InputText id="document-name" v-model="upload.name" maxlength="120" fluid />
                </div>
                <div class="field">
                    <label id="document-category">Type</label>
                    <Select v-model="upload.category" aria-labelledby="document-category" :options="DOCUMENT_CATEGORIES" option-label="label" option-value="value" fluid />
                </div>
                <div class="field">
                    <label for="document-expires">Expires (optional)</label>
                    <DateField v-model="upload.expires_on" input-id="document-expires" />
                </div>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="uploadOpen = false" />
                    <Button type="submit" label="Upload" icon="pi pi-upload" :loading="upload.busy" :disabled="!upload.name.trim()" />
                </div>
            </form>
        </Dialog>
    </div>
</template>
