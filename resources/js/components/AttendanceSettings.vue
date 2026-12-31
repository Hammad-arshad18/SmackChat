<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import MachineOffices from '@/components/MachineOffices.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiState from '@/components/ui/UiState.vue';
import { changeLabel, changeText, isOpen } from '@/lib/machine';
import { createPoll } from '@/lib/poll';
import { useOfficeStore } from '@/stores/office';
import { timeAgo } from '@/time';
import { useToast } from '@/toast';

const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

const data = ref(null);
const employees = ref([]);
const failed = ref('');
const busy = ref('');
// The office that is being added (no id) or renamed.
const naming = ref(null);
const token = ref('');
const tokenOffice = ref(null);
const newServer = ref(false);
const copied = ref(false);
const shown = ref('unmatched');
const search = ref('');
const moved = ref(null);
// The connector reports every minute, so the page keeps up by itself.
const poll = createPoll(async () => {
    if (!await load(true)) throw new Error('Offices did not load.');
}, ({ hidden }) => (hidden ? null : employees.value.some((row) => isOpen(row.change)) ? 15000 : 30000));

const types = [
    { label: 'SmackChat', value: 'app' },
    { label: 'Machine', value: 'machine' },
    { label: 'Both', value: 'both' },
];
const typeHelp = {
    app: 'People use the buttons in SmackChat.',
    machine: 'Only the attendance machine counts. The buttons are turned off.',
    both: 'Either one counts. The earliest check-in and the latest check-out win.',
};
const statuses = {
    waiting: { label: 'Waiting for the connector', tone: 'off' },
    working: { label: 'Syncing', tone: 'in' },
    paused: { label: 'Paused', tone: 'warn' },
    problem: { label: 'Needs attention', tone: 'warn' },
    silent: { label: 'Not connected', tone: 'danger' },
};
const TONES = { success: 'in', secondary: 'off', warn: 'warn', danger: 'danger' };

const offices = computed(() => data.value?.offices || []);
const people = computed(() => office.members.map((person) => ({ id: person.id, name: person.name })));
const firstOfficeId = computed(() => offices.value[0]?.id);
const officeOf = (person) => person.office_id ?? firstOfficeId.value;
const suggestions = computed(() => employees.value.filter((row) => !row.user_id && !row.blocked && row.suggested_user_id));
const filters = [
    { label: 'Not matched', value: 'unmatched' },
    { label: 'All', value: 'all' },
    { label: 'Removed', value: 'removed' },
];
const nobody = { unmatched: 'Everyone is matched.', all: 'Nobody is on the machine.', removed: 'Nobody has been removed from the machine.' };
const shownEmployees = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return employees.value
        .filter((row) => row.blocked === (shown.value === 'removed') && (shown.value !== 'unmatched' || !row.user_id))
        .filter((row) => !needle || `${row.name} ${row.code} ${row.department || ''}`.toLowerCase().includes(needle));
});

onMounted(async () => {
    await load();
    poll.start();
});
onBeforeUnmount(() => poll.stop());

const url = (path) => `/workspaces/${office.slug}/${path}`;

async function load(quiet = false) {
    try {
        const { data: next } = await api.get(url('offices'));
        const more = next.employees !== data.value?.employees || next.unmatched !== data.value?.unmatched
            || next.changes.some((row, index) => row.id !== data.value?.changes[index]?.id || row.status !== data.value.changes[index].status);
        data.value = next;
        failed.value = '';
        if (more) await loadEmployees();

        return true;
    } catch (error) {
        if (!quiet) failed.value = errorText(error);

        return false;
    }
}

async function loadEmployees() {
    const { data: next } = await api.get(url('attendance/employees'));
    employees.value = next.employees;
}

/** Runs one change, shows what went wrong, and puts the page back in step with the server. */
async function change(key, action, done) {
    busy.value = key;
    try {
        const response = await action();
        if (response?.data?.offices) data.value = response.data;
        if (done) toast.add({ severity: 'success', summary: 'Attendance', detail: done, life: 2600 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Attendance', detail: errorText(error), life: 4500 });
        await load(true);

        return false;
    } finally {
        busy.value = '';
    }
}

function setType(row, type) {
    if (!type || type === row.attendance_type) return;
    const apply = async () => {
        if (await change(`type-${row.id}`, () => api.patch(url(`offices/${row.id}`), { attendance_type: type }), `${row.name} now uses ${types.find((item) => item.value === type).label}.`)) {
            const { data: next } = await api.get(`/workspaces/${office.slug}`);
            office.workspace = { ...office.workspace, ...next.workspace };
        }
    };

    if (type !== 'machine' || row.connector?.status === 'working') {
        apply();

        return;
    }

    confirm.require({
        header: 'The machine is not connected yet',
        message: `If ${row.name} switches now, nobody there can punch in SmackChat and no machine punches will show until its connector is syncing.`,
        acceptLabel: 'Switch anyway',
        rejectLabel: 'Cancel',
        rejectProps: { severity: 'secondary' },
        accept: apply,
    });
}

async function saveName() {
    const { id } = naming.value;
    const body = { name: naming.value.name.trim() };
    if (await change('name', () => (id ? api.patch(url(`offices/${id}`), body) : api.post(url('offices'), body)), id ? undefined : 'Office added.')) naming.value = null;
}

function removeOffice(row) {
    confirm.require({
        header: `Delete ${row.name}?`,
        message: 'Its connector token stops working.',
        acceptLabel: 'Delete',
        rejectLabel: 'Cancel',
        acceptProps: { severity: 'danger' },
        rejectProps: { severity: 'secondary' },
        accept: () => change(`remove-${row.id}`, () => api.delete(url(`offices/${row.id}`)), 'Office deleted.'),
    });
}

function askToken(row) {
    tokenOffice.value = row;
    token.value = '';
    newServer.value = false;
    copied.value = false;
}

async function createToken() {
    await change('token', async () => {
        const { data: made } = await api.post(url(`offices/${tokenOffice.value.id}/token`), { new_server: newServer.value });
        token.value = made.token;
    });
    await load(true);
}

async function copyToken() {
    try {
        await navigator.clipboard.writeText(token.value);
        copied.value = true;
    } catch {
        toast.add({ severity: 'warn', summary: 'Copy', detail: 'Select the token and copy it yourself.', life: 3500 });
    }
}

function closeToken() {
    tokenOffice.value = null;
    token.value = '';
}

function cancelToken(row) {
    confirm.require({
        header: `Cancel the token for ${row.name}?`,
        message: 'Its connector stops at once. Punches already here stay.',
        acceptLabel: 'Cancel token',
        rejectLabel: 'Keep it',
        acceptProps: { severity: 'danger' },
        rejectProps: { severity: 'secondary' },
        accept: () => change(`cancel-${row.id}`, () => api.delete(url(`offices/${row.id}/token`)), 'Token cancelled.'),
    });
}

function newComputer(row) {
    confirm.require({
        header: 'Allow a new computer?',
        message: `The next computer to use ${row.name}'s token is locked to it. ${row.connector.computer || 'The current one'} stops working.`,
        acceptLabel: 'Allow',
        rejectLabel: 'Cancel',
        rejectProps: { severity: 'secondary' },
        accept: () => change(`computer-${row.id}`, () => api.post(url(`offices/${row.id}/new-computer`)), 'The next computer to connect will be used.'),
    });
}

async function place(person, officeId) {
    if (await change(`place-${person.id}`, () => api.put(url(`members/${person.id}/office`), { office_id: officeId }))) {
        await Promise.all([office.refreshMembers(), load(true)]);
        await askMachines(person, officeId);
    }
}

/* Their own office changed. Which machines they can use is a separate question. */
async function askMachines(person, officeId) {
    try {
        const { data: access } = await api.get(url(`members/${person.id}/machine`));
        const blocked = access.employees.some((row) => row.blocked);
        if (access.on_machine && !blocked && access.offices.filter((row) => row.takes_changes).length > 1) moved.value = { person, access, officeId };
    } catch {
        // They moved. The machines can be changed on the People page.
    }
}

const retry = (row) => change(`change-${row.id}`, async () => {
    await api.post(url(`attendance/changes/${row.id}/retry`));
    await load(true);
}, 'The office computer will try again.');

const canTakeOff = (row) => row.takes_changes && !row.blocked && !isOpen(row.change);
// Also while a removal is on its way: it is called off, or undone right after.
const canPutBack = (row) => row.takes_changes && (isOpen(row.change) ? row.change.type === 'block' : row.blocked);

async function changeMachine(row, action, done) {
    if (await change(`machine-${row.id}`, action, done)) {
        await Promise.all([load(true), loadEmployees()]);
        poll.retime();
    }
}

function takeOff(row) {
    const person = people.value.find((item) => item.id === row.user_id);
    confirm.require({
        header: `Remove ${row.name} from the machine?`,
        message: `They are blocked in BioTime, so they can no longer punch or open a door with it. A machine that is offline may still accept them until it is back. ${person ? `${person.name} stays in SmackChat. ` : ''}Their old punches are kept, and you can allow them again under Removed.`,
        acceptLabel: 'Remove from machine',
        rejectLabel: 'Cancel',
        acceptProps: { severity: 'danger' },
        rejectProps: { severity: 'secondary' },
        accept: () => changeMachine(row, () => api.delete(url(`attendance/employees/${row.id}/machine`)), 'The office computer will block them in BioTime, usually within a minute.'),
    });
}

const putBack = (row) => changeMachine(row, () => api.put(url(`attendance/employees/${row.id}/machine`)), isOpen(row.change)
    ? `${row.name} keeps their access.`
    : 'The office computer will bring them back. If the machine does not know their finger or face, register it again.');

const machineState = (item) => (item.online === null
    ? { label: 'Not known', tone: 'off' }
    : item.online ? { label: 'Online', tone: 'in' } : { label: 'Offline', tone: 'danger' });

async function match(row, userId) {
    if (await change(`match-${row.id}`, () => api.put(url(`attendance/employees/${row.id}`), { user_id: userId }))) {
        row.user_id = userId;
        await load(true);
    }
}

async function acceptSuggestions() {
    for (const row of [...suggestions.value]) {
        // One at a time, and stopping at the first problem.
        if (!(await change('suggestions', () => api.put(url(`attendance/employees/${row.id}`), { user_id: row.suggested_user_id })))) break;
    }
    await Promise.all([load(true), loadEmployees()]);
}

function importText(run) {
    if (run.done) {
        return run.biotime === run.smackchat
            ? `Finished. All ${run.biotime.toLocaleString()} punches are here.`
            : `Finished, but ${(run.biotime - run.smackchat).toLocaleString()} of ${run.biotime.toLocaleString()} punches are missing. Run it again in the connector.`;
    }

    return run.months ? `${run.months_done} of ${run.months} months, ${run.smackchat.toLocaleString()} punches so far.` : 'Starting.';
}
const connectorFacts = (connector) => [
    { label: 'Office computer', value: connector.computer || 'Not named' },
    { label: 'Last seen', value: timeAgo(connector.last_seen_at) },
    { label: 'Token', value: `Ends in ${connector.hint}` },
    { label: 'Old punches', value: connector.import ? importText(connector.import) : null },
];
</script>

<template>
    <SettingsWait v-if="failed || !data" :failed="failed" @retry="load()" />
    <div v-else class="parts">
        <UiNotice v-if="data.waiting_days" icon="pi pi-clock">Working out {{ data.waiting_days.toLocaleString() }} {{ data.waiting_days === 1 ? 'day' : 'days' }} of attendance. This runs in the background.</UiNotice>
        <UiNotice v-if="data.review_days" tone="warn">
            {{ data.review_days.toLocaleString() }} old {{ data.review_days === 1 ? 'day has' : 'days have' }} both SmackChat and machine records. Open them on the Attendance page to choose one.
            <template #end><Button label="Open Attendance" size="small" severity="secondary" @click="$router.push(`/w/${office.slug}/attendance`)" /></template>
        </UiNotice>

        <SettingsSection title="Offices" about="Each office has its own way to punch, and its own token for the attendance machine.">
            <template v-if="office.isOwner" #end><Button label="Add office" icon="pi pi-plus" size="small" severity="secondary" @click="naming = { id: null, name: '' }" /></template>
            <div class="table-wrap">
                <table class="plain-table stack">
                    <thead><tr><th scope="col">Office</th><th scope="col">How people punch</th><th v-if="office.isOwner" scope="col"><span class="sr-only">Change</span></th></tr></thead>
                    <tbody>
                        <tr v-for="row in offices" :key="row.id">
                            <th scope="row">{{ row.name }}<small>{{ row.people }} {{ row.people === 1 ? 'person' : 'people' }}</small></th>
                            <td class="punches">
                                <UiSegment :model-value="row.attendance_type" :options="types" size="sm" :disabled="!office.isOwner || busy === `type-${row.id}`" :aria-label="`How people punch in ${row.name}`" @update:model-value="setType(row, $event)" />
                                <small>{{ typeHelp[row.attendance_type] }}</small>
                            </td>
                            <td v-if="office.isOwner" class="does">
                                <Button icon="pi pi-pencil" text size="small" severity="secondary" :aria-label="`Rename ${row.name}`" @click="naming = { id: row.id, name: row.name }" />
                                <Button v-if="offices.length > 1" icon="pi pi-trash" text size="small" severity="secondary" :aria-label="`Delete ${row.name}`" @click="removeOffice(row)" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsSection>

        <SettingsSection v-for="row in offices" :key="row.id" :title="offices.length > 1 ? `Attendance machine, ${row.name}` : 'Attendance machine'">
            <template #about>
                <template v-if="!row.connector">Create a token, then paste it into the SmackChat Connector on the office computer.</template>
                <template v-else-if="row.connector.status === 'waiting'">Paste the token ending in {{ row.connector.hint }} into the SmackChat Connector on the office computer.</template>
                <template v-else-if="row.connector.changes_allowed">SmackChat can block, add and move people on this machine.</template>
                <template v-else>SmackChat only reads from BioTime here. To block leavers from SmackChat, turn on “Let SmackChat change BioTime” in the connector on the office computer.</template>
            </template>
            <template #end><UiState :tone="row.connector ? statuses[row.connector.status].tone : 'off'">{{ row.connector ? statuses[row.connector.status].label : 'No token yet' }}</UiState></template>
            <div class="connector">
                <UiNotice v-if="row.connector?.status === 'silent'" tone="danger">New punches are not showing. Check that the office computer is on and has internet. Punches are kept in BioTime and arrive when it is back.</UiNotice>
                <UiNotice v-else-if="row.connector?.error" tone="danger">{{ row.connector.error }}</UiNotice>
                <UiFacts v-if="row.connector && row.connector.status !== 'waiting'" :items="connectorFacts(row.connector)" />
                <div v-if="row.terminals.length" class="table-wrap">
                    <table class="plain-table">
                        <thead><tr><th scope="col">Machine</th><th scope="col">Last seen</th><th scope="col">State</th></tr></thead>
                        <tbody>
                            <tr v-for="item in row.terminals" :key="item.serial">
                                <th scope="row">{{ item.name }}</th>
                                <td>{{ item.last_activity_at ? timeAgo(item.last_activity_at) : '' }}</td>
                                <td><UiState v-if="item.last_activity_at" :tone="machineState(item).tone">{{ machineState(item).label }}</UiState></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="office.isOwner" class="tokens">
                    <Button :label="row.connector ? 'Replace token' : 'Create token'" size="small" severity="secondary" @click="askToken(row)" />
                    <Button v-if="row.connector && row.connector.status !== 'waiting'" label="Allow a new computer" size="small" severity="secondary" @click="newComputer(row)" />
                    <Button v-if="row.connector" label="Cancel token" size="small" severity="danger" text @click="cancelToken(row)" />
                </div>
            </div>
        </SettingsSection>

        <SettingsSection v-if="data.changes.length" title="Changes on the machine" about="What SmackChat asked for in BioTime in the last 30 days.">
            <div class="table-wrap long">
                <table class="plain-table">
                    <thead><tr><th scope="col">Employee</th><th scope="col">Change</th><th scope="col">When</th><th scope="col"><span class="sr-only">Try again</span></th></tr></thead>
                    <tbody>
                        <tr v-for="row in data.changes" :key="row.id">
                            <th scope="row">{{ row.name }}<small>ID {{ row.code }}</small></th>
                            <td><UiState :tone="TONES[changeLabel(row).severity]">{{ changeLabel(row).text }}</UiState><small v-if="changeText(row)">{{ changeText(row) }}</small></td>
                            <td>{{ timeAgo(row.finished_at || row.created_at) }}</td>
                            <td class="does"><Button v-if="row.status === 'failed'" label="Try again" size="small" severity="secondary" :loading="busy === `change-${row.id}`" @click="retry(row)" /></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsSection>

        <SettingsSection v-if="employees.length" title="Machine employees" about="Say who each BioTime employee is, and their days appear here. Remove anyone who should not use the machine.">
            <template #end><UiState :tone="data.unmatched ? 'warn' : 'in'">{{ data.unmatched ? `${data.unmatched} not matched` : 'All matched' }}</UiState></template>
            <div class="bar filters">
                <UiSearch v-model="search" placeholder="Search name or code" />
                <UiSegment v-model="shown" :options="filters" aria-label="Which employees to show" />
                <Button v-if="suggestions.length" class="accept" :label="`Accept ${suggestions.length} same-name ${suggestions.length === 1 ? 'match' : 'matches'}`" severity="secondary" :loading="busy === 'suggestions'" @click="acceptSuggestions" />
            </div>
            <div class="table-wrap long">
                <table class="plain-table stack employees">
                    <thead><tr><th scope="col">In BioTime</th><th scope="col" class="num">Punches</th><th scope="col">In SmackChat</th><th scope="col"><span class="sr-only">On the machine</span></th></tr></thead>
                    <tbody>
                        <tr v-for="row in shownEmployees" :key="row.id">
                            <th scope="row">
                                {{ row.name }}
                                <small>{{ row.code }}<template v-if="row.department">, {{ row.department }}</template></small>
                                <small v-if="isOpen(row.change)">{{ changeText(row.change) }}</small>
                                <small v-else-if="row.change" class="danger-text">{{ changeLabel(row.change).text }}. {{ changeText(row.change) }}</small>
                            </th>
                            <td class="num">{{ row.punches.toLocaleString() }}</td>
                            <td class="is">
                                <UiState v-if="row.blocked && !isOpen(row.change)">Blocked in BioTime</UiState>
                                <template v-else>
                                    <Select
                                        :model-value="row.user_id"
                                        :options="people"
                                        option-label="name"
                                        option-value="id"
                                        filter
                                        auto-filter-focus
                                        show-clear
                                        fluid
                                        placeholder="Not matched"
                                        :aria-label="`Person for ${row.name}`"
                                        :loading="busy === `match-${row.id}`"
                                        @update:model-value="match(row, $event ?? null)"
                                    />
                                </template>
                                <button v-if="!row.user_id && row.suggested_user_id" type="button" class="text-link" @click="match(row, row.suggested_user_id)">Match with {{ people.find((person) => person.id === row.suggested_user_id)?.name }}</button>
                            </td>
                            <td class="does">
                                <Button v-if="canTakeOff(row)" label="Remove" size="small" severity="secondary" :aria-label="`Remove ${row.name} from the machine`" :loading="busy === `machine-${row.id}`" @click="takeOff(row)" />
                                <Button v-else-if="canPutBack(row)" :label="isOpen(row.change) ? 'Undo' : 'Allow again'" size="small" severity="secondary" :aria-label="isOpen(row.change) ? `Keep ${row.name} on the machine` : `Allow ${row.name} on the machine again`" :loading="busy === `machine-${row.id}`" @click="putBack(row)" />
                            </td>
                        </tr>
                    </tbody>
                </table>
                <UiEmpty v-if="!shownEmployees.length" icon="pi pi-users">{{ search ? 'Nobody matches that search.' : nobody[shown] }}</UiEmpty>
            </div>
        </SettingsSection>

        <SettingsSection v-if="offices.length > 1" title="Who works where" about="A person's own office decides how they punch. They can still use a machine in another office.">
            <div class="table-wrap">
                <table class="plain-table stack">
                    <thead><tr><th scope="col">Name</th><th scope="col">Office</th></tr></thead>
                    <tbody>
                        <tr v-for="person in office.members" :key="person.id">
                            <th scope="row">{{ person.name }}</th>
                            <td class="is">
                                <Select
                                    :model-value="officeOf(person)"
                                    :options="offices"
                                    option-label="name"
                                    option-value="id"
                                    fluid
                                    :aria-label="`Office for ${person.name}`"
                                    :loading="busy === `place-${person.id}`"
                                    @update:model-value="place(person, $event)"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsSection>

        <MachineOffices :person="moved?.person" :access="moved?.access" :moved="moved?.officeId" @close="moved = null" @saved="load(true)" />

        <Dialog :visible="!!naming" modal :style="{ width: '26rem' }" class="smack-dialog" :header="naming?.id ? 'Rename the office' : 'Add an office'" @update:visible="naming = null">
            <form v-if="naming" class="form-stack" @submit.prevent="saveName">
                <div class="field"><label for="office-name">Name</label><InputText id="office-name" v-model="naming.name" maxlength="80" placeholder="Floor 2" autofocus fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" type="button" severity="secondary" @click="naming = null" />
                    <Button type="submit" :label="naming.id ? 'Save' : 'Add office'" :disabled="!naming.name.trim()" :loading="busy === 'name'" />
                </div>
            </form>
        </Dialog>

        <Dialog :visible="!!tokenOffice" modal :closable="!token" :close-on-escape="!token" :style="{ width: '34rem' }" class="smack-dialog" :header="token ? 'Copy this token now' : `Token for ${tokenOffice?.name}`" @update:visible="closeToken">
            <div v-if="!token" class="form-stack">
                <p>The SmackChat Connector uses this token to send punches for {{ tokenOffice?.name }} only. It never expires, and you can cancel it here at any time.</p>
                <UiNotice v-if="tokenOffice?.connector" tone="warn">The current token stops working at once.</UiNotice>
                <div v-if="tokenOffice?.had_connector" class="switch-row">
                    <div><strong id="token-server">BioTime is another one now</strong><small>It was installed again or replaced since the last token. Leave this off if it is the same BioTime.</small></div>
                    <ToggleSwitch v-model="newServer" aria-labelledby="token-server" />
                </div>
            </div>
            <div v-else class="form-stack">
                <p>It is shown only once. In the connector, open Offices and paste it.</p>
                <Textarea :model-value="token" readonly rows="5" aria-label="Office token" class="code token" fluid @focus="$event.target.select()" />
            </div>
            <template #footer>
                <template v-if="!token">
                    <Button label="Cancel" severity="secondary" @click="closeToken" />
                    <Button :label="tokenOffice?.connector ? 'Replace token' : 'Create token'" :loading="busy === 'token'" @click="createToken" />
                </template>
                <template v-else>
                    <Button :label="copied ? 'Copied' : 'Copy'" :icon="copied ? 'pi pi-check' : 'pi pi-copy'" severity="secondary" @click="copyToken" />
                    <Button label="Done" @click="closeToken" />
                </template>
            </template>
        </Dialog>
    </div>
</template>

<style scoped>
.punches { padding-block: 9px; }
.punches small { margin-top: 5px; }

.connector {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding-top: 12px;
}

.connector .facts { margin-block: -6px; }
.connector .table-wrap { border-top: 0; }

.tokens {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

/* A company can have hundreds on its machine: the list scrolls by itself, under its own head. */
.long {
    position: relative;
    max-height: 30rem;
    overflow: auto;
}

.long thead th {
    position: sticky;
    top: 0;
    z-index: 1;
}

.bar.filters { padding: 12px 0; }
.accept { margin-left: auto; }
.is { width: 240px; }
.employees .is { padding-block: 7px; }
.employees .text-link { margin-top: 5px; font-size: var(--type-sm); }
.token.p-textarea { word-break: break-all; }

@container settings (max-width: 520px) {
    .plain-table .num { display: none; }
}
</style>
