<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import FloorLine from '@/components/attendance/FloorLine.vue';
import WeekTable from '@/components/attendance/WeekTable.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiSaveBar from '@/components/ui/UiSaveBar.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import SpecialHours from '@/components/SpecialHours.vue';
import { readLocation } from '@/lib/place';
import { BREAKS, expectedMinutes } from '@/lib/schedule';
import { formatDay, formatFullDay, isoDate, isoDateInZone, minutesLabel, wallClockLabel } from '@/time';

const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const confirm = useConfirm();

const zones = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['UTC', 'Asia/Dubai', 'Europe/London', 'America/New_York'];

const schedule = ref(null);
const loading = ref(true);
const busy = ref(false);
const savingWorkspace = ref(false);
const holidayOpen = ref(false);
const startTime = ref('09:00');
const endTime = ref('17:00');
const breakAllowance = ref(0);
const form = reactive({ timezone: 'UTC', work_days: [1, 2, 3, 4, 5] });
const timesheetIds = ref([]);
const holiday = reactive({ name: '', observed_on: '', repeats_yearly: false });
const workspaceForm = reactive({ name: '', timezone: 'UTC' });
const locationForm = reactive({
    location_restricted: false,
    location_mode: 'either',
    location_guards_login: false,
    location_latitude: null,
    location_longitude: null,
    location_radius_m: 250,
    location_allowed_ips_text: '',
});
const locating = ref(false);
const viewerIp = ref('');
const viewerNetwork = ref('');
const placeModes = [
    { label: 'Office Wi‑Fi or location', value: 'either' },
    { label: 'Office Wi‑Fi only', value: 'network' },
    { label: 'Location only', value: 'location' },
    { label: 'Office Wi‑Fi and location', value: 'both' },
];

const today = computed(() => schedule.value?.today);
const expected = computed(() => expectedMinutes({ work_start: startTime.value, work_end: endTime.value, break_allowance_minutes: breakAllowance.value }));
const nextHoliday = computed(() => {
    if (!schedule.value?.holidays?.length) return null;
    const todayDate = new Date();
    todayDate.setHours(0, 0, 0, 0);

    return schedule.value.holidays
        .map((item) => {
            const date = new Date(`${item.observed_on}T12:00:00`);
            if (item.repeats_yearly && date < todayDate) {
                date.setFullYear(todayDate.getFullYear());
                if (date < todayDate) {
                    date.setFullYear(todayDate.getFullYear() + 1);
                }
            }

            return { ...item, date };
        })
        .filter((item) => item.date >= todayDate)
        .sort((a, b) => a.date - b.date)[0] || null;
});
/** Everyone who was in today, whoever is still here first. */
const floor = computed(() => office.floorRows
    .filter((row) => row.check_in_at)
    .map((row) => ({ id: row.user_id, person: office.members.find((person) => person.id === row.user_id), row }))
    // The viewer's own row has no name once a punch has renewed it.
    .map((entry) => ({ ...entry, name: entry.row.user_name || entry.person?.name || 'Teammate' }))
    .sort((a, b) => Number(a.row.status === 'completed') - Number(b.row.status === 'completed') || new Date(a.row.check_in_at) - new Date(b.row.check_in_at)));
const live = computed(() => office.activeFloor.length);
/** The day of the week at the office, 1 for Monday, whatever the clock of this device says. */
const weekday = computed(() => new Date(`${isoDateInZone(schedule.value?.timezone || office.workspace.timezone)}T12:00:00`).getDay() || 7);

/** What the one Save sends, as it was loaded: the button comes when something is different. */
const saved = ref('');
const typed = () => JSON.stringify([form, startTime.value, endTime.value, breakAllowance.value, [...timesheetIds.value].sort(), locationForm]);
const dirty = computed(() => Boolean(saved.value) && typed() !== saved.value);
const canEdit = computed(() => office.can('schedule.manage'));
const canEditReaders = computed(() => office.can('timesheets.manage'));
const canEditWorkspace = computed(() => office.can('workspace.manage'));
const canEditPlace = computed(() => office.isOwner);
const usesLocation = computed(() => locationForm.location_mode !== 'network');
const usesNetwork = computed(() => locationForm.location_mode !== 'location');
const hasPin = computed(() => locationForm.location_latitude !== null && locationForm.location_longitude !== null);
const pinUrl = computed(() => `https://www.google.com/maps?q=${locationForm.location_latitude},${locationForm.location_longitude}`);

onMounted(load);

async function load() {
    loading.value = true;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/schedule`);
        applySchedule(data.schedule);
        workspaceForm.name = office.workspace.name;
        workspaceForm.timezone = office.workspace.timezone;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Schedule', detail: errorText(error), life: 3500 });
    } finally {
        loading.value = false;
    }
}

function applySchedule(next) {
    schedule.value = next;
    form.timezone = next.timezone;
    form.work_days = [...next.work_days];
    startTime.value = next.work_start;
    endTime.value = next.work_end;
    breakAllowance.value = next.break_allowance_minutes ?? 0;
    timesheetIds.value = next.timesheet?.members.map((person) => person.id) || [];
    locationForm.location_restricted = !!next.location_restricted;
    locationForm.location_guards_login = !!next.location_guards_login;
    // `both` is also what an office has before anyone chose. Until that rule
    // could work (a pin and an IP), offer the easier one.
    const unchosen = !next.location_restricted
        && next.location_mode === 'both'
        && (next.location_latitude === null || !next.location_allowed_ips?.length);
    locationForm.location_mode = unchosen ? 'either' : next.location_mode;
    locationForm.location_latitude = next.location_latitude ?? null;
    locationForm.location_longitude = next.location_longitude ?? null;
    locationForm.location_radius_m = next.location_radius_m ?? 250;
    locationForm.location_allowed_ips_text = (next.location_allowed_ips || []).join('\n');
    viewerIp.value = next.viewer_ip || '';
    viewerNetwork.value = next.viewer_network || '';
    saved.value = typed();
}

function allowedIpsList() {
    return locationForm.location_allowed_ips_text
        .split(/[\n,]+/)
        .map((entry) => entry.trim())
        .filter(Boolean);
}

async function save() {
    busy.value = true;
    // Kept now: the schedule's answer puts the saved readers back into the picker.
    const readers = [...timesheetIds.value];
    try {
        if (canEdit.value) await saveHours();
        const slug = schedule.value?.timesheet?.slug;
        if (canEditReaders.value && slug) {
            await api.put(`/workspaces/${office.slug}/channels/${slug}/members`, { member_ids: readers });
            await refreshSchedule();
        }

        await office.load(office.slug);
        toast.add(canEdit.value
            ? { severity: 'success', summary: 'Schedule saved', detail: 'The floor clock follows these hours.', life: 2600 }
            : { severity: 'success', summary: 'Timesheet readers saved', life: 2600 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Schedule', detail: errorText(error), life: 3800 });
    } finally {
        busy.value = false;
    }
}

async function saveHours() {
    const { data } = await api.put(`/workspaces/${office.slug}/schedule`, {
        timezone: form.timezone,
        work_start: startTime.value,
        work_end: endTime.value,
        break_allowance_minutes: breakAllowance.value,
        work_days: form.work_days,
        ...(canEditPlace.value ? {
            location_restricted: locationForm.location_restricted,
            location_mode: locationForm.location_mode,
            location_guards_login: locationForm.location_guards_login,
            location_latitude: locationForm.location_latitude,
            location_longitude: locationForm.location_longitude,
            location_radius_m: locationForm.location_radius_m,
            location_allowed_ips: allowedIpsList(),
        } : {}),
    });
    applySchedule(data.schedule);
}

async function saveWorkspace() {
    savingWorkspace.value = true;
    try {
        await api.patch(`/workspaces/${office.slug}`, workspaceForm);
        await Promise.all([auth.fetchMe(), office.load(office.slug)]);
        toast.add({ severity: 'success', summary: 'Workspace updated', life: 2400 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Workspace', detail: errorText(error), life: 3500 });
    } finally {
        savingWorkspace.value = false;
    }
}

async function addHoliday() {
    try {
        await api.post(`/workspaces/${office.slug}/holidays`, {
            name: holiday.name,
            observed_on: holiday.observed_on,
            repeats_yearly: holiday.repeats_yearly,
        });
        holiday.name = '';
        holiday.observed_on = '';
        holiday.repeats_yearly = false;
        holidayOpen.value = false;
        await refreshSchedule();
        toast.add({ severity: 'success', summary: 'Holiday added', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Holiday', detail: errorText(error), life: 3200 });
    }
}

async function refreshSchedule() {
    const { data } = await api.get(`/workspaces/${office.slug}/schedule`);
    applySchedule(data.schedule);
}

/** Today's hours show all over the app. What is typed here and not saved yet stays. */
async function specialHoursChanged() {
    const [calendar, workspace] = await Promise.all([api.get(`/workspaces/${office.slug}/schedule`), api.get(`/workspaces/${office.slug}`), office.refreshFloor(), office.refreshToday()]);
    schedule.value = calendar.data.schedule;
    office.workspace = { ...office.workspace, ...workspace.data.workspace };
}

function removeHoliday(item) {
    confirm.require({
        message: `Remove ${item.name} from the holiday calendar?`,
        header: 'Remove holiday',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Remove', severity: 'danger' },
        accept: async () => {
            await api.delete(`/workspaces/${office.slug}/holidays/${item.id}`);
            await Promise.all([refreshSchedule(), office.refreshFloor()]);
            toast.add({ severity: 'success', summary: 'Holiday removed', life: 2000 });
        },
    });
}

/** The day of a holiday; its year only when it is that year alone. */
const holidayDay = (item) => new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'long', ...(item.repeats_yearly ? {} : { year: 'numeric' }) }).format(new Date(`${item.observed_on}T12:00:00`));

async function useMyLocation() {
    locating.value = true;
    try {
        const coords = await readLocation();
        locationForm.location_latitude = Number(coords.latitude.toFixed(7));
        locationForm.location_longitude = Number(coords.longitude.toFixed(7));
        if (coords.accuracy > locationForm.location_radius_m) {
            toast.add({
                severity: 'warn',
                summary: 'Check the pin',
                detail: `This device only knows its position to within ${Math.round(coords.accuracy)} m. Open the map link and correct the numbers if the pin is off.`,
                life: 6000,
            });
            return;
        }
        toast.add({ severity: 'success', summary: 'Location captured', detail: 'Save the schedule to apply this checkpoint.', life: 2800 });
    } catch (error) {
        toast.add({ severity: 'warn', summary: 'Location', detail: error?.message || errorText(error), life: 3500 });
    } finally {
        locating.value = false;
    }
}

function useViewerIp() {
    if (!viewerNetwork.value) {
        toast.add({
            severity: 'warn',
            summary: 'Network',
            detail: 'Could not read this device’s public IP. Open Schedule from the office Wi‑Fi and try again.',
            life: 3500,
        });
        return;
    }

    const existing = allowedIpsList();
    if (!existing.includes(viewerNetwork.value)) {
        existing.push(viewerNetwork.value);
        locationForm.location_allowed_ips_text = existing.join('\n');
    }

    toast.add({
        severity: 'success',
        summary: 'Office IP added',
        detail: `${viewerNetwork.value} will be allowed after you save.`,
        life: 2800,
    });
}
</script>

<template>
    <div class="page">
        <div v-if="loading" class="wait"><Skeleton height="86px" border-radius="8px" /><Skeleton height="26rem" border-radius="8px" /></div>

        <template v-else-if="schedule">
            <UiStats>
                <UiStat label="Today" :value="today?.office_open ? 'Open' : 'Closed'" :note="today?.holiday || (today?.office_open ? `${wallClockLabel(today.work_start)} to ${wallClockLabel(today.work_end)}${today.hours_name ? ` (${today.hours_name})` : ''}` : formatFullDay())" />
                <UiStat label="Working day" :value="minutesLabel(expected)" :note="breakAllowance ? `After ${minutesLabel(breakAllowance)} of break` : 'Without a break'" />
                <UiStat label="Working week" :value="`${form.work_days.length} ${form.work_days.length === 1 ? 'day' : 'days'}`" :note="minutesLabel(expected * form.work_days.length)" />
                <UiStat label="Next holiday" :value="nextHoliday ? formatDay(isoDate(nextHoliday.date)) : 'None'" :note="nextHoliday?.name" />
            </UiStats>

            <div class="columns">
                <div>
                    <UiPanel flush title="Office hours">
                        <template v-if="!canEdit" #actions><span class="fine">Only people who look after the schedule can change this.</span></template>
                        <div v-if="canEdit" class="form-grid hours">
                            <div class="field"><label for="hours-start">Opens</label><DateField v-model="startTime" input-id="hours-start" time required /></div>
                            <div class="field"><label for="hours-end">Closes</label><DateField v-model="endTime" input-id="hours-end" time required /></div>
                            <div class="field"><label id="hours-break">Break allowance</label><Select v-model="breakAllowance" aria-labelledby="hours-break" :options="BREAKS" option-label="label" option-value="value" fluid /></div>
                            <div class="field"><label id="hours-zone">Timezone</label><Select v-model="form.timezone" aria-labelledby="hours-zone" :options="zones" filter fluid /></div>
                        </div>
                        <div v-else class="facts-only"><UiFacts :items="[{ label: 'Break allowance', value: breakAllowance ? minutesLabel(breakAllowance) : 'No break' }, { label: 'Timezone', value: form.timezone }]" /></div>
                        <WeekTable v-model="form.work_days" :start="startTime" :end="endTime" :expected="expected" :disabled="!canEdit" :today="weekday" :holiday="today?.holiday || ''" />
                        <p class="fine foot">The allowance only sets the expected day used for overtime: 9:00 to 18:00 with 1 hour of break expects {{ minutesLabel(8 * 60) }}. Punched breaks still come off worked time. When an attendance machine did not record a break, the allowance is not taken off that day, so lunch does not count as overtime. Shifts outside these hours are flagged but can still be filed.</p>
                    </UiPanel>

                    <UiPanel title="Where people check in">
                        <p class="fine">For checking in and out, and for breaks.<template v-if="!canEditPlace"> Only the workspace owner can change this.</template></p>
                        <div class="setting first">
                            <div class="setting-copy">
                                <strong>Only allow punches from the office</strong>
                                <small>Applies to everyone who checks in with the app, including the owner. People in an office that uses only the attendance machine are not asked.</small>
                            </div>
                            <ToggleSwitch v-model="locationForm.location_restricted" :disabled="!canEditPlace" aria-label="Only allow punches from the office" />
                        </div>
                        <template v-if="locationForm.location_restricted">
                            <div class="setting">
                                <div class="setting-copy"><strong id="place-mode">What counts as being at the office</strong><small>Asking for both is the hardest to fake.</small></div>
                                <div class="setting-control wide"><Select v-model="locationForm.location_mode" aria-labelledby="place-mode" :options="placeModes" option-label="label" option-value="value" :disabled="!canEditPlace" fluid /></div>
                            </div>
                            <div class="setting">
                                <div class="setting-copy">
                                    <strong>Also require it to sign in</strong>
                                    <small>People can only sign in to SmackChat from the office. The owner and people in a machine-only office can always sign in, and anyone already signed in stays signed in.</small>
                                </div>
                                <ToggleSwitch v-model="locationForm.location_guards_login" :disabled="!canEditPlace" aria-label="Also require it to sign in" />
                            </div>

                            <div v-if="usesLocation" class="setting stacked">
                                <div class="setting-copy"><strong>Location of the office</strong><small>People have to be inside this circle.</small></div>
                                <div class="form-grid pin">
                                    <div class="field"><label for="place-latitude">Latitude</label><InputNumber v-model="locationForm.location_latitude" input-id="place-latitude" :min-fraction-digits="4" :max-fraction-digits="7" :min="-90" :max="90" :disabled="!canEditPlace" fluid /></div>
                                    <div class="field"><label for="place-longitude">Longitude</label><InputNumber v-model="locationForm.location_longitude" input-id="place-longitude" :min-fraction-digits="4" :max-fraction-digits="7" :min="-180" :max="180" :disabled="!canEditPlace" fluid /></div>
                                    <div class="field"><label for="place-radius">Allowed radius (meters)</label><InputNumber v-model="locationForm.location_radius_m" input-id="place-radius" :min="25" :max="100000" suffix=" m" :disabled="!canEditPlace" fluid /></div>
                                </div>
                                <div class="do">
                                    <Button v-if="canEditPlace" type="button" label="Use my current location" icon="pi pi-map-marker" severity="secondary" size="small" :loading="locating" @click="useMyLocation" />
                                    <a v-if="hasPin" :href="pinUrl" class="text-link" target="_blank" rel="noopener noreferrer">Check the pin on a map <i class="pi pi-external-link" aria-hidden="true" /></a>
                                </div>
                            </div>

                            <div v-if="usesNetwork" class="setting stacked">
                                <div class="setting-copy"><label for="place-ips">Approved office Wi‑Fi (public IPs)</label><small>A browser cannot see the name of a Wi‑Fi network, so SmackChat recognises yours by its public IP address.</small></div>
                                <Textarea id="place-ips" v-model="locationForm.location_allowed_ips_text" rows="4" auto-resize :disabled="!canEditPlace" placeholder="One public IP or CIDR per line" fluid />
                                <div v-if="canEditPlace" class="do"><Button type="button" label="Add the Wi‑Fi I am on now" icon="pi pi-wifi" severity="secondary" size="small" :disabled="!viewerNetwork" @click="useViewerIp" /></div>
                                <div class="fine help">
                                    <ol>
                                        <li>Connect this device to the office Wi‑Fi, not mobile data or home Wi‑Fi.</li>
                                        <li>Open this page there and choose Add the Wi‑Fi I am on now.</li>
                                        <li>Save the schedule.</li>
                                    </ol>
                                    <p>If your internet provider changes the office IP, add the new one here. A fixed IP avoids that. For a whole range, paste a CIDR such as <span class="code">203.0.113.0/24</span>.</p>
                                    <p v-if="viewerIp">This device is currently seen as <span class="code">{{ viewerIp }}</span><template v-if="viewerIp === '127.0.0.1' || viewerIp === '::1'">. That is local testing only. On the live site this will be your real office public IP</template>.</p>
                                    <p v-else>Could not read this device’s IP yet. Refresh the page while on office Wi‑Fi.</p>
                                </div>
                            </div>
                        </template>
                    </UiPanel>

                    <UiPanel flush :title="live ? `${live} on the clock` : 'Nobody on the clock'">
                        <template #actions><RouterLink :to="`/w/${office.slug}/attendance`" class="text-link">Attendance</RouterLink></template>
                        <FloorLine v-if="floor.length" :people="floor" :start="today?.work_start || office.workspace.work_start" :end="today?.work_end || office.workspace.work_end" :zone="schedule.timezone" />
                        <UiEmpty v-else icon="pi pi-clock">Whoever checks in today shows here.</UiEmpty>
                    </UiPanel>
                </div>

                <div>
                    <UiPanel flush title="Holidays">
                        <template v-if="canEdit" #actions><Button label="Add holiday" size="small" severity="secondary" @click="holidayOpen = true" /></template>
                        <table v-if="schedule.holidays?.length" class="plain-table holidays">
                            <thead><tr><th scope="col">Name</th><th scope="col">Date</th><th scope="col">Repeats</th><th v-if="canEdit" scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                            <tbody>
                                <tr v-for="item in schedule.holidays" :key="item.id">
                                    <td>{{ item.name }}</td>
                                    <td>{{ holidayDay(item) }}</td>
                                    <td>{{ item.repeats_yearly ? 'Every year' : 'Once' }}</td>
                                    <td v-if="canEdit" class="remove"><button type="button" class="icon-btn" :aria-label="`Remove ${item.name}`" @click="removeHoliday(item)"><i class="pi pi-trash" aria-hidden="true" /></button></td>
                                </tr>
                            </tbody>
                        </table>
                        <UiEmpty v-else icon="pi pi-calendar">Nobody is expected on a holiday. Add the public ones of your country, and they repeat by themselves.</UiEmpty>
                    </UiPanel>

                    <SpecialHours :schedule="schedule" :can-edit="canEdit" @changed="specialHoursChanged" />

                    <UiPanel title="Timesheet readers">
                        <div class="field">
                            <MultiSelect v-if="canEditReaders" v-model="timesheetIds" :options="office.members" option-label="name" option-value="id" display="chip" filter placeholder="Add people" aria-label="Timesheet readers" fluid>
                                <template #option="{ option }"><div class="select-person"><PersonAvatar :person="option" /><span>{{ option.name }}</span></div></template>
                            </MultiSelect>
                            <p v-else>{{ office.members.filter((person) => timesheetIds.includes(person.id)).map((person) => person.name).join(', ') || 'Only the owner' }}</p>
                            <p class="fine">They see the hours of every checkout, in a private channel. The owner always sees them.</p>
                        </div>
                    </UiPanel>

                    <UiPanel title="Workspace">
                        <div class="form-stack">
                            <template v-if="canEditWorkspace">
                                <div class="field"><label for="workspace-name">Workspace name</label><InputText id="workspace-name" v-model="workspaceForm.name" fluid /></div>
                                <div class="field"><label id="workspace-zone">Workspace timezone</label><Select v-model="workspaceForm.timezone" aria-labelledby="workspace-zone" :options="zones" filter fluid /></div>
                            </template>
                            <p v-else>{{ office.workspace.name }}, {{ office.workspace.timezone }}</p>
                            <p class="fine">{{ office.workspace.seats }} people, {{ office.workspace.plan === 'archive' ? 'messages are kept forever' : `messages are kept ${office.workspace.retention_days} days` }}.</p>
                            <div v-if="canEditWorkspace"><Button label="Save workspace" severity="secondary" :loading="savingWorkspace" @click="saveWorkspace" /></div>
                        </div>
                    </UiPanel>
                </div>
            </div>
        </template>
        <UiEmpty v-else kind="state" icon="pi pi-calendar" title="The schedule did not load"><template #action><Button label="Try again" icon="pi pi-refresh" severity="secondary" @click="load" /></template></UiEmpty>

        <UiSaveBar :shown="dirty" :label="canEdit ? 'Save schedule' : 'Save readers'" :busy="busy" @save="save" @discard="applySchedule(schedule)" />

        <Dialog v-model:visible="holidayOpen" modal :style="{ width: '28rem' }" class="smack-dialog" header="Add a holiday">
            <form class="form-stack" @submit.prevent="addHoliday">
                <div class="field"><label for="holiday-name">Name</label><InputText id="holiday-name" v-model="holiday.name" fluid /></div>
                <div class="field"><label for="holiday-date">Date</label><DateField v-model="holiday.observed_on" input-id="holiday-date" /><small>Shifts on this date are flagged.</small></div>
                <div class="switch-row">
                    <div><strong>Repeats every year</strong><small>For public holidays on a fixed date.</small></div>
                    <ToggleSwitch v-model="holiday.repeats_yearly" aria-label="Repeats every year" />
                </div>
                <div class="dialog-actions">
                    <Button label="Cancel" severity="secondary" type="button" @click="holidayOpen = false" />
                    <Button type="submit" label="Add holiday" :disabled="!holiday.name || !holiday.observed_on" />
                </div>
            </form>
        </Dialog>
    </div>
</template>

<style scoped>
.wait { display: grid; gap: 20px; }

.columns {
    display: grid;
    grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
    align-items: start;
    gap: 20px;
}

.columns > div {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
}

.hours {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    padding: 14px 16px 18px;
}

.facts-only { padding: 6px 16px; }
:is(.hours, .facts-only) + .plain-table { border-top: 1px solid var(--line); }
.foot { padding: 12px 16px 14px; }

.holidays :is(th, td):first-child { padding-left: 16px; }
.holidays :is(th, td):last-child { padding-right: 8px; }
.remove { width: 44px; }

.setting.first { border-top: 0; }
.setting:last-child { padding-bottom: 0; }
.pin { grid-template-columns: repeat(3, minmax(0, 1fr)); }

.do {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 16px;
}

.help {
    display: grid;
    gap: 8px;
}

.help ol {
    margin: 0;
    padding-left: 18px;
}

@media (max-width: 1080px) {
    .columns { grid-template-columns: minmax(0, 1fr); }
}

@media (max-width: 700px) {
    .hours,
    .pin { grid-template-columns: repeat(2, minmax(0, 1fr)); }

    .setting:has(.setting-control) {
        flex-direction: column;
        align-items: stretch;
    }
}
</style>
