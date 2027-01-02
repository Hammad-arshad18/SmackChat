<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { withoutHeicToast } from '@/lib/heic';
import DocumentScan from '@/components/DocumentScan.vue';
import EmployeeDocuments from '@/components/employees/EmployeeDocuments.vue';
import EmployeeFields from '@/components/employees/EmployeeFields.vue';
import EmployeeHead from '@/components/employees/EmployeeHead.vue';
import SectionNav from '@/components/employees/SectionNav.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiSaveBar from '@/components/ui/UiSaveBar.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiState from '@/components/ui/UiState.vue';
import UiStats from '@/components/ui/UiStats.vue';
import DocumentUpload from '@/components/employees/DocumentUpload.vue';
import DepartureForm from '@/components/hr/DepartureForm.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import PayPerson from '@/components/payroll/PayPerson.vue';
import { documentPreview } from '@/lib/documents';
import { EMPLOYEE_FIELDS, EMPLOYEE_SECTIONS, expiryOf, partOf, shortDay } from '@/lib/employees';
import { NUMBER_FIELD } from '@/lib/identity';
import { assetStatus } from '@/lib/assets';
import { usePageName } from '@/page';
import { isoDate } from '@/time';
import { useRefresh } from '@/refresh';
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
const form = reactive({});
const uploadOpen = ref(false);
const scanOpen = ref(false);
/** What a document filled in and nobody has saved yet. */
const filled = ref(new Set());
/** Documents that wait in this record for the viewer's decision. They are decided on the Approvals page. */
const toApprove = ref(0);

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
const manager = computed(() => office.members.find((row) => row.id === employee.value?.manager_id) || null);
const showsDocuments = computed(() => can.value.documents || can.value.add_documents?.length || documents.value.length);
/** What this page has, for the list at its side. */
const parts = computed(() => [
    ...EMPLOYEE_SECTIONS.map((section) => section.title),
    ...(showsDocuments.value ? ['Documents'] : []),
    ...(seesPay.value ? ['Pay'] : []),
    ...(assets.value.length ? ['Assets'] : []),
].map((title) => ({ value: partOf(title), label: title })));
usePageName(() => (former.value
    ? { title: employee.value?.name || person.value?.name, parent: 'Leaving', to: `/w/${office.slug}/hr?tab=leaving` }
    : person.value && { title: person.value.name, parent: 'People', to: { path: `/w/${office.slug}/members`, query: office.can('employees.view') ? { view: 'table' } : {} } }));
const editable = (field) => Boolean(field.account ? can.value.edit_account : can.value.fields?.includes(field.key));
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

async function message() {
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: person.value.id });
        router.push(`/w/${office.slug}/c/${data.slug}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Direct message', detail: errorText(error), life: 3000 });
    }
}

function clean(value) {
    const text = typeof value === 'string' ? value.trim() : value;

    return text === '' || text === undefined ? null : text;
}

const page = ref(null);
const nav = ref(null);
let shownFor = null;
watch(() => person.value?.id, load, { immediate: true });
// A dialog that was open for one person is not open for the next.
watch(() => person.value?.id, () => { uploadOpen.value = false; });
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
        // Sent here for one part of it, such as #pay or #documents.
        if (first && route.hash) nextTick(() => nav.value?.arrive(partOf(route.hash.slice(1))));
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

function apply(data) {
    employee.value = data.employee;
    documents.value = data.documents;
    can.value = data.can;
    // Saving answers with the whole file; Discard puts back what is on the page, which has neither.
    if ('to_approve' in data) toApprove.value = data.to_approve;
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
    const one = copies === 1;
    const where = can.value.documents_wait ? `${one ? 'waits' : 'wait'} for approval` : `${one ? 'is' : 'are'} in Documents`;
    const kept = copies ? `${one ? 'The copy' : 'The copies'} ${where}.` : '';
    toast.add({
        severity: 'success',
        summary: keys.length ? `${keys.length} ${keys.length === 1 ? 'detail' : 'details'} filled in` : 'Copy kept',
        detail: [keys.length ? 'Check them, then save.' : '', kept].filter(Boolean).join(' '),
        life: 4500,
    });
}

/** Whoever added it sees it: in the record with document access or on their own page, and anywhere while it waits. */
function documentAdded(document) {
    if (can.value.documents || isMe.value || document.status === 'waiting') documents.value = [document, ...documents.value];
}

/** Only the documents: someone decided on one, or took one back. What is typed in the form stays. */
async function loadDocuments() {
    const id = person.value?.id;
    if (!id || !employee.value) return true;
    const answer = await api.get(base.value).catch(() => null);
    if (answer && id === person.value?.id) {
        documents.value = answer.data.documents;
        toApprove.value = answer.data.to_approve;
    }

    return Boolean(answer);
}
useRefresh(['smack-hr', 'smack-notice'], loadDocuments);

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

async function uploadPhoto(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('avatar', file);
    changePhoto(() => api.post(`${base.value}/photo`, body));
}

/** Inside the app and never kept. */
const openDocument = (item) => ui.openMediaPreview({ items: [documentPreview(base.value, item)], index: 0 });

/** One in the record is deleted by the people who handle documents. One that waits is taken back by whoever added it. */
function removeDocument(item) {
    const waiting = item.status === 'waiting';
    confirm.require({
        header: waiting ? `Take back ${item.name}?` : `Delete ${item.name}?`,
        message: waiting ? 'Nobody will be asked to approve it, and the file is deleted from SmackChat.' : 'The file is deleted from SmackChat and cannot be brought back.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: waiting ? 'Take back' : 'Delete', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(`${base.value}/documents/${item.id}`);
                documents.value = documents.value.filter((row) => row.id !== item.id);
                toast.add({ severity: 'success', summary: waiting ? 'Document taken back' : 'Document deleted', life: 2200 });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Document', detail: errorText(error), life: 4500 });
                // Decided on meanwhile: the list says how.
                if ([403, 404, 409].includes(error.response?.status)) loadDocuments();
            }
        },
    });
}

function keepTyping() {
    if (!dirty.value) return true;

    return new Promise((resolve) => {
        confirm.require({
            header: 'Leave without saving?',
            message: 'The changes you typed here will be lost.',
            rejectProps: { label: 'Stay', severity: 'secondary' },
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
    <div ref="page" class="page flush record">
        <UiNotice v-if="failed" tone="danger">{{ failed }}</UiNotice>
        <div v-else-if="!employee" class="wait" aria-busy="true"><Skeleton height="64px" /><Skeleton height="18rem" /></div>

        <template v-else>
            <EmployeeHead :employee="employee" :member="member" :manager="manager" :former="former" :can-edit-photo="can.edit_account" :busy="photoBusy" @photo="uploadPhoto" @remove-photo="changePhoto(() => api.delete(`${base}/photo`))" @manager="router.push(`/w/${office.slug}/members/${manager.ref}`)">
                <Button v-if="managesLeavers" :label="former ? 'Add leaving details' : 'They are leaving'" severity="secondary" @click="leaving = true" />
                <Button v-if="writesLetters" label="Write a letter" severity="secondary" @click="writing = true" />
                <Button v-if="member && !isMe" label="Message" severity="secondary" @click="message" />
            </EmployeeHead>
            <UiStats v-if="dates.length" aria-label="Dates to watch">
                <UiStat v-for="item in dates" :key="item.key" :label="item.label" :value="shortDay(item.on)"><UiState v-if="item.tag" :tone="item.tag.severity">{{ item.tag.label }}</UiState></UiStat>
            </UiStats>

            <div class="body">
                <SectionNav ref="nav" :parts="parts" :scroller="page" />
                <div class="cards">
                    <UiNotice v-if="can.edit && former">They no longer work here. Their file is kept, and you can still add documents and change the details.</UiNotice>
                    <UiNotice v-else-if="can.edit && !can.edit_account">{{ employee.name }} is also in another workspace, so only they can change their name, title, and photo.</UiNotice>
                    <UiNotice v-else-if="!can.edit && isMe">Keep your own details up to date here. The ones with a lock are changed by the people who look after employee details, so ask them if one is wrong.</UiNotice>

                    <EmployeeFields v-model:form="form" :employee="employee" :managers="managers" :editable="editable" :mine="isMe" :filled="filled" :can-scan="canScan" @save="save" @scan="scanOpen = true" />
                    <EmployeeDocuments v-if="showsDocuments" id="part-documents" :documents="documents" :can="can" :waiting="toApprove" @add="uploadOpen = true" @open="openDocument" @remove="removeDocument" />

                    <UiPanel v-if="seesPay" id="part-pay" title="Pay">
                        <p class="fine pay-note">The same as in Payroll, where the rules for everyone are. Only people with payroll access see this.</p>
                        <PayPerson :key="person.id" :row="{ user: person, member: !former }" />
                    </UiPanel>

                    <UiPanel v-if="assets.length" id="part-assets" title="Assets" flush>
                        <div class="rows">
                            <RouterLink v-for="item in assets" :key="item.ref" :to="office.can('assets.view') ? `/w/${office.slug}/assets/${item.ref}` : `/w/${office.slug}/assets?tab=mine`" class="row-link" :aria-label="`Open ${item.name}`">
                                <span class="mark"><i class="pi pi-box" aria-hidden="true" /></span>
                                <span class="two-lines"><strong>{{ item.name }}</strong><small>{{ [item.tag, item.category, item.serial, item.held_since ? `since ${shortDay(item.held_since)}` : ''].filter(Boolean).join(', ') }}</small></span>
                                <Tag :value="assetStatus(item).label" :severity="assetStatus(item).severity" />
                            </RouterLink>
                        </div>
                    </UiPanel>
                </div>
            </div>

            <UiSaveBar :shown="dirty" :count="Object.keys(changes).length" label="Save details" :busy="saving" :disabled="!formReady" @save="save" @discard="apply({ employee, documents, can })" />
            <LetterWrite v-if="writesLetters" v-model:visible="writing" :person="person" />
            <DepartureForm v-if="managesLeavers" v-model:visible="leaving" :person="person" @saved="(row) => router.push(`/w/${office.slug}/hr/leaving/${row.ref}`)" />
        </template>

        <DocumentScan
            v-if="employee && canScan"
            v-model:visible="scanOpen"
            :base="base"
            :current="form"
            :fields="can.fields"
            :categories="can.add_documents"
            :waits="can.documents_wait"
            @fill="fillIn"
            @added="documentAdded"
        />

        <DocumentUpload v-if="employee && can.add_documents?.length" :key="person.id" v-model:visible="uploadOpen" :base="base" :categories="can.add_documents" :waits="can.documents_wait" @added="documentAdded" />
    </div>
</template>

<style scoped>
/* SectionNav looks at how wide it is. */
.record { container: record / inline-size; }

.wait {
    display: grid;
    gap: 20px;
    padding: 20px var(--edge);
}

.body {
    display: grid;
    grid-template-columns: 172px minmax(0, 1fr);
    gap: 24px;
    padding: 20px var(--edge) 0;
}

.cards {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    align-content: start;
    gap: 20px;
    max-width: 1080px;
    container: parts / inline-size;
}

.pay-note { margin: -8px 0 16px; }

@container record (max-width: 899px) {
    .body {
        grid-template-columns: minmax(0, 1fr);
        gap: 10px;
    }
}
</style>
