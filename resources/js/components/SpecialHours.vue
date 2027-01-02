<script setup>
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import { computed, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { shortDay } from '@/lib/employees';
import { BREAKS, expectedMinutes, nextRamadan } from '@/lib/schedule';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone, minutesLabel, wallClockLabel } from '@/time';

/** Office hours that are different between two dates, such as shorter ones in Ramadan. */
const props = defineProps({
    schedule: { type: Object, required: true },
    canEdit: { type: Boolean, default: false },
});
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

const open = ref(false);
const saving = ref(false);
const editing = ref(null);
const form = reactive({ name: '', starts_on: '', ends_on: '', work_start: '', work_end: '', break_allowance_minutes: 0 });
const base = computed(() => `/workspaces/${office.slug}/special-hours`);
const today = computed(() => isoDateInZone(props.schedule.timezone));
const ramadan = computed(() => nextRamadan(today.value));
const breaks = computed(() => (BREAKS.some((item) => item.value === form.break_allowance_minutes)
    ? BREAKS
    : [...BREAKS, { label: minutesLabel(form.break_allowance_minutes), value: form.break_allowance_minutes }]));
const expected = computed(() => expectedMinutes(form));
const reachesBack = computed(() => form.starts_on && form.starts_on < today.value);
const state = (row) => (row.ends_on < today.value
    ? { tone: 'off', says: 'Over' }
    : row.starts_on <= today.value ? { tone: 'in', says: 'Now' } : { tone: 'primary', says: 'Coming up' });

function edit(row = null) {
    editing.value = row;
    Object.assign(form, row
        ? { name: row.name, starts_on: row.starts_on, ends_on: row.ends_on, work_start: row.work_start, work_end: row.work_end, break_allowance_minutes: row.break_allowance_minutes }
        : { name: '', starts_on: '', ends_on: '', work_start: props.schedule.work_start, work_end: '', break_allowance_minutes: props.schedule.break_allowance_minutes });
    open.value = true;
}

const fillRamadan = () => Object.assign(form, { name: 'Ramadan', ...ramadan.value });

async function save() {
    saving.value = true;
    try {
        const body = { ...form, name: form.name.trim() };
        await (editing.value ? api.put(`${base.value}/${editing.value.id}`, body) : api.post(base.value, body));
        open.value = false;
        toast.add({ severity: 'success', summary: body.name, detail: 'Special hours saved.', life: 2600 });
        emit('changed');
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Special hours', detail: errorText(error), life: 4500 });
    } finally {
        saving.value = false;
    }
}

function remove(row) {
    confirm.require({
        header: `Remove ${row.name}?`,
        message: row.starts_on <= today.value
            ? 'Its days go back to the normal hours. Overtime and late arrivals of the days already worked change with them.'
            : 'Those days get the normal hours.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Remove', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(`${base.value}/${row.id}`);
                toast.add({ severity: 'success', summary: row.name, detail: 'Special hours removed.', life: 2600 });
                emit('changed');
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Special hours', detail: errorText(error), life: 4500 });
            }
        },
    });
}
</script>

<template>
    <UiPanel flush title="Special hours">
        <template v-if="canEdit" #actions><Button label="Add hours" size="small" severity="secondary" @click="edit()" /></template>

        <table v-if="schedule.special_hours.length" class="plain-table">
            <thead><tr><th scope="col">Name</th><th scope="col">Hours</th><th v-if="canEdit" scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                <tr v-for="row in schedule.special_hours" :key="row.id">
                    <td><span class="name">{{ row.name }}<UiState :tone="state(row).tone">{{ state(row).says }}</UiState></span><small>{{ shortDay(row.starts_on) }} to {{ shortDay(row.ends_on) }}</small></td>
                    <td>{{ wallClockLabel(row.work_start) }} to {{ wallClockLabel(row.work_end) }}<small>{{ minutesLabel(expectedMinutes(row)) }} a day</small></td>
                    <td v-if="canEdit" class="do">
                        <button type="button" class="icon-btn" :aria-label="`Change ${row.name}`" @click="edit(row)"><i class="pi pi-pencil" aria-hidden="true" /></button>
                        <button type="button" class="icon-btn" :aria-label="`Remove ${row.name}`" @click="remove(row)"><i class="pi pi-trash" aria-hidden="true" /></button>
                    </td>
                </tr>
            </tbody>
        </table>
        <UiEmpty v-else icon="pi pi-clock">Office hours between two dates, such as in Ramadan or over the summer. Late arrivals, overtime and pay follow them for everyone.</UiEmpty>

        <Dialog v-model:visible="open" modal :style="{ width: '30rem' }" class="smack-dialog" :header="editing ? `Change ${editing.name}` : 'Add special hours'">
            <form class="form-stack" @submit.prevent="save">
                <Button v-if="!editing && ramadan" type="button" :label="`Ramadan, ${shortDay(ramadan.starts_on)} to ${shortDay(ramadan.ends_on)}`" size="small" severity="secondary" class="suggestion" @click="fillRamadan" />
                <div class="field">
                    <label for="special-name">Name</label>
                    <InputText id="special-name" v-model="form.name" maxlength="80" placeholder="Ramadan" fluid />
                </div>
                <div class="form-grid two">
                    <div class="field"><label for="special-from">First day</label><DateField v-model="form.starts_on" input-id="special-from" required /></div>
                    <div class="field"><label for="special-to">Last day</label><DateField v-model="form.ends_on" input-id="special-to" required /></div>
                    <div class="field"><label for="special-start">Opens</label><DateField v-model="form.work_start" input-id="special-start" time required /></div>
                    <div class="field"><label for="special-end">Closes</label><DateField v-model="form.work_end" input-id="special-end" time required /></div>
                </div>
                <div class="field">
                    <label id="special-break">Break allowance</label>
                    <Select v-model="form.break_allowance_minutes" aria-labelledby="special-break" :options="breaks" option-label="label" option-value="value" fluid />
                </div>
                <p v-if="expected" class="fine">{{ minutesLabel(expected) }} expected a day, instead of {{ minutesLabel(schedule.standard_day_minutes) }}.</p>
                <p v-if="form.name === 'Ramadan'" class="fine">The dates are from the calendar. The moon can move them by a day, and you can change them here at any time.</p>
                <p v-if="reachesBack" class="fine">Days already worked follow these hours too, so their overtime and late arrivals can change.</p>
                <div class="dialog-actions">
                    <Button label="Cancel" severity="secondary" type="button" @click="open = false" />
                    <Button type="submit" label="Save hours" :loading="saving" :disabled="!form.name.trim() || !form.starts_on || !form.ends_on || !expected" />
                </div>
            </form>
        </Dialog>
    </UiPanel>
</template>

<style scoped>
.plain-table :is(th, td):first-child { padding-left: 16px; }
.plain-table :is(th, td):last-child { padding-right: 8px; }
td small { display: block; color: var(--muted); font-size: var(--type-sm); }

.name {
    display: flex;
    flex-wrap: wrap;
    gap: 0 12px;
    font-weight: 500;
}

.name .state { color: var(--muted); font-weight: 400; }
.do { text-align: right; white-space: nowrap; }
.suggestion { justify-self: start; max-width: 100%; }
</style>
