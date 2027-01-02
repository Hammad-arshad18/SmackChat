<script setup>
import PersonPeek from '@/components/people/PersonPeek.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiSplit from '@/components/ui/UiSplit.vue';
import UiState from '@/components/ui/UiState.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import AccessSwitches from '@/components/AccessSwitches.vue';
import QrDialog from '@/components/QrDialog.vue';
import { EMPLOYMENT_TYPES, expiryOf, labelOf, shortDay } from '@/lib/employees';
import { whereabouts } from '@/lib/floor';
import { awayLabel } from '@/lib/leave';
import { permissionLabel, permissionsFor } from '@/lib/permissions';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { currentMonth, formatClock, formatFullDay, formatMonth, minutesLabel, timeAgo } from '@/time';
import { openBeside } from '@/page';

const office = useOfficeStore();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();

const search = ref('');
const roles = ref([]);
const departments = ref([]);
const show = ref('all');
const inviteOpen = ref(false);
const inviteForm = ref({ email: '', role: 'member' });
const latestInvite = ref(null);
/* The invite whose QR code is open. The dialog closes by itself once it is used or revoked. */
const qrInviteId = ref(null);
const qrInvite = computed(() => office.invitations.find((item) => item.id === qrInviteId.value)
    || (latestInvite.value?.id === qrInviteId.value ? latestInvite.value : null));
const busy = ref(false);
const roleBusy = ref(false);
const leaver = ref(null);
const blockToo = ref(true);
const removing = ref('');
const addOpen = ref(false);
const addBusy = ref(false);
const elsewhere = ref([]);
const elsewhereLoading = ref(false);
const addForm = ref({ person: null, from: null, role: 'member', permissions: [] });

const roleOptions = [{ label: 'Owner', value: 'owner' }, { label: 'Admin', value: 'admin' }, { label: 'Member', value: 'member' }];
const inviteRoles = [
    { label: 'Member', value: 'member' },
    { label: 'Admin', value: 'admin' },
];
/* Someone who may only invite cannot make an admin. */
const invitableRoles = computed(() => (office.manages ? inviteRoles : inviteRoles.filter((role) => role.value === 'member')));

/* What someone who handles employee records sees of each: it is asked for once, and the work columns are behind a switch. */
const asTable = computed(() => route.query.view === 'table' && office.can('employees.view'));
const seesHours = computed(() => office.can('attendance.view'));
const employees = ref(new Map());
const hours = ref(new Map());
const month = currentMonth();

async function loadRecords() {
    if (!office.can('employees.view')) return;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/employees`);
        employees.value = new Map(data.employees.map((row) => [row.user_id, row]));
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Employees', detail: errorText(error), life: 3500 });
    }
}
async function loadHours() {
    if (!seesHours.value) return;
    const { data } = await api.get(`/workspaces/${office.slug}/attendance/summary`, { params: { month } });
    hours.value = new Map(data.people.map((row) => [row.user_id, row.worked]));
}
loadRecords();
loadHours().catch(() => {});

const isPersonOnline = (person) => Boolean(person && (person.id === auth.user?.id || person.online));

/** Where someone is today: from the clock for whoever sees attendance, otherwise whether they are online. */
function todayOf(person) {
    const row = seesHours.value ? office.floorRows.find((one) => Number(one.user_id) === person.id) : null;
    const where = seesHours.value ? whereabouts({ row, leave: person.on_leave }) : person.on_leave && !person.online ? 'leave' : isPersonOnline(person) ? 'in' : 'out';

    if (where === 'leave') return { where, tone: 'leave', says: awayLabel(person.on_leave) };
    if (!seesHours.value) return where === 'in' ? { where, tone: 'in', says: person.status_text || 'Online' } : { where, tone: 'off', says: person.last_seen_at ? `Seen ${timeAgo(person.last_seen_at)}` : 'Offline' };
    if (where === 'out') return { where, tone: 'off', says: 'Not in' };
    if (row.status === 'on_break') return { where, tone: 'warn', says: 'On a break' };

    return row.status === 'open' ? { where, tone: 'in', says: `In at ${formatClock(row.check_in_at)}` } : { where, tone: 'off', says: row.check_out_at ? `Left at ${formatClock(row.check_out_at)}` : 'Checked out' };
}

const people = computed(() => office.members.map((person) => {
    const record = employees.value.get(person.id) || {};

    return {
        ...person,
        ...record,
        manager: office.members.find((member) => member.id === record.manager_id)?.name || '',
        expiry_date: record.next_expiry?.date || '',
        now: todayOf(person),
        worked: hours.value.get(person.id) || 0,
    };
}));
const tabs = computed(() => [['all', 'Everyone'], ['in', seesHours.value ? 'In' : 'Online'], ['leave', 'On leave'], ['out', seesHours.value ? 'Not in' : 'Offline']]
    .map(([value, label]) => ({ value, label, count: people.value.filter((person) => value === 'all' || person.now.where === value).length })));
const departmentOptions = computed(() => [...new Set(people.value.map((person) => person.department).filter(Boolean))].sort()
    .map((name) => ({ value: name, label: name, count: people.value.filter((person) => person.department === name).length })));
const rows = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return people.value
        .filter((person) => (show.value === 'all' || person.now.where === show.value)
            && (!roles.value.length || roles.value.includes(person.role))
            && (!departments.value.length || departments.value.includes(person.department))
            && (!needle || `${person.name} ${person.email} ${person.title || ''} ${person.status_text || ''} ${person.employee_number || ''} ${person.department || ''}`.toLowerCase().includes(needle)))
        .sort((a, b) => a.name.localeCompare(b.name));
});
const filtered = computed(() => Boolean(search.value || roles.value.length || departments.value.length));
function clearFilters() {
    search.value = '';
    roles.value = [];
    departments.value = [];
}

/** Who is open beside the list. It is in the address, so going back and a refresh return to them. */
const selectedPerson = computed(() => people.value.find((person) => person.ref === route.query.person) || null);
function openPerson(person) {
    openBeside(router, route, 'person', person?.ref);
}
const setColumns = (on) => router.replace({ query: { ...route.query, view: on ? 'table' : undefined } });

/* Adding without an invite is for someone who owns this workspace and another one. */
const ownsAnother = computed(() => office.isOwner && auth.user.workspaces.some((item) => item.role === 'owner' && item.slug !== office.slug));

async function openAdd() {
    addForm.value = { person: null, from: null, role: 'member', permissions: [] };
    elsewhere.value = [];
    addOpen.value = true;
    elsewhereLoading.value = true;
    const slug = office.slug;
    try {
        const { data } = await api.get(`/workspaces/${slug}/members/elsewhere`);
        if (slug === office.slug) elsewhere.value = data.people;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Add from another workspace', detail: errorText(error), life: 3500 });
    } finally {
        elsewhereLoading.value = false;
    }
}

/* Start from what they have in the workspace they come from. The owner can change it before adding. */
function copyAccess(source) {
    addForm.value.from = source?.slug || null;
    addForm.value.role = source?.role === 'member' || !source ? 'member' : 'admin';
    addForm.value.permissions = [...(source?.permissions || [])];
}

async function addPerson() {
    const person = addForm.value.person;
    addBusy.value = true;
    try {
        await api.post(`/workspaces/${office.slug}/members`, {
            user_id: person.id,
            role: addForm.value.role,
            permissions: permissionsFor(addForm.value.role, addForm.value.permissions),
        });
        addOpen.value = false;
        await office.refreshMembers();
        toast.add({
            severity: 'success',
            summary: person.name,
            detail: `Added. ${office.workspace.name} is now in their workspace list.`,
            person,
            life: 4200,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Add from another workspace', detail: errorText(error), life: 3500 });
    } finally {
        addBusy.value = false;
    }
}

async function invite() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/invitations`, inviteForm.value);
        latestInvite.value = data.invitation;
        inviteForm.value = { email: '', role: 'member' };
        await office.refreshMembers();
        await copy(data.invitation.url, false);
        const url = data.invitation.url;
        toast.add({
            severity: 'success',
            summary: 'Invite ready',
            detail: 'The link is on the clipboard.',
            life: 4200,
            button: {
                title: 'Copy again',
                onClick: () => navigator.clipboard.writeText(url).catch(() => {}),
            },
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Invite', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}

async function copy(url, notify = true) {
    try {
        await navigator.clipboard.writeText(url);
        if (notify) {
            toast.add({ severity: 'success', summary: 'Link copied', life: 1800 });
        }
    } catch {
        if (notify) {
            toast.add({ severity: 'warn', summary: 'Copy unavailable', detail: url, life: 5000 });
        }
    }
}

/** On their own page, or in Payroll for someone who may see salaries and no employee details. */
function openPay(person) {
    router.push(office.can('employees.view') || person.id === auth.user.id
        ? { path: `/w/${office.slug}/members/${person.ref}`, hash: '#pay' }
        : { path: `/w/${office.slug}/payroll`, query: { tab: 'people', person: person.ref } });
}

async function startDm(person) {
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: person.id });
            router.push(`/w/${office.slug}/c/${data.slug}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Direct message', detail: errorText(error), life: 3000 });
    }
}

async function updateRole(role) {
    if (!selectedPerson.value || role === selectedPerson.value.role) return;
    roleBusy.value = true;
    try {
        await api.patch(`/workspaces/${office.slug}/members/${selectedPerson.value.id}`, { role });
        await office.refreshMembers();
        toast.add({
            severity: 'success',
            summary: selectedPerson.value.name,
            detail: `Now ${role}.`,
            person: selectedPerson.value,
            life: 2400,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Role', detail: errorText(error), life: 3000 });
    } finally {
        roleBusy.value = false;
    }
}

const extraAccess = (person) => permissionsFor(person.role, person.permissions);
const openAccess = (person) => router.push({ path: `/w/${office.slug}/members/access`, query: person ? { person: person.ref } : {} });

function canRemove(person) {
    if (person.role === 'owner') return false;

    return person.id === auth.user.id || office.manages || (office.can('people.remove') && person.role === 'member');
}

/* Whoever may remove someone may also reset their password and close the workspace for them. */
const canManageAccess = (person) => person.id !== auth.user.id && canRemove(person);
const accessBusy = ref('');

async function setAccess(person, on) {
    accessBusy.value = 'access';
    try {
        await api[on ? 'put' : 'delete'](`/workspaces/${office.slug}/members/${person.id}/access`);
        await office.refreshMembers();
        toast.add({
            severity: on ? 'success' : 'info',
            summary: person.name,
            detail: on ? 'They can open this workspace again.' : 'Access revoked. They are still a member, and nothing of theirs was deleted.',
            person,
            life: 4200,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: on ? 'Restore access' : 'Revoke access', detail: errorText(error), life: 4000 });
    } finally {
        accessBusy.value = '';
    }
}

function askRevoke(person) {
    confirm.require({
        message: `${person.name} cannot open ${office.workspace.name} until you restore their access. They stay a member, and their messages, attendance, leave and pay stay as they are. The attendance machine is not changed.`,
        header: 'Revoke access',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Revoke access', severity: 'danger' },
        accept: () => setAccess(person, false),
    });
}

function askReset(person) {
    confirm.require({
        message: `We email ${person.email} a link to choose a new password. Their current password stops working and they are signed out on every device. If they are also in another workspace, they only get the link.`,
        header: 'Reset password',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Reset password' },
        accept: async () => {
            accessBusy.value = 'password';
            try {
                const { data } = await api.post(`/workspaces/${office.slug}/members/${person.id}/password-reset`);
                toast.add({
                    severity: 'success',
                    summary: person.name,
                    detail: data.signed_out
                        ? `Signed out everywhere. The link is on its way to ${data.email}.`
                        : `The link is on its way to ${data.email}. They are also in another workspace, so their old password works until they use it.`,
                    person,
                    life: 6000,
                });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Reset password', detail: errorText(error), life: 5000 });
            } finally {
                accessBusy.value = '';
            }
        },
    });
}

/* What removing them does on the attendance machine is asked first, so it can be said before anyone agrees. */
async function askRemove(person) {
    removing.value = 'asking';
    let machine = null;
    let assets = [];
    try {
        const about = `/workspaces/${office.slug}/members/${person.id}`;
        const answers = await Promise.all([api.get(`${about}/machine`), api.get(`${about}/assets`)]);
        machine = answers[0].data;
        assets = answers[1].data.assets;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Remove person', detail: errorText(error), life: 3200 });

        return;
    } finally {
        removing.value = '';
    }
    blockToo.value = true;
    leaver.value = { person, machine, assets };
}

async function removeLeaver() {
    const { person, machine } = leaver.value;
    removing.value = 'removing';
    try {
        const { data } = await api.delete(`/workspaces/${office.slug}/members/${person.id}`, { data: { block_on_machine: blockToo.value } });
        leaver.value = null;
            await office.refreshMembers();
        const byHand = data.machine === 'by_hand' || (machine.on_machine && !blockToo.value);
        toast.add({
            severity: byHand ? 'warn' : 'info',
            summary: person.name,
            detail: byHand
                ? 'Removed from the workspace. They can still use the attendance machine until you block them in BioTime.'
                : data.machine === 'blocked'
                    ? 'Removed. The office computer will block them in BioTime. Settings, Attendance shows when it is done.'
                    : 'Removed from the workspace.',
            person,
            life: byHand ? 7000 : 4200,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Remove person', detail: errorText(error), life: 3200 });
    } finally {
        removing.value = '';
    }
}

/* The page of someone who leaves sends people here for it. */
watch(() => route.query.remove, (ref) => {
    const person = ref && office.members.find((member) => member.ref === ref);
    if (!ref) return;
    router.replace({ query: { ...route.query, remove: undefined } });
    if (person && person.id !== auth.user.id && canRemove(person)) askRemove(person);
    else toast.add({ severity: 'warn', summary: 'Remove person', detail: 'You cannot remove this person. Ask the owner or an admin.', life: 4000 });
}, { immediate: true });

function removePerson(person) {
    if (person.id !== auth.user.id) {
        askRemove(person);

        return;
    }
    confirm.require({
        message: `Leave this workspace? You can only rejoin with an invite.${office.workspace.assets?.mine ? ' You still have something of the company to return.' : ''}`,
        header: 'Leave workspace',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Leave', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(`/workspaces/${office.slug}/members/${person.id}`);
                            await auth.fetchMe();
                router.push('/app');
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Leave workspace', detail: errorText(error), life: 3200 });
            }
        },
    });
}

function revoke(invite) {
    confirm.require({
        message: `Revoke the invite for ${invite.email}?`,
        header: 'Revoke invite',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Revoke', severity: 'danger' },
        accept: async () => {
            await api.delete(`/workspaces/${office.slug}/invitations/${invite.id}`);
            if (latestInvite.value?.id === invite.id) {
                latestInvite.value = null;
            }
            await office.refreshMembers();
            toast.add({ severity: 'success', summary: 'Invite revoked', life: 2000 });
        },
    });
}
</script>

<template>
    <UiSplit>
        <UiBar>
            <UiSegment v-model="show" :options="tabs" aria-label="Who to show" />
            <template #end>
                <Button v-if="office.isOwner" label="Access" severity="secondary" @click="openAccess()" />
                <Button v-if="ownsAnother" label="Add from another workspace" severity="secondary" @click="openAdd" />
                <Button v-if="office.can('people.invite')" label="Invite" icon="pi pi-plus" @click="inviteOpen = true" />
            </template>
        </UiBar>
        <UiBar>
            <UiSearch v-model="search" placeholder="Find a person" />
            <UiPick v-if="departmentOptions.length" v-model="departments" label="Department" :options="departmentOptions" multiple />
            <UiPick v-model="roles" label="Role" :options="roleOptions" multiple />
            <Button v-if="office.can('employees.view')" label="Work details" icon="pi pi-table" severity="secondary" :aria-pressed="asTable" :class="{ 'is-on': asTable }" @click="setColumns(!asTable)" />
            <Button v-if="filtered" label="Clear filters" link @click="clearFilters" />
            <span class="count-note">{{ rows.length === people.length ? `${people.length} people` : `${rows.length} of ${people.length} people` }}</span>
        </UiBar>

        <div class="table-wrap">
            <DataTable
                :value="rows"
                data-key="id"
                paginator
                :rows="50"
                :always-show-paginator="false"
                sort-field="name"
                :sort-order="1"
                class="opens"
                :table-style="{ minWidth: asTable ? '1080px' : '340px' }"
                :row-class="(person) => ({ 'is-open': person.id === selectedPerson?.id })"
                @row-click="({ data }) => openPerson(data)"
            >
                <Column field="name" header="Name" sortable>
                    <template #body="{ data }">
                        <button type="button" class="who" :aria-label="`Open ${data.name}`" @click.stop="openPerson(data)">
                            <span class="presence-avatar" :class="{ online: isPersonOnline(data) }"><PersonAvatar :person="data" /></span>
                            <span class="two-lines"><strong>{{ data.name }}<span v-if="data.id === auth.user.id" class="muted"> (you)</span></strong><small>{{ [data.title || data.email, data.status_text].filter(Boolean).join(', ') }}</small></span>
                            <Tag v-if="data.access_revoked" value="No access" severity="danger" />
                        </button>
                    </template>
                </Column>
                <Column v-if="departmentOptions.length" field="department" header="Department" sortable class="wide-only" header-class="wide-only" />
                <template v-if="asTable">
                    <Column field="employee_number" header="Number" sortable />
                    <Column field="employment_type" header="Type" sortable><template #body="{ data }">{{ labelOf(EMPLOYMENT_TYPES, data.employment_type) }}</template></Column>
                    <Column field="manager" header="Manager" sortable />
                    <Column field="phone" header="Phone" />
                    <Column field="hired_on" header="Started" sortable><template #body="{ data }">{{ shortDay(data.hired_on) }}</template></Column>
                    <Column field="expiry_date" header="Next expiry" sortable>
                        <template #body="{ data }">
                            <span v-if="data.next_expiry" class="expiry">{{ data.next_expiry.label }}, {{ shortDay(data.next_expiry.date) }}<Tag v-if="expiryOf(data.next_expiry.date)" :value="expiryOf(data.next_expiry.date).label" :severity="expiryOf(data.next_expiry.date).severity" /></span>
                        </template>
                    </Column>
                    <Column v-if="office.can('employees.documents')" field="documents" header="Documents" sortable class="num" header-class="num" />
                </template>
                <template v-else>
                    <Column field="role" header="Role" sortable class="wide-only" header-class="wide-only"><template #body="{ data }"><span class="role" v-tooltip.top="extraAccess(data).map(permissionLabel).join(', ') || undefined">{{ data.role }}<template v-if="extraAccess(data).length"> +{{ extraAccess(data).length }}</template></span></template></Column>
                    <Column field="now.says" header="Today"><template #body="{ data }"><UiState :tone="data.now.tone">{{ data.now.says }}</UiState></template></Column>
                    <Column v-if="seesHours" field="worked" :header="formatMonth(month).split(' ')[0]" sortable class="num wide-only" header-class="num wide-only"><template #body="{ data }">{{ minutesLabel(data.worked) }}</template></Column>
                </template>
                <template #empty>Nobody matches these filters.</template>
            </DataTable>
        </div>

        <section v-if="office.can('people.invite') && (office.invitations.length || latestInvite)" class="invites">
            <h2 class="section-title">Invites that wait for an answer</h2>
            <p v-if="latestInvite" class="fresh"><i class="pi pi-check" aria-hidden="true" />The link for {{ latestInvite.email }} is ready. It works once and expires {{ formatFullDay(latestInvite.expires_at) }}.</p>
            <UiEmpty v-if="!office.invitations.length" icon="pi pi-envelope">No invites are open.</UiEmpty>
            <div class="rows">
                <div v-for="incoming in office.invitations" :key="incoming.id" class="invite">
                    <span class="mark"><i class="pi pi-envelope" aria-hidden="true" /></span>
                    <span class="two-lines"><strong>{{ incoming.email }}</strong><small>{{ incoming.role }}, expires {{ formatFullDay(incoming.expires_at) }}</small></span>
                    <span class="invite-do">
                        <Button label="Copy link" severity="secondary" size="small" @click="copy(incoming.url)" />
                        <Button label="QR code" severity="secondary" size="small" :aria-label="`QR code for ${incoming.email}`" @click="qrInviteId = incoming.id" />
                        <Button v-tooltip.top="'Revoke invite'" icon="pi pi-times" severity="secondary" size="small" aria-label="Revoke invite" @click="revoke(incoming)" />
                    </span>
                </div>
            </div>
        </section>

        <template v-if="selectedPerson" #peek>
            <PersonPeek
                :key="selectedPerson.id"
                :person="selectedPerson"
                :today="selectedPerson.now.says"
                :busy="roleBusy ? 'role' : accessBusy || removing"
                :can-manage="canManageAccess(selectedPerson)"
                :can-remove="canRemove(selectedPerson)"
                @close="openPerson(null)"
                @message="startDm(selectedPerson)"
                @pay="openPay(selectedPerson)"
                @role="updateRole"
                @access="openAccess(selectedPerson)"
                @reset="askReset(selectedPerson)"
                @revoke="askRevoke(selectedPerson)"
                @restore="setAccess(selectedPerson, true)"
                @remove="removePerson(selectedPerson)"
            />
        </template>
    </UiSplit>

        <QrDialog
            :visible="Boolean(qrInvite)"
            :value="qrInvite?.url"
            title="Invite QR code"
            detail="Scan it with the SmackChat app or the phone’s camera."
            :caption="qrInvite?.email"
            @update:visible="qrInviteId = null"
        >
            <p v-if="qrInvite" class="fine">Only for this person. It works once and expires {{ formatFullDay(qrInvite.expires_at) }}.</p>
        </QrDialog>

        <Dialog v-model:visible="inviteOpen" modal :style="{ width: '30rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <div><strong>Invite someone</strong><small>They join this workspace with the role you choose.</small></div>
                </div>
            </template>
            <form class="form-stack" @submit.prevent="invite">
                <div class="field"><label for="invite-email">Work email</label><InputText id="invite-email" v-model="inviteForm.email" type="email" fluid autofocus /></div>
                <div class="field">
                    <label for="invite-role">Role</label>
                    <Select v-model="inviteForm.role" input-id="invite-role" :options="invitableRoles" option-label="label" option-value="value" fluid />
                </div>
                <p class="fine">Admins can manage people and channels. Members can chat and file their own hours, and the owner can give them extra access once they join.</p>
                <div class="dialog-actions">
                    <Button label="Close" severity="secondary" type="button" @click="inviteOpen = false" />
                    <Button type="submit" label="Create invite" icon="pi pi-send" :loading="busy" :disabled="!inviteForm.email" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="addOpen" modal :style="{ width: '36rem' }" class="smack-dialog access-dialog">
            <template #header>
                <div class="dialog-title">
                    <div><strong>Add from another workspace</strong><small>Someone from a workspace you own. Same account, no invite.</small></div>
                </div>
            </template>
            <div class="form-stack">
                <div class="field">
                    <label for="add-person">Person</label>
                    <Select
                        v-model="addForm.person"
                        input-id="add-person"
                        :options="elsewhere"
                        option-label="name"
                        :filter-fields="['name', 'email']"
                        :loading="elsewhereLoading"
                        :placeholder="elsewhereLoading ? 'Loading…' : 'Choose someone'"
                        empty-message="Everyone in your other workspaces is already here."
                        filter
                        fluid
                        @update:model-value="copyAccess($event?.in[0])"
                    >
                        <template #option="slotProps">
                            <div class="select-person">
                                <PersonAvatar :person="slotProps.option" />
                                <span><strong>{{ slotProps.option.name }}</strong><small>{{ slotProps.option.in.map((item) => item.workspace).join(', ') }}</small></span>
                            </div>
                        </template>
                    </Select>
                </div>
                <template v-if="addForm.person">
                    <div v-if="addForm.person.in.length > 1" class="field">
                        <label for="add-from">Copy access from</label>
                        <Select
                            :model-value="addForm.from"
                            input-id="add-from"
                            :options="addForm.person.in"
                            option-label="workspace"
                            option-value="slug"
                            fluid
                            @update:model-value="copyAccess(addForm.person.in.find((item) => item.slug === $event))"
                        />
                    </div>
                    <div class="field">
                        <label for="add-role">Role in {{ office.workspace.name }}</label>
                        <Select v-model="addForm.role" input-id="add-role" :options="inviteRoles" option-label="label" option-value="value" fluid />
                    </div>
                    <p class="fine">
                        This starts from what they have in {{ addForm.person.in.find((item) => item.slug === addForm.from)?.workspace }}. Change it here if this workspace should differ. Later changes in one workspace do not change the other.
                    </p>
                </template>
            </div>
            <template v-if="addForm.person">
                <p v-if="addForm.role === 'admin'" class="fine">An admin can do everything here except what stays with the owner. Payroll and approving employee documents are separate: turn on what they should have.</p>
                <AccessSwitches v-model="addForm.permissions" :role="addForm.role" name="add-access" />
                <div v-if="office.workspace.location_guards_login" class="settings-note">
                    <i class="pi pi-exclamation-circle" />
                    <span>Signing in to {{ office.workspace.name }} is only allowed at the office. Once added, that also applies when they sign in to their account.</span>
                </div>
                <p class="fine">They can read messages sent before today once someone who is already here has the app open.</p>
            </template>
            <template #footer>
                <Button label="Cancel" severity="secondary" @click="addOpen = false" />
                <Button label="Add to workspace" icon="pi pi-check" :loading="addBusy" :disabled="!addForm.person" @click="addPerson" />
            </template>
        </Dialog>

        <Dialog :visible="!!leaver" modal :style="{ width: '30rem' }" class="smack-dialog" @update:visible="leaver = null">
            <template #header>
                <div class="dialog-title">
                    <div><strong>Remove {{ leaver?.person.name }}?</strong><small>They lose access to this workspace at once.</small></div>
                </div>
            </template>
            <template v-if="leaver">
                <div v-if="leaver.assets.length" class="settings-note">
                    <i class="pi pi-box" />
                    <span>They still have {{ leaver.assets.slice(0, 5).map((asset) => `${asset.name} (${asset.tag})`).join(', ') }}{{ leaver.assets.length > 5 ? ` and ${leaver.assets.length - 5} more` : '' }}. Take back what you can now. The rest stays under Assets as to be returned.</span>
                </div>
                <div v-if="leaver.machine.on_machine && leaver.machine.takes_changes" class="machine-block">
                    <Checkbox v-model="blockToo" binary input-id="block-too" aria-describedby="block-too-help" />
                    <label for="block-too">Also block them on the attendance machine
                        <small id="block-too-help">The office computer does this in BioTime, usually within a minute. A machine that is offline may still accept them until it is back.</small>
                    </label>
                </div>
                <div v-else-if="leaver.machine.on_machine" class="settings-note">
                    <i class="pi pi-exclamation-circle" />
                    <span>They are on the attendance machine, and SmackChat cannot change BioTime there. Block them in BioTime as well, or the machine still accepts them.</span>
                </div>
                <div v-else-if="leaver.machine.uses_machines" class="settings-note">
                    <i class="pi pi-info-circle" />
                    <span>They are not matched to anyone on the attendance machine. If they use it, block them in BioTime as well.</span>
                </div>
            </template>
            <template #footer>
                <Button label="Cancel" severity="secondary" @click="leaver = null" />
                <Button label="Remove" severity="danger" :loading="removing === 'removing'" @click="removeLeaver" />
            </template>
        </Dialog>
</template>

<style scoped>
.role { text-transform: capitalize; }

.expiry {
    display: inline-flex;
    align-items: center;
    gap: 8px;
}

.access-dialog .fine { margin-top: 14px; }

.is-on.p-button.p-component { border-color: var(--primary); }

.invites { padding: 28px var(--edge) 0; }
.invites .section-title { margin-bottom: 8px; }

.fresh {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    color: var(--primary);
}

.invite {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 10px;
    padding: 9px 0;
}

.invite small::first-letter { text-transform: uppercase; }
.invite .two-lines { flex: 1 1 180px; }

.invite-do {
    display: flex;
    gap: 8px;
}

/* In the dialog that removes someone. */
.machine-block {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin-top: 12px;
}

.machine-block label { font-weight: 500; }

.machine-block small {
    display: block;
    color: var(--muted);
    font-weight: 400;
    line-height: 1.45;
}
</style>
