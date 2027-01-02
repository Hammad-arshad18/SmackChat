<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import { COUNTING, daysLabel } from '@/lib/leave';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

const data = ref(null);
const failed = ref('');
const busy = ref('');
const search = ref('');
const typeOpen = ref(false);
const type = reactive({ id: null, name: '', limited: true, quota: 20, counting: 'working', carries: false, carry: 5, first_year: null, active: true });
const quotaPerson = ref(null);
const quotas = ref([]);

const starters = [
    { name: 'Annual leave', quota: 20 },
    { name: 'Sick leave', quota: 10 },
    { name: 'Unpaid leave', quota: 0 },
];
const quotaModes = [
    { label: 'Same as everyone', value: 'inherit' },
    { label: 'Their own number', value: 'days' },
    { label: 'No limit', value: 'unlimited' },
];

const people = computed(() => office.members.map((member) => ({ id: member.id, name: member.name })));
const nameOf = (id) => people.value.find((person) => person.id === id)?.name || 'the owner';
const owner = computed(() => office.members.find((member) => member.role === 'owner'));
const unused = computed(() => starters.filter((row) => !data.value.types.some((item) => item.name.toLowerCase() === row.name.toLowerCase())));
const rows = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return office.members
        .filter((member) => !needle || member.name.toLowerCase().includes(needle))
        .map((member) => ({ ...member, leave: data.value.people.find((row) => row.user_id === member.id) }))
        .filter((member) => member.leave);
});
const years = computed(() => [...new Set([type.first_year, data.value.year - 1, data.value.year, data.value.year + 1])].filter(Boolean).sort().map((value) => ({ value, label: String(value) })));

// Tock or a colleague changed something. Not in the middle of a change made here.
const quiet = () => { if (!busy.value) load(); };
onMounted(() => {
    window.addEventListener('smack-leave', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-leave', quiet));

const url = (path) => `/workspaces/${office.slug}/${path}`;

async function load() {
    try {
        data.value = (await api.get(url('leave/settings'))).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}

async function change(key, action, done) {
    busy.value = key;
    try {
        data.value = (await action()).data;
        if (done) toast.add({ severity: 'success', summary: 'Leave', detail: done, life: 2600 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Leave', detail: errorText(error), life: 4500 });

        return false;
    } finally {
        busy.value = '';
    }
}

function openType(row = null, starter = null) {
    // Late in the year most leave was taken before SmackChat knew of it, so this year's rest is not real.
    const lateInYear = new Date().getMonth() >= 9;
    Object.assign(type, {
        id: row?.id ?? null,
        name: row?.name ?? starter?.name ?? '',
        limited: row ? row.quota_days !== null : true,
        quota: row?.quota_days ?? starter?.quota ?? 20,
        counting: row?.counting ?? 'working',
        carries: !!row?.carry_days,
        carry: row?.carry_days || 5,
        first_year: row?.first_year ?? data.value.year + (lateInYear ? 1 : 0),
        active: row?.active ?? true,
    });
    typeOpen.value = true;
}

async function saveType() {
    const body = {
        name: type.name.trim(),
        counting: type.counting,
        quota_days: type.limited ? type.quota ?? 0 : null,
        carry_days: type.limited && type.carries ? type.carry ?? 0 : 0,
        first_year: type.first_year,
        active: type.active,
    };
    const request = () => (type.id ? api.put(url(`leave/types/${type.id}`), body) : api.post(url('leave/types'), body));
    if (await change('type', request, type.id ? 'Leave type saved.' : 'Leave type added.')) typeOpen.value = false;
}

/** Once someone asked for it, a type is part of their history: then it can only be turned off. */
function removeType(row) {
    const path = url(`leave/types/${row.id}`);
    if (!row.requests) {
        confirm.require({
            header: `Delete ${row.name}?`,
            message: 'Nobody has asked for this leave yet. It is deleted with the days you set for it, and cannot be brought back.',
            rejectProps: { label: 'Keep it', severity: 'secondary' },
            acceptProps: { label: 'Delete', severity: 'danger' },
            accept: () => change(`delete-${row.id}`, () => api.delete(path), 'Leave type deleted.').then((done) => done || load()),
        });

        return;
    }

    confirm.require({
        header: `${row.name} cannot be deleted`,
        message: `There ${row.requests === 1 ? 'is 1 request' : `are ${row.requests} requests`} for it, and deleting it would take that leave out of people's history, attendance and pay. Turn it off instead: nobody can ask for it any more, and the history stays.`,
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Turn off' },
        accept: () => change(`delete-${row.id}`, () => api.put(path, { ...row, active: false }), 'People can no longer ask for it.'),
    });
}

function setApprover(member, id) {
    const path = member ? `members/${member.id}/leave-approver` : 'leave/approver';
    change(`approver-${member?.id ?? 'all'}`, () => api.put(url(path), { user_id: id ?? null }), 'Approver saved.');
}

function ownQuotas(member) {
    return member.leave.quotas
        .map((row) => `${data.value.types.find((item) => item.id === row.type_id)?.name}: ${row.quota_days === null ? 'no limit' : daysLabel(row.quota_days)}`)
        .join(', ');
}

function openQuotas(member) {
    quotas.value = data.value.types.filter((row) => row.active).map((row) => {
        const own = member.leave.quotas.find((item) => item.type_id === row.id);
        const mode = !own ? 'inherit' : own.quota_days === null ? 'unlimited' : 'days';
        const days = own?.quota_days ?? row.quota_days ?? 0;

        return { type: row, mode, days, before: `${mode}|${days}` };
    });
    quotaPerson.value = member;
}

async function saveQuotas() {
    const changed = quotas.value.filter((row) => `${row.mode}|${row.days}` !== row.before);
    for (const row of changed) {
        const body = row.mode === 'inherit' ? { inherit: true } : { quota_days: row.mode === 'unlimited' ? null : row.days ?? 0 };
        if (!await change('quota', () => api.put(url(`members/${quotaPerson.value.id}/leave-quotas/${row.type.id}`), body))) return;
        row.before = `${row.mode}|${row.days}`;
    }
    if (changed.length) toast.add({ severity: 'success', summary: 'Leave', detail: `${quotaPerson.value.name}'s quota is saved.`, life: 2600 });
    quotaPerson.value = null;
}
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load" />
    <div v-else class="parts">
        <SettingsSection title="Leave types" about="What people can ask for, and how many paid days they get each calendar year.">
            <template #end><Button label="Add type" icon="pi pi-plus" size="small" severity="secondary" @click="openType()" /></template>
            <div v-if="data.types.length" class="table-wrap">
                <table class="plain-table">
                    <thead><tr><th scope="col">Type</th><th scope="col">Paid days a year</th><th scope="col" class="wide-only">Counts</th><th scope="col" class="wide-only">Carries over</th><th scope="col"><span class="sr-only">Edit or delete</span></th></tr></thead>
                    <tbody>
                        <tr v-for="row in data.types" :key="row.id" class="opens" @click="openType(row)">
                            <th scope="row">{{ row.name }}<small v-if="!row.active">Off</small></th>
                            <td>{{ row.quota_days === null ? 'No limit' : row.quota_days === 0 ? 'Always unpaid' : daysLabel(row.quota_days) }}</td>
                            <td class="wide-only">{{ row.quota_days === 0 ? '' : row.counting === 'calendar' ? 'Every day' : 'Working days' }}</td>
                            <td class="wide-only">{{ row.carry_days ? `Up to ${daysLabel(row.carry_days)}` : '' }}</td>
                            <td class="does"><Button icon="pi pi-pencil" size="small" severity="secondary" text :aria-label="`Edit ${row.name}`" @click.stop="openType(row)" /><Button v-if="row.active || !row.requests" icon="pi pi-trash" size="small" severity="secondary" text :aria-label="`Delete ${row.name}`" :loading="busy === `delete-${row.id}`" @click.stop="removeType(row)" /></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="unused.length && data.types.length < 3" class="starters">
                <span class="muted">Start with</span>
                <Button v-for="row in unused" :key="row.name" :label="row.name" size="small" severity="secondary" @click="openType(null, row)" />
            </div>
        </SettingsSection>

        <SettingsSection title="Approval">
            <SettingRow label="Who approves leave" help="Requests go to this person unless someone has an approver of their own below. The owner can always decide." label-id="leave-default-approver" wide>
                <Select
                    :model-value="data.default_approver_id"
                    :options="people"
                    option-label="name"
                    option-value="id"
                    filter
                    show-clear
                    :placeholder="owner?.name || 'The owner'"
                    :disabled="!office.manages"
                    :loading="busy === 'approver-all'"
                    aria-labelledby="leave-default-approver"
                    @update:model-value="setApprover(null, $event)"
                />
            </SettingRow>
        </SettingsSection>

        <SettingsSection title="People" about="Give someone their own approver, or a different number of days.">
            <template v-if="office.members.length > 8" #end><UiSearch v-model="search" placeholder="Search people" /></template>
            <div class="table-wrap">
                <table class="plain-table stack people">
                    <thead><tr><th scope="col">Name</th><th scope="col">Approver</th><th scope="col"><span class="sr-only">Quota</span></th></tr></thead>
                    <tbody>
                        <tr v-for="member in rows" :key="member.id">
                            <th scope="row">{{ member.name }}<small v-if="member.leave.quotas.length">{{ ownQuotas(member) }}</small></th>
                            <td>
                                <Select
                                    :model-value="member.leave.approver_id"
                                    :options="people.filter((person) => person.id !== member.id)"
                                    option-label="name"
                                    option-value="id"
                                    filter
                                    show-clear
                                    fluid
                                    :placeholder="nameOf(member.leave.effective_approver_id)"
                                    :disabled="!office.manages"
                                    :loading="busy === `approver-${member.id}`"
                                    :aria-label="`Approver for ${member.name}`"
                                    @update:model-value="setApprover(member, $event)"
                                />
                            </td>
                            <td class="does"><Button v-if="data.types.length" label="Quota" size="small" severity="secondary" :aria-label="`Quota for ${member.name}`" @click="openQuotas(member)" /></td>
                        </tr>
                    </tbody>
                </table>
                <UiEmpty v-if="!rows.length" icon="pi pi-users">Nobody matches that search.</UiEmpty>
            </div>
        </SettingsSection>

        <Dialog v-model:visible="typeOpen" modal :style="{ width: '30rem' }" class="smack-dialog" :header="type.id ? `Edit ${type.name}` : 'Add a leave type'">
            <form class="form-stack" @submit.prevent="saveType">
                <div class="field"><label for="type-name">Name</label><InputText id="type-name" v-model="type.name" maxlength="60" placeholder="Annual leave" fluid /></div>
                <div class="switch-row">
                    <div><strong id="type-limited">Limit the days</strong><small>{{ type.limited ? 'Days past the limit are unpaid unless the approver pays for them.' : 'Every approved day is paid.' }}</small></div>
                    <ToggleSwitch v-model="type.limited" aria-labelledby="type-limited" />
                </div>
                <div v-if="type.limited" class="field">
                    <label for="type-quota">Paid days a year</label>
                    <InputNumber v-model="type.quota" input-id="type-quota" :min="0" :max="366" :step="0.5" :max-fraction-digits="1" show-buttons fluid />
                    <p class="fine">{{ type.id ? `Applies from ${data.year}. Earlier years keep what they had.` : 'Use 0 for leave that is always unpaid.' }}</p>
                </div>
                <div class="field">
                    <span id="type-counting" class="form-label">What counts as a day</span>
                    <UiSegment v-model="type.counting" :options="COUNTING" aria-labelledby="type-counting" />
                    <p class="fine">{{ type.counting === 'working' ? 'Weekends and holidays inside a request are free.' : 'Weekends and holidays inside a request use up days too.' }}</p>
                </div>
                <template v-if="type.limited && type.quota">
                    <div class="switch-row">
                        <div><strong id="type-carries">Carry unused days over</strong><small>They move to the next year on 1 January.</small></div>
                        <ToggleSwitch v-model="type.carries" aria-labelledby="type-carries" />
                    </div>
                    <div v-if="type.carries" class="form-grid two">
                        <div class="field"><label for="type-carry">At most</label><InputNumber v-model="type.carry" input-id="type-carry" :min="0" :max="366" :step="0.5" :max-fraction-digits="1" suffix=" days" fluid /></div>
                        <div class="field"><label for="type-first">Starting with unused days of</label><Select v-model="type.first_year" input-id="type-first" :options="years" option-label="label" option-value="value" fluid /></div>
                    </div>
                    <p v-if="type.carries" class="fine">Choose the first year whose leave is all recorded in SmackChat. Days left from before that do not carry over.</p>
                </template>
                <div v-if="type.id" class="switch-row">
                    <div><strong id="type-active">People can ask for it</strong><small>Turned off, it keeps its history.</small></div>
                    <ToggleSwitch v-model="type.active" aria-labelledby="type-active" />
                </div>
                <div class="dialog-actions">
                    <Button label="Cancel" severity="secondary" type="button" @click="typeOpen = false" />
                    <Button type="submit" :label="type.id ? 'Save' : 'Add type'" :disabled="!type.name.trim()" :loading="busy === 'type'" />
                </div>
            </form>
        </Dialog>

        <Dialog :visible="!!quotaPerson" modal :style="{ width: '32rem' }" class="smack-dialog" :header="`${quotaPerson?.name}'s quota`" @update:visible="quotaPerson = null">
            <form class="form-stack" @submit.prevent="saveQuotas">
                <p class="muted">Applies from {{ data?.year }} until you change it.</p>
                <div v-for="row in quotas" :key="row.type.id" class="field">
                    <label :for="`quota-mode-${row.type.id}`">{{ row.type.name }}</label>
                    <div class="form-grid" :class="{ two: row.mode === 'days' }">
                        <Select v-model="row.mode" :input-id="`quota-mode-${row.type.id}`" :options="quotaModes" option-label="label" option-value="value" fluid />
                        <InputNumber v-if="row.mode === 'days'" v-model="row.days" :min="0" :max="366" :step="0.5" :max-fraction-digits="1" suffix=" days" :aria-label="`${row.type.name} days for ${quotaPerson?.name}`" fluid />
                    </div>
                    <p class="fine">Everyone gets {{ row.type.quota_days === null ? 'no limit' : daysLabel(row.type.quota_days) }}.</p>
                </div>
                <div class="dialog-actions">
                    <Button label="Cancel" severity="secondary" type="button" @click="quotaPerson = null" />
                    <Button type="submit" label="Save" :loading="busy === 'quota'" />
                </div>
            </form>
        </Dialog>
    </div>
</template>

<style scoped>
.starters {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding-top: 12px;
}

.people td:nth-child(2) { width: 240px; }

@container settings (max-width: 520px) {
    .wide-only { display: none; }
}
</style>
