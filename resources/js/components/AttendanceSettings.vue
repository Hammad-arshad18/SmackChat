<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import MachineOffices from '@/components/MachineOffices.vue';
import { changeLabel, changeText, isOpen } from '@/lib/machine';
import { createPoll } from '@/lib/poll';
import { useOfficeStore } from '@/stores/office';
import { timeAgo } from '@/time';

const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

const data = ref(null);
const employees = ref([]);
const failed = ref('');
const busy = ref('');
const newOffice = ref('');
const renaming = ref(null);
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
    waiting: { label: 'Waiting for the connector', severity: 'secondary' },
    working: { label: 'Syncing', severity: 'success' },
    paused: { label: 'Paused', severity: 'warn' },
    problem: { label: 'Needs attention', severity: 'warn' },
    silent: { label: 'Not connected', severity: 'danger' },
};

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
        rejectProps: { severity: 'secondary', text: true },
        accept: apply,
    });
}

async function addOffice() {
    if (await change('add', () => api.post(url('offices'), { name: newOffice.value.trim() }), 'Office added.')) newOffice.value = '';
}

async function rename() {
    const { id, name } = renaming.value;
    if (await change(`rename-${id}`, () => api.patch(url(`offices/${id}`), { name: name.trim() }))) renaming.value = null;
}

function removeOffice(row) {
    confirm.require({
        header: `Delete ${row.name}?`,
        message: 'Its connector token stops working.',
        acceptLabel: 'Delete',
        rejectLabel: 'Cancel',
        acceptProps: { severity: 'danger' },
        rejectProps: { severity: 'secondary', text: true },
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
        rejectProps: { severity: 'secondary', text: true },
        accept: () => change(`cancel-${row.id}`, () => api.delete(url(`offices/${row.id}/token`)), 'Token cancelled.'),
    });
}

function newComputer(row) {
    confirm.require({
        header: 'Allow a new computer?',
        message: `The next computer to use ${row.name}'s token is locked to it. ${row.connector.computer || 'The current one'} stops working.`,
        acceptLabel: 'Allow',
        rejectLabel: 'Cancel',
        rejectProps: { severity: 'secondary', text: true },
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
        rejectProps: { severity: 'secondary', text: true },
        accept: () => changeMachine(row, () => api.delete(url(`attendance/employees/${row.id}/machine`)), 'The office computer will block them in BioTime, usually within a minute.'),
    });
}

const putBack = (row) => changeMachine(row, () => api.put(url(`attendance/employees/${row.id}/machine`)), isOpen(row.change)
    ? `${row.name} keeps their access.`
    : 'The office computer will bring them back. If the machine does not know their finger or face, register it again.');

const machineState = (item) => (item.online === null
    ? { label: 'Not known', severity: 'secondary' }
    : item.online ? { label: 'Online', severity: 'success' } : { label: 'Offline', severity: 'danger' });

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
</script>

<template>
    <section v-if="failed" class="panel settings-card">
        <p>{{ failed }}</p>
        <Button label="Try again" size="small" severity="secondary" outlined @click="load()" />
    </section>
    <section v-else-if="!data" class="panel settings-card" aria-busy="true"><Skeleton height="8rem" /></section>
    <template v-else>
        <section v-for="row in offices" :key="row.id" class="panel settings-card office-card">
            <header class="settings-card-head">
                <form v-if="renaming?.id === row.id" class="office-rename" @submit.prevent="rename">
                    <InputText v-model="renaming.name" maxlength="80" aria-label="Office name" autofocus />
                    <Button type="submit" label="Save" size="small" :disabled="!renaming.name.trim()" :loading="busy === `rename-${row.id}`" />
                    <Button label="Cancel" size="small" severity="secondary" text @click="renaming = null" />
                </form>
                <div v-else>
                    <h2>{{ row.name }}</h2>
                    <p>{{ row.people }} {{ row.people === 1 ? 'person' : 'people' }}</p>
                </div>
                <div v-if="office.isOwner && renaming?.id !== row.id" class="settings-actions">
                    <Button icon="pi pi-pencil" text rounded size="small" severity="secondary" :aria-label="`Rename ${row.name}`" @click="renaming = { id: row.id, name: row.name }" />
                    <Button v-if="offices.length > 1" icon="pi pi-trash" text rounded size="small" severity="secondary" :aria-label="`Delete ${row.name}`" @click="removeOffice(row)" />
                </div>
            </header>

            <div class="setting">
                <div class="setting-copy">
                    <strong :id="`type-${row.id}`">How people punch</strong>
                    <small>{{ typeHelp[row.attendance_type] }}</small>
                </div>
                <div class="setting-control">
                    <SelectButton
                        :model-value="row.attendance_type"
                        :options="types"
                        option-label="label"
                        option-value="value"
                        :allow-empty="false"
                        :disabled="!office.isOwner || busy === `type-${row.id}`"
                        :aria-labelledby="`type-${row.id}`"
                        @update:model-value="setType(row, $event)"
                    />
                </div>
            </div>

            <div class="setting stacked">
                <div class="office-connector">
                    <div class="setting-copy">
                        <strong>Attendance machine</strong>
                        <small v-if="!row.connector">Create a token, then paste it into the SmackChat Connector on the office computer.</small>
                        <small v-else-if="row.connector.status === 'waiting'">Paste the token ending in {{ row.connector.hint }} into the SmackChat Connector on the office computer.</small>
                        <small v-else>
                            {{ row.connector.computer || 'Office computer' }} · seen {{ timeAgo(row.connector.last_seen_at) }} · token ending in {{ row.connector.hint }}
                        </small>
                    </div>
                    <Tag v-if="row.connector" :value="statuses[row.connector.status].label" :severity="statuses[row.connector.status].severity" />
                </div>
                <p v-if="row.connector?.status === 'silent'" class="office-problem">
                    New punches are not showing. Check that the office computer is on and has internet. Punches are kept in BioTime and arrive when it is back.
                </p>
                <p v-else-if="row.connector?.error" class="office-problem">{{ row.connector.error }}</p>
                <ul v-if="row.terminals.length" class="machine-list">
                    <li v-for="item in row.terminals" :key="item.serial">
                        <span>{{ item.name }}<small v-if="item.last_activity_at"> · seen {{ timeAgo(item.last_activity_at) }}</small></span>
                        <Tag v-if="item.last_activity_at" :value="machineState(item).label" :severity="machineState(item).severity" />
                    </li>
                </ul>
                <p v-if="row.connector && row.connector.status !== 'waiting'" class="fine">
                    {{ row.connector.changes_allowed
                        ? 'SmackChat can block, add and move people on this machine.'
                        : 'SmackChat only reads from BioTime here. To block leavers from SmackChat, turn on "Let SmackChat change BioTime" in the connector on the office computer.' }}
                </p>
                <p v-if="row.connector?.import" class="fine">Old punches: {{ importText(row.connector.import) }}</p>
                <div v-if="office.isOwner" class="settings-actions">
                    <Button :label="row.connector ? 'Replace token' : 'Create token'" icon="pi pi-key" size="small" :severity="row.connector ? 'secondary' : undefined" :outlined="!!row.connector" @click="askToken(row)" />
                    <Button v-if="row.connector && row.connector.status !== 'waiting'" label="Allow a new computer" size="small" severity="secondary" text @click="newComputer(row)" />
                    <Button v-if="row.connector" label="Cancel token" size="small" severity="danger" text @click="cancelToken(row)" />
                </div>
            </div>
        </section>

        <form v-if="office.isOwner" class="panel settings-card" @submit.prevent="addOffice">
            <div class="setting">
                <div class="setting-copy">
                    <label for="new-office">Add an office</label>
                    <small>Each office has its own token and its own way to punch.</small>
                </div>
                <div class="setting-control wide">
                    <InputText id="new-office" v-model="newOffice" maxlength="80" placeholder="Floor 2" fluid />
                    <Button type="submit" label="Add" :disabled="!newOffice.trim()" :loading="busy === 'add'" />
                </div>
            </div>
        </form>

        <section v-if="data.waiting_days || data.review_days" class="panel settings-card">
            <div v-if="data.waiting_days" class="settings-note"><i class="pi pi-clock" /><span>Working out {{ data.waiting_days.toLocaleString() }} {{ data.waiting_days === 1 ? 'day' : 'days' }} of attendance. This runs in the background.</span></div>
            <div v-if="data.review_days" class="settings-note"><i class="pi pi-exclamation-circle" /><span>{{ data.review_days.toLocaleString() }} old {{ data.review_days === 1 ? 'day has' : 'days have' }} both SmackChat and machine records. Open them on the Attendance page to choose one.</span></div>
        </section>

        <section v-if="data.changes.length" class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Changes on the machine</h2>
                    <p>What SmackChat asked for in BioTime in the last 30 days.</p>
                </div>
            </header>
            <ul class="employee-list">
                <li v-for="row in data.changes" :key="row.id">
                    <div class="setting-copy">
                        <strong>{{ row.name }}</strong>
                        <small>ID {{ row.code }} · {{ timeAgo(row.finished_at || row.created_at) }}<template v-if="changeText(row)"> · {{ changeText(row) }}</template></small>
                    </div>
                    <div class="machine-change">
                        <Tag :value="changeLabel(row).text" :severity="changeLabel(row).severity" />
                        <Button v-if="row.status === 'failed'" label="Try again" size="small" text :loading="busy === `change-${row.id}`" @click="retry(row)" />
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="employees.length" class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Machine employees</h2>
                    <p>Say who each BioTime employee is, and their days appear here. Remove anyone who should not use the machine.</p>
                </div>
                <Tag :value="data.unmatched ? `${data.unmatched} not matched` : 'All matched'" :severity="data.unmatched ? 'warn' : 'success'" />
            </header>
            <div class="employee-tools">
                <InputText v-model="search" placeholder="Search name or code" aria-label="Search employees" />
                <SelectButton v-model="shown" :options="filters" option-label="label" option-value="value" :allow-empty="false" size="small" aria-label="Which employees to show" />
                <Button v-if="suggestions.length" :label="`Accept ${suggestions.length} same-name ${suggestions.length === 1 ? 'match' : 'matches'}`" icon="pi pi-check" size="small" severity="secondary" outlined :loading="busy === 'suggestions'" @click="acceptSuggestions" />
            </div>
            <ul class="employee-list">
                <li v-for="row in shownEmployees" :key="row.id">
                    <div class="setting-copy">
                        <strong>{{ row.name }}</strong>
                        <small>Code {{ row.code }}<template v-if="row.department"> · {{ row.department }}</template> · {{ row.punches.toLocaleString() }} {{ row.punches === 1 ? 'punch' : 'punches' }}</small>
                        <small v-if="isOpen(row.change)">{{ changeText(row.change) }}</small>
                        <small v-else-if="row.change" class="office-problem">{{ changeLabel(row.change).text }}. {{ changeText(row.change) }}</small>
                    </div>
                    <div class="employee-match">
                        <Tag v-if="row.blocked && !isOpen(row.change)" value="Blocked in BioTime" severity="secondary" />
                        <Select
                            v-else
                            :model-value="row.user_id"
                            :options="people"
                            option-label="name"
                            option-value="id"
                            filter
                            auto-filter-focus
                            show-clear
                            placeholder="Not matched"
                            :aria-label="`Person for ${row.name}`"
                            :loading="busy === `match-${row.id}`"
                            @update:model-value="match(row, $event ?? null)"
                        />
                        <Button v-if="!row.user_id && row.suggested_user_id" :label="`${people.find((person) => person.id === row.suggested_user_id)?.name}?`" size="small" text @click="match(row, row.suggested_user_id)" />
                    </div>
                    <div class="employee-machine">
                        <Tag v-if="isOpen(row.change)" :value="changeLabel(row.change).text" :severity="changeLabel(row.change).severity" />
                        <Button v-if="canTakeOff(row)" label="Remove" size="small" severity="danger" text :aria-label="`Remove ${row.name} from the machine`" :loading="busy === `machine-${row.id}`" @click="takeOff(row)" />
                        <Button v-else-if="canPutBack(row)" :label="isOpen(row.change) ? 'Undo' : 'Allow again'" size="small" severity="secondary" text :aria-label="isOpen(row.change) ? `Keep ${row.name} on the machine` : `Allow ${row.name} on the machine again`" :loading="busy === `machine-${row.id}`" @click="putBack(row)" />
                    </div>
                </li>
            </ul>
            <p v-if="!shownEmployees.length" class="fine">{{ search ? 'Nobody matches that search.' : nobody[shown] }}</p>
        </section>

        <section v-if="offices.length > 1" class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Who works where</h2>
                    <p>A person's own office decides how they punch. They can still use a machine in another office.</p>
                </div>
            </header>
            <ul class="employee-list">
                <li v-for="person in office.members" :key="person.id">
                    <div class="setting-copy"><strong>{{ person.name }}</strong></div>
                    <Select
                        :model-value="officeOf(person)"
                        :options="offices"
                        option-label="name"
                        option-value="id"
                        :aria-label="`Office for ${person.name}`"
                        :loading="busy === `place-${person.id}`"
                        @update:model-value="place(person, $event)"
                    />
                </li>
            </ul>
        </section>
    </template>

    <MachineOffices :person="moved?.person" :access="moved?.access" :moved="moved?.officeId" @close="moved = null" @saved="load(true)" />

    <Dialog :visible="!!tokenOffice" modal :closable="!token" :close-on-escape="!token" :style="{ width: '34rem' }" class="smack-dialog" :header="token ? 'Copy this token now' : `Token for ${tokenOffice?.name}`" @update:visible="closeToken">
        <div v-if="!token" class="token-dialog">
            <p>The SmackChat Connector uses this token to send punches for {{ tokenOffice?.name }} only. It never expires, and you can cancel it here at any time.</p>
            <p v-if="tokenOffice?.connector"><strong>The current token stops working at once.</strong></p>
            <label v-if="tokenOffice?.had_connector" class="employee-toggle token-server">
                <ToggleSwitch v-model="newServer" />
                <span>BioTime was installed again or replaced since the last token. Leave this off if it is the same BioTime.</span>
            </label>
        </div>
        <div v-else class="token-dialog">
            <p>It is shown only once. In the connector, open Offices and paste it.</p>
            <Textarea :model-value="token" readonly rows="5" aria-label="Office token" class="token-text" @focus="$event.target.select()" />
        </div>
        <template #footer>
            <template v-if="!token">
                <Button label="Cancel" text severity="secondary" @click="closeToken" />
                <Button :label="tokenOffice?.connector ? 'Replace token' : 'Create token'" :loading="busy === 'token'" @click="createToken" />
            </template>
            <template v-else>
                <Button :label="copied ? 'Copied' : 'Copy'" :icon="copied ? 'pi pi-check' : 'pi pi-copy'" severity="secondary" outlined @click="copyToken" />
                <Button label="Done" @click="closeToken" />
            </template>
        </template>
    </Dialog>
</template>
