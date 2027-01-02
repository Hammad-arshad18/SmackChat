<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import api, { errorText } from '@/api';
import MachineOffices from '@/components/MachineOffices.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiState from '@/components/ui/UiState.vue';
import { changeLabel, changeText, isOpen } from '@/lib/machine';
import { createPoll } from '@/lib/poll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** One person on the attendance machine: where they are on it, adding them, and what is still on its way. */
const props = defineProps({ person: { type: Object, required: true } });
const office = useOfficeStore();
const toast = useToast();

const access = ref(null);
const busy = ref('');
const adding = ref(false);
const editing = ref(false);
const form = ref({ office_id: null, code: '', department_id: null });
const url = `/workspaces/${office.slug}/members/${props.person.id}/machine`;

// Only while something is on its way: the office computer looks every half minute.
const poll = createPoll(load, ({ hidden }) => (hidden || !isOpen(access.value?.change) ? null : 15000));

async function load() {
    const { data } = await api.get(url);
    access.value = data;
}

onMounted(async () => {
    try {
        await load();
        poll.start();
    } catch {
        // The rest of the card is still useful.
    }
});
onBeforeUnmount(() => poll.stop());

function show(data) {
    access.value = data;
    // It rests once a change is done, so it has to be told of the next one.
    poll.retime();
}

const ready = computed(() => (access.value?.offices || []).filter((row) => row.takes_changes));
const change = computed(() => access.value?.change);
const blocked = computed(() => access.value?.employees.some((row) => row.blocked));
const failed = computed(() => change.value?.status === 'failed');
const place = computed(() => ready.value.find((row) => row.id === form.value.office_id));
const sameName = computed(() => sameNamed.value[0]);
const sameNamed = ref([]);

const summary = computed(() => {
    if (isOpen(change.value) || failed.value) return changeText(change.value);
    if (!access.value.on_machine) return 'Not on the machine.';
    if (blocked.value) return 'Blocked in BioTime. Settings, Attendance can allow them again.';
    const names = access.value.offices.filter((row) => access.value.employees.some((item) => item.office_ids?.includes(row.id))).map((row) => row.name);

    return `BioTime ID ${access.value.employees.map((row) => row.code).join(', ')}${names.length ? `, ${names.join(', ')}` : ''}`;
});

async function openAdd() {
    const own = ready.value.find((row) => row.id === props.person.office_id) || ready.value[0];
    pick(own.id);
    adding.value = true;
    sameNamed.value = [];
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/attendance/employees`);
        const key = (name) => name.trim().replace(/\s+/g, ' ').toLowerCase();
        sameNamed.value = data.employees.filter((row) => !row.user_id && key(row.name) === key(props.person.name));
    } catch {
        // Only a hint.
    }
}

function pick(id) {
    const row = ready.value.find((item) => item.id === id);
    form.value = { office_id: id, code: row.next_code, department_id: row.departments.length === 1 ? row.departments[0].id : null };
}

async function run(key, action, done) {
    busy.value = key;
    try {
        await action();
        if (done) toast.add({ severity: 'success', summary: props.person.name, detail: done, life: 4200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Attendance machine', detail: errorText(error), life: 4500 });
    } finally {
        busy.value = '';
    }
}

const add = () => run('add', async () => {
    const { data } = await api.post(url, { ...form.value, code: form.value.code.trim() });
    adding.value = false;
    show(data);
}, 'The office computer will add them. Then register their finger or face at the machine.');

const matchThem = () => run('match', async () => {
    await api.put(`/workspaces/${office.slug}/attendance/employees/${sameName.value.id}`, { user_id: props.person.id });
    adding.value = false;
    await load();
}, 'Matched to the employee BioTime already has.');

const retry = () => run('retry', async () => {
    await api.post(`/workspaces/${office.slug}/attendance/changes/${change.value.id}/retry`);
    await load();
    poll.retime();
});
</script>

<template>
    <div v-if="access && (access.on_machine || access.offices.length)" class="setting machine">
        <div class="setting-copy">
            <strong>Attendance machine</strong>
            <UiState v-if="change && (isOpen(change) || failed)" :tone="failed ? 'danger' : 'warn'">{{ changeLabel(change).text }}</UiState>
            <small aria-live="polite">{{ summary }}</small>
        </div>
        <div class="setting-control">
            <Button v-if="failed" label="Try again" size="small" severity="secondary" :loading="busy === 'retry'" @click="retry" />
            <Button v-if="!access.on_machine && ready.length && !isOpen(change)" label="Add to machine" size="small" severity="secondary" @click="openAdd" />
            <Button v-else-if="access.on_machine && ready.length > 1 && !blocked && !isOpen(change)" label="Offices" size="small" severity="secondary" @click="editing = true" />
        </div>

        <MachineOffices :person="person" :access="editing ? access : null" @close="editing = false" @saved="show" />

        <Dialog v-model:visible="adding" modal :style="{ width: '30rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title"><div><strong>Add {{ person.name }} to the machine</strong><small>They become an employee in BioTime. Afterwards, register their finger or face at the machine.</small></div></div>
            </template>
            <form id="machine-add" class="form-stack" @submit.prevent="add">
                <UiNotice v-if="sameName" tone="warn">BioTime already has {{ sameName.name }}, ID {{ sameName.code }}. If that is them, match them instead of adding a second one.
                    <template #end><Button label="Match them" type="button" size="small" severity="secondary" :loading="busy === 'match'" @click="matchThem" /></template>
                </UiNotice>
                <div v-if="ready.length > 1" class="field">
                    <label for="machine-office">Office</label>
                    <Select :model-value="form.office_id" input-id="machine-office" :options="ready" option-label="name" option-value="id" fluid @update:model-value="pick" />
                </div>
                <div class="field">
                    <label for="machine-code">BioTime ID</label>
                    <InputText id="machine-code" v-model="form.code" inputmode="numeric" maxlength="20" autocomplete="off" aria-describedby="machine-code-help" fluid />
                    <small id="machine-code-help">The next free number. It cannot easily be changed later, because punches are kept under it.</small>
                </div>
                <div class="field">
                    <label for="machine-department">Department in BioTime</label>
                    <Select v-model="form.department_id" input-id="machine-department" :options="place?.departments || []" option-label="name" option-value="id" filter placeholder="Choose" fluid />
                </div>
            </form>
            <template #footer>
                <Button label="Cancel" severity="secondary" type="button" @click="adding = false" />
                <Button type="submit" form="machine-add" label="Add to machine" :loading="busy === 'add'" :disabled="!/^\d{1,20}$/.test(form.code.trim()) || !form.department_id" />
            </template>
        </Dialog>
    </div>
</template>

<style scoped>
.machine {
    margin-top: 8px;
    padding: 12px 0 0;
    border-color: var(--line);
}
</style>
