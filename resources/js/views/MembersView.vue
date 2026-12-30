<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import AccessSwitches from '@/components/AccessSwitches.vue';
import MachineAccess from '@/components/MachineAccess.vue';
import QrDialog from '@/components/QrDialog.vue';
import { EMPLOYMENT_TYPES, expiryOf, labelOf, shortDay } from '@/lib/employees';
import { awayLabel } from '@/lib/leave';
import { permissionLabel, permissionsFor } from '@/lib/permissions';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { formatFullDay, isoDate, timeAgo } from '@/time';

const office = useOfficeStore();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();

const search = ref('');
const roleFilter = ref(null);
const inviteOpen = ref(false);
const personOpen = ref(false);
const selectedPerson = ref(null);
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

const roleOptions = [
    { label: 'All roles', value: null },
    { label: 'Owner', value: 'owner' },
    { label: 'Admin', value: 'admin' },
    { label: 'Member', value: 'member' },
];
const inviteRoles = [
    { label: 'Member', value: 'member' },
    { label: 'Admin', value: 'admin' },
];
/* Someone who may only invite cannot make an admin. */
const invitableRoles = computed(() => (office.manages ? inviteRoles : inviteRoles.filter((role) => role.value === 'member')));

/* The table is for people who handle employee records. It is in the address, so going back returns to it. */
const viewOptions = [{ label: 'Cards', value: 'cards' }, { label: 'Table', value: 'table' }];
const asTable = computed(() => route.query.view === 'table' && office.can('employees.view'));
const employees = ref(new Map());
const employeesLoading = ref(false);
const tableRows = computed(() => filteredMembers.value.map((person) => {
    const record = employees.value.get(person.id) || {};

    return { ...person, ...record, manager: office.members.find((member) => member.id === record.manager_id)?.name || '', expiry_date: record.next_expiry?.date || '' };
}));

watch(asTable, async (on) => {
    if (!on) return;
    employeesLoading.value = true;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/employees`);
        employees.value = new Map(data.employees.map((row) => [row.user_id, row]));
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Employees', detail: errorText(error), life: 3500 });
    } finally {
        employeesLoading.value = false;
    }
}, { immediate: true });

function openRecord(person) {
    personOpen.value = false;
    router.push(`/w/${office.slug}/members/${person.ref}`);
}

const isPersonOnline = (person) => Boolean(person && (person.id === auth.user?.id || person.online));

const filteredMembers = computed(() => office.members
    .filter((person) => (roleFilter.value ? person.role === roleFilter.value : true))
    .filter((person) => {
        const needle = search.value.trim().toLowerCase();
        if (!needle) return true;
        const record = asTable.value ? employees.value.get(person.id) : null;

        return `${person.name} ${person.email} ${person.title || ''} ${person.status_text || ''} ${record?.employee_number || ''} ${record?.department || ''}`.toLowerCase().includes(needle);
    })
    .sort((a, b) => Number(isPersonOnline(b)) - Number(isPersonOnline(a)) || a.name.localeCompare(b.name)));
const stats = computed(() => ({
    seats: office.members.length,
    online: office.onlineMembers.length,
    admins: office.members.filter((person) => person.role === 'owner' || person.role === 'admin').length,
    pending: office.invitations.length,
}));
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

const roleSeverity = (role) => (role === 'owner' ? 'contrast' : role === 'admin' ? 'warn' : 'secondary');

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

function openPerson(person) {
    selectedPerson.value = { ...person };
    personOpen.value = true;
}

/** On their own page, or in Payroll for someone who may see salaries and no employee details. */
function openPay(person) {
    personOpen.value = false;
    router.push(office.can('employees.view') || person.id === auth.user.id
        ? { path: `/w/${office.slug}/members/${person.ref}`, hash: '#pay' }
        : { path: `/w/${office.slug}/payroll`, query: { tab: 'people', person: person.ref } });
}

async function startDm(person) {
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: person.id });
        personOpen.value = false;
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
        selectedPerson.value.role = role;
        selectedPerson.value.permissions = [];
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

const extraAccess = (person) => (person ? permissionsFor(person.role, person.permissions) : []);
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
        if (selectedPerson.value?.id === person.id) selectedPerson.value = { ...(office.members.find((row) => row.id === person.id) || person) };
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
        icon: 'pi pi-lock',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        acceptProps: { label: 'Revoke access', severity: 'danger' },
        accept: () => setAccess(person, false),
    });
}

function askReset(person) {
    confirm.require({
        message: `We email ${person.email} a link to choose a new password. Their current password stops working and they are signed out on every device. If they are also in another workspace, they only get the link.`,
        header: 'Reset password',
        icon: 'pi pi-key',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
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
        personOpen.value = false;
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
        icon: 'pi pi-sign-out',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        acceptProps: { label: 'Leave', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(`/workspaces/${office.slug}/members/${person.id}`);
                personOpen.value = false;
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
        icon: 'pi pi-times-circle',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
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
    <div class="page members-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">People <span class="dot-sep">·</span> {{ office.workspace.name }}</p>
                <h1 class="display-title">Who is in the room</h1>
                <p class="lede">Find a teammate, see who is around, and manage the people who share this workspace.</p>
            </div>
            <div class="page-tools">
                <Button v-if="office.isOwner" label="Access" icon="pi pi-key" severity="secondary" outlined @click="openAccess()" />
                <Button
                    v-if="ownsAnother"
                    label="Add from another workspace"
                    icon="pi pi-arrow-right-arrow-left"
                    severity="secondary"
                    outlined
                    @click="openAdd"
                />
                <Button
                    v-if="office.can('people.invite')"
                    label="Invite people"
                    icon="pi pi-user-plus"
                    @click="inviteOpen = true"
                />
            </div>
        </header>

        <div class="stat-strip">
            <div class="stat-card">
                <span class="stat-icon"><i class="pi pi-users" /></span>
                <div><strong>{{ stats.seats }}</strong><small>Seats in workspace</small></div>
            </div>
            <div class="stat-card">
                <span class="stat-icon green"><i class="pi pi-circle-fill" /></span>
                <div><strong>{{ stats.online }}</strong><small>Online right now</small></div>
            </div>
            <div class="stat-card">
                <span class="stat-icon amber"><i class="pi pi-shield" /></span>
                <div><strong>{{ stats.admins }}</strong><small>Owner and admins</small></div>
            </div>
            <div class="stat-card">
                <span class="stat-icon blue"><i class="pi pi-envelope" /></span>
                <div><strong>{{ stats.pending }}</strong><small>Pending invites</small></div>
            </div>
        </div>

        <section class="panel directory-panel">
            <header class="directory-tools">
                <IconField class="directory-search">
                    <InputIcon class="pi pi-search" />
                    <InputText v-model="search" placeholder="Search people, email, or role…" fluid />
                </IconField>
                <Select v-model="roleFilter" :options="roleOptions" option-label="label" option-value="value" class="role-filter" />
                <Tag :value="`${filteredMembers.length} shown`" severity="secondary" />
                <SelectButton
                    v-if="office.can('employees.view')"
                    :model-value="asTable ? 'table' : 'cards'"
                    :options="viewOptions"
                    option-label="label"
                    option-value="value"
                    :allow-empty="false"
                    aria-label="Show people as"
                    @update:model-value="router.replace({ query: $event === 'table' ? { view: 'table' } : {} })"
                />
            </header>

            <DataTable v-if="asTable" :value="tableRows" :loading="employeesLoading" data-key="id" paginator :rows="25" :always-show-paginator="false" removable-sort scrollable class="attendance-table">
                <Column field="name" header="Person" sortable>
                    <template #body="{ data }">
                        <button type="button" class="table-person employee-open" @click="openRecord(data)">
                            <PersonAvatar :person="data" />
                            <span><strong>{{ data.name }}</strong><small>{{ data.title || data.email }}</small></span>
                        </button>
                        <Tag v-if="data.access_revoked" value="No access" icon="pi pi-lock" severity="danger" />
                    </template>
                </Column>
                <Column field="employee_number" header="Number" sortable><template #body="{ data }">{{ data.employee_number || '—' }}</template></Column>
                <Column field="department" header="Department" sortable><template #body="{ data }">{{ data.department || '—' }}</template></Column>
                <Column field="employment_type" header="Type" sortable><template #body="{ data }">{{ labelOf(EMPLOYMENT_TYPES, data.employment_type) || '—' }}</template></Column>
                <Column field="manager" header="Manager" sortable><template #body="{ data }">{{ data.manager || '—' }}</template></Column>
                <Column field="phone" header="Phone"><template #body="{ data }">{{ data.phone || '—' }}</template></Column>
                <Column field="hired_on" header="Started" sortable><template #body="{ data }">{{ shortDay(data.hired_on) || '—' }}</template></Column>
                <Column field="expiry_date" header="Next expiry" sortable>
                    <template #body="{ data }">
                        <span v-if="data.next_expiry" class="employee-expiry">
                            <span>{{ data.next_expiry.label }}, {{ shortDay(data.next_expiry.date) }}</span>
                            <Tag v-if="expiryOf(data.next_expiry.date)" :value="expiryOf(data.next_expiry.date).label" :severity="expiryOf(data.next_expiry.date).severity" />
                        </span>
                        <template v-else>—</template>
                    </template>
                </Column>
                <Column v-if="office.can('employees.documents')" field="documents" header="Documents" sortable />
                <template #empty><div class="table-empty"><i class="pi pi-users" /><p>No people match.</p></div></template>
            </DataTable>

            <div v-else class="people-grid">
                <article
                    v-for="person in filteredMembers"
                    :key="person.id"
                    class="person-card"
                    :class="{ me: person.id === auth.user.id }"
                >
                    <div class="person-top">
                        <span class="presence-avatar" :class="{ online: isPersonOnline(person) }">
                            <PersonAvatar :person="person" size="large" />
                        </span>
                        <div class="person-copy">
                            <strong>{{ person.name }} <span v-if="person.id === auth.user.id" class="you-tag">you</span></strong>
                            <small>{{ person.title || person.email }}</small>
                        </div>
                        <Tag v-if="person.access_revoked" value="No access" icon="pi pi-lock" severity="danger" />
                        <Tag
                            v-else
                            :value="extraAccess(person).length ? `${person.role} +${extraAccess(person).length}` : person.role"
                            :severity="roleSeverity(person.role)"
                            v-tooltip.top="extraAccess(person).map(permissionLabel).join(', ')"
                        />
                    </div>

                    <p class="person-status">
                        <span class="status-dot" :class="{ online: isPersonOnline(person) }" />
                        <span v-if="person.on_leave" class="person-away">On leave · {{ awayLabel(person.on_leave) }}</span>
                        <template v-else>{{ person.status_text || (isPersonOnline(person) ? 'Online now' : person.last_seen_at ? `Last seen ${timeAgo(person.last_seen_at)}` : 'Away') }}</template>
                    </p>

                    <div class="person-foot">
                        <span class="person-joined">Joined {{ person.joined_at ? shortDay(isoDate(new Date(person.joined_at))) : 'recently' }}</span>
                        <div>
                            <Button
                                v-if="person.id !== auth.user.id"
                                icon="pi pi-send"
                                text
                                rounded
                                size="small"
                                aria-label="Send direct message"
                                v-tooltip.top="'Message'"
                                @click="startDm(person)"
                            />
                            <Button v-else label="My details" icon="pi pi-id-card" severity="secondary" outlined rounded size="small" class="person-mine" @click="openRecord(person)" />
                            <Button icon="pi pi-ellipsis-h" text rounded size="small" aria-label="Person details" @click="openPerson(person)" />
                        </div>
                    </div>
                </article>
                <div v-if="!filteredMembers.length" class="empty-state">
                    <i class="pi pi-users" />
                    <h2>No people match</h2>
                    <p>Try another name or clear the role filter.</p>
                </div>
            </div>
        </section>

        <section v-if="office.can('people.invite') && office.invitations.length" class="panel invites-panel">
            <header class="card-head">
                <div><p class="card-kicker">Invites</p><h2>Waiting on an answer</h2></div>
                <Tag :value="`${office.invitations.length} pending`" severity="warn" />
            </header>
            <ul class="invite-list">
                <li v-for="incoming in office.invitations" :key="incoming.id">
                    <span class="stat-icon blue"><i class="pi pi-envelope" /></span>
                    <span class="invite-copy">
                        <strong>{{ incoming.email }}</strong>
                        <small>{{ incoming.role }} · expires {{ formatFullDay(incoming.expires_at) }}</small>
                    </span>
                    <Tag :value="incoming.role" severity="secondary" />
                    <Button label="Copy link" icon="pi pi-copy" text size="small" @click="copy(incoming.url)" />
                    <Button label="QR code" icon="pi pi-qrcode" text size="small" :aria-label="`QR code for ${incoming.email}`" @click="qrInviteId = incoming.id" />
                    <Button icon="pi pi-times" text rounded size="small" severity="danger" aria-label="Revoke invite" @click="revoke(incoming)" />
                </li>
            </ul>
        </section>

        <section v-if="latestInvite" class="panel latest-invite">
            <div class="latest-invite-copy">
                <span class="stat-icon green"><i class="pi pi-check" /></span>
                <div>
                    <strong>Invite ready for {{ latestInvite.email }}</strong>
                    <small>Share this private link. It expires {{ formatFullDay(latestInvite.expires_at) }}.</small>
                </div>
            </div>
            <div class="latest-invite-link">
                <InputText :model-value="latestInvite.url" readonly fluid />
                <Button icon="pi pi-copy" label="Copy" @click="copy(latestInvite.url)" />
                <Button icon="pi pi-qrcode" label="QR code" severity="secondary" outlined @click="qrInviteId = latestInvite.id" />
            </div>
        </section>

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
                    <span class="dialog-icon"><i class="pi pi-user-plus" /></span>
                    <div><strong>Invite someone</strong><small>They join this workspace with the role you choose.</small></div>
                </div>
            </template>
            <form class="form-stack" @submit.prevent="invite">
                <FloatLabel variant="on">
                    <InputText id="invite-email" v-model="inviteForm.email" type="email" fluid />
                    <label for="invite-email">Work email</label>
                </FloatLabel>
                <div class="field">
                    <label>Role</label>
                    <Select v-model="inviteForm.role" :options="invitableRoles" option-label="label" option-value="value" fluid />
                </div>
                <p class="fine">Admins can manage people and channels. Members can chat and file their own hours, and the owner can give them extra access once they join.</p>
                <div class="dialog-actions">
                    <Button label="Close" text severity="secondary" type="button" @click="inviteOpen = false" />
                    <Button type="submit" label="Create invite" icon="pi pi-send" :loading="busy" :disabled="!inviteForm.email" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="addOpen" modal :style="{ width: '36rem' }" class="smack-dialog access-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-arrow-right-arrow-left" /></span>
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
                <Button label="Cancel" text severity="secondary" @click="addOpen = false" />
                <Button label="Add to workspace" icon="pi pi-check" :loading="addBusy" :disabled="!addForm.person" @click="addPerson" />
            </template>
        </Dialog>

        <Dialog v-model:visible="personOpen" modal :style="{ width: '32rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-user" /></span>
                    <div><strong>Person details</strong><small>Presence, role, and a shortcut to message.</small></div>
                </div>
            </template>
            <div v-if="selectedPerson" class="person-detail">
                <div class="person-detail-head">
                    <span class="presence-avatar" :class="{ online: isPersonOnline(selectedPerson) }">
                        <PersonAvatar :person="selectedPerson" size="xlarge" />
                    </span>
                    <div>
                        <h2>{{ selectedPerson.name }}</h2>
                        <p>{{ selectedPerson.title || 'Teammate' }} · <span :class="{ 'presence-on': isPersonOnline(selectedPerson) }">{{ isPersonOnline(selectedPerson) ? 'Online now' : 'Away' }}</span></p>
                    </div>
                    <Tag :value="selectedPerson.role" :severity="roleSeverity(selectedPerson.role)" />
                </div>

                <div class="detail-rows">
                    <div><span>Email</span><strong>{{ selectedPerson.email }}</strong></div>
                    <div><span>Status</span><strong>{{ selectedPerson.status_text || 'No status set' }}</strong></div>
                    <div><span>Joined</span><strong>{{ selectedPerson.joined_at ? formatFullDay(selectedPerson.joined_at) : 'Recently' }}</strong></div>
                    <div><span>Role</span><strong>{{ selectedPerson.role }}</strong></div>
                </div>

                <div v-if="office.isOwner && selectedPerson.role !== 'owner'" class="field role-field">
                    <label>Change role</label>
                    <Select
                        :model-value="selectedPerson.role"
                        :options="inviteRoles"
                        option-label="label"
                        option-value="value"
                        :loading="roleBusy"
                        fluid
                        @update:model-value="updateRole"
                    />
                </div>

                <div v-if="office.isOwner && selectedPerson.role !== 'owner'" class="setting access-summary">
                    <div class="setting-copy">
                        <strong>Extra access</strong>
                        <small>{{ extraAccess(selectedPerson).length ? extraAccess(selectedPerson).map(permissionLabel).join(', ') : selectedPerson.role === 'admin' ? 'None. Admins do not see payroll or approve employee documents unless you give it to them.' : 'None. Give this person only what their job needs, without making them an admin.' }}</small>
                    </div>
                    <div class="setting-control">
                        <Button :label="extraAccess(selectedPerson).length ? 'Change' : 'Give access'" icon="pi pi-key" size="small" severity="secondary" outlined @click="openAccess(selectedPerson)" />
                    </div>
                </div>

                <div v-if="office.workspace.payroll?.enabled && office.can('payroll.view')" class="setting access-summary">
                    <div class="setting-copy">
                        <strong>Pay</strong>
                        <small>Salary, overtime, bank details, loans and payslips.</small>
                    </div>
                    <div class="setting-control">
                        <Button label="Open" icon="pi pi-wallet" size="small" severity="secondary" outlined :aria-label="`Open the pay of ${selectedPerson.name}`" @click="openPay(selectedPerson)" />
                    </div>
                </div>

                <template v-if="canManageAccess(selectedPerson)">
                    <div class="setting access-summary">
                        <div class="setting-copy">
                            <strong>Password</strong>
                            <small>Emails them a link to choose a new one. You do not see it.</small>
                        </div>
                        <div class="setting-control">
                            <Button label="Reset password" icon="pi pi-key" size="small" severity="secondary" outlined :loading="accessBusy === 'password'" :disabled="!!accessBusy" @click="askReset(selectedPerson)" />
                        </div>
                    </div>
                    <div class="setting access-summary">
                        <div class="setting-copy">
                            <strong>{{ selectedPerson.access_revoked ? 'Access is revoked' : 'Access to this workspace' }}</strong>
                            <small>{{ selectedPerson.access_revoked ? 'They cannot open this workspace. They are still a member, and everything of theirs is kept.' : 'Close the workspace for them without removing them. You can undo this.' }}</small>
                        </div>
                        <div class="setting-control">
                            <Button v-if="selectedPerson.access_revoked" label="Restore access" icon="pi pi-lock-open" size="small" :loading="accessBusy === 'access'" :disabled="!!accessBusy" @click="setAccess(selectedPerson, true)" />
                            <Button v-else label="Revoke access" icon="pi pi-lock" size="small" severity="danger" outlined :loading="accessBusy === 'access'" :disabled="!!accessBusy" @click="askRevoke(selectedPerson)" />
                        </div>
                    </div>
                </template>

                <MachineAccess v-if="office.can('attendance.setup')" :key="selectedPerson.id" :person="selectedPerson" />

                <div class="dialog-actions">
                    <Button
                        v-if="office.can('employees.view') || selectedPerson.id === auth.user.id"
                        label="Employee details"
                        icon="pi pi-id-card"
                        severity="secondary"
                        outlined
                        @click="openRecord(selectedPerson)"
                    />
                    <Button
                        v-if="selectedPerson.id !== auth.user.id"
                        label="Send message"
                        icon="pi pi-send"
                        @click="startDm(selectedPerson)"
                    />
                    <Button
                        v-if="canRemove(selectedPerson)"
                        :label="selectedPerson.id === auth.user.id ? 'Leave workspace' : 'Remove'"
                        icon="pi pi-sign-out"
                        severity="danger"
                        outlined
                        :loading="removing === 'asking'"
                        @click="removePerson(selectedPerson)"
                    />
                </div>
            </div>
        </Dialog>

        <Dialog :visible="!!leaver" modal :style="{ width: '30rem' }" class="smack-dialog" @update:visible="leaver = null">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-sign-out" /></span>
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
                <Button label="Cancel" text severity="secondary" @click="leaver = null" />
                <Button label="Remove" severity="danger" :loading="removing === 'removing'" @click="removeLeaver" />
            </template>
        </Dialog>
    </div>
</template>
