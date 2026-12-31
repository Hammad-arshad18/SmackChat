<script setup>
/**
 * One day of one person beside the month or the ledger: the hours as a line, each punch, what the machine
 * recorded, and for whoever may do it the correction of its times. The lists have the hours of a day, not
 * each punch, so those come when it is opened.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import DayLine from '@/components/attendance/DayLine.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { dayState, nextDate, officeClock, officeMoment, punchLabel } from '@/lib/attendance';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatFullDay, isoDateInZone, minutesLabel } from '@/time';

const props = defineProps({
    date: { type: String, required: true },
    // As a list has it, or null when nothing was recorded.
    row: { type: Object, default: null },
    person: { type: Object, default: null },
    name: { type: String, default: '' },
    // { type, half, pay } on a day without a row.
    leave: { type: Object, default: null },
    // What the date is (dayKind) and what it is for the office. Only where the month of it is loaded.
    kind: { type: String, default: '' },
    officeDay: { type: Object, default: null },
    loading: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'changed']);
const office = useOfficeStore();
const toast = useToast();

const zone = computed(() => office.workspace.timezone);
const full = ref(null);
const touches = ref([]);
const day = computed(() => (props.row ? { ...props.row, ...(full.value?.id === props.row.id ? full.value : {}) } : null));
const off = computed(() => day.value?.leave || props.leave);
const state = computed(() => (day.value ? dayState(day.value) : null));
const running = computed(() => ['open', 'on_break'].includes(day.value?.status));
const canCorrect = computed(() => office.can('attendance.correct'));
const fixable = computed(() => day.value.status === 'completed' && !day.value.provisional);
const fix = reactive({ open: false, in: '', out: '', next: false, busy: false });
const url = computed(() => `/workspaces/${office.slug}/attendance/days/${props.row?.id}`);

async function loadPunches() {
    const id = props.row?.id;
    if (!id) return;
    try {
        const { data } = await api.get(url.value);
        if (props.row?.id === id && !fix.busy) full.value = data.day;
    } catch {
        // The panel is complete without it.
    }
}

/** Everything the machine recorded that day, also the touches that did not change the hours. */
async function loadTouches() {
    const { id, source, needs_review: review } = day.value || {};
    if (!id || (source === 'app' && !review)) {
        touches.value = [];
        return;
    }
    try {
        const { data } = await api.get(`${url.value}/touches`);
        if (props.row?.id === id) touches.value = data.touches;
    } catch {
        // The panel is complete without them.
    }
}

function load() {
    loadPunches();
    loadTouches();
}
watch(() => props.row?.id, load, { immediate: true });
onMounted(() => window.addEventListener('smack-attendance', load));
onBeforeUnmount(() => window.removeEventListener('smack-attendance', load));

function startFix() {
    const row = day.value;
    Object.assign(fix, {
        open: true,
        busy: false,
        in: officeClock(row.check_in_at, zone.value),
        out: officeClock(row.check_out_at, zone.value),
        next: !!row.check_out_at && isoDateInZone(zone.value, new Date(row.check_out_at)) > row.work_date,
    });
}

async function saveDay(request, done) {
    fix.busy = true;
    try {
        const { data } = await request();
        full.value = { ...full.value, ...data.day };
        fix.open = false;
        loadTouches();
        toast.add({ severity: 'success', summary: 'Attendance', detail: done, life: 2600 });
        emit('changed');
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Attendance', detail: errorText(error), life: 4500 });
    } finally {
        fix.busy = false;
    }
}

function saveFix() {
    const date = day.value.work_date;
    saveDay(() => api.put(url.value, {
        check_in_at: officeMoment(date, fix.in, zone.value),
        check_out_at: officeMoment(fix.next ? nextDate(date) : date, fix.out, zone.value),
    }), 'The day is corrected.');
}

function review(use) {
    saveDay(() => api.post(`${url.value}/review`, { use }), use === 'machine' ? 'The machine\'s record is used.' : 'SmackChat\'s record is kept.');
}

const facts = computed(() => {
    const row = day.value;

    return [
        { label: 'In', value: row.check_in_at ? formatClock(row.check_in_at) : 'Not checked in' },
        { label: 'Out', value: row.check_out_at ? formatClock(row.check_out_at) : row.missing_checkout ? 'No check-out' : 'Still open' },
        { label: 'Breaks', value: row.break_label },
        { label: 'Overtime', value: row.overtime_label || '0m' },
        row.short_minutes && { label: 'Less than a full day', value: minutesLabel(row.short_minutes) },
        off.value && { label: 'Leave', value: `${off.value.type}${off.value.half ? `, ${off.value.half}` : ''} (${off.value.pay})` },
        { label: 'Holiday', value: row.holiday_name },
        row.non_working_day && { label: 'Day', value: 'Off day' },
        row.outside_hours && { label: 'Office hours', value: 'Outside hours' },
        { label: 'Recorded by', value: { machine: 'The attendance machine', both: 'SmackChat and the machine' }[row.source] },
        // Only a check-in with a position has been held against the place of the office.
        row.location_verified && { label: 'Place', value: 'Checked in at the office location' },
        row.corrected && { label: 'Times', value: 'Checked by a manager' },
    ];
});
</script>

<template>
    <UiPeek :title="formatFullDay(date)" @close="emit('close')">
        <div class="peek-part first head">
            <span class="who"><PersonAvatar :person="person" :name="name" /><strong>{{ name }}</strong></span>
            <UiState v-if="state" :tone="state.tone">{{ state.label }}</UiState>
        </div>

        <template v-if="day">
            <section class="worked">
                <small>{{ running ? 'Worked so far' : 'Worked' }}</small>
                <strong>{{ day.counted_label || day.work_label }}</strong>
                <DayLine v-if="day.check_in_at" :row="day" :start="office.workspace.work_start" :end="office.workspace.work_end" :zone="zone" scale />
            </section>

            <div v-if="canCorrect && day.needs_review" class="ask">
                <UiNotice tone="warn">
                    The attendance machine also has punches for this day. These hours are SmackChat's. Which record is right?
                    <template #end>
                        <Button label="Keep SmackChat's" size="small" severity="secondary" :disabled="fix.busy" @click="review('app')" />
                        <Button label="Use the machine's" size="small" severity="secondary" :disabled="fix.busy" @click="review('machine')" />
                    </template>
                </UiNotice>
            </div>

            <section class="peek-part"><UiFacts :items="facts" /></section>

            <section v-if="day.events?.length" class="peek-part">
                <h3>Punches</h3>
                <ol>
                    <li v-for="event in day.events" :key="`${event.type}-${event.happened_at}`"><span>{{ punchLabel(event.type) }}</span><time>{{ formatClock(event.happened_at) }}</time></li>
                </ol>
            </section>
            <section v-if="touches.length" class="peek-part">
                <h3>At the attendance machine</h3>
                <ol>
                    <li v-for="(touch, index) in touches" :key="index" :class="{ muted: !touch.counted }"><span>{{ touch.counted ? punchLabel(touch.counted) : 'No change to the hours' }}</span><time>{{ formatClock(touch.at) }}</time></li>
                </ol>
            </section>

            <template v-if="canCorrect && !day.needs_review">
                <form v-if="fix.open" class="peek-part form-stack" @submit.prevent="saveFix">
                    <h3>Correct times</h3>
                    <div class="form-grid two">
                        <div class="field"><label for="fix-in">Check in</label><DateField v-model="fix.in" input-id="fix-in" time required /></div>
                        <div class="field"><label for="fix-out">Check out</label><DateField v-model="fix.out" input-id="fix-out" time required /></div>
                    </div>
                    <label class="next"><ToggleSwitch v-model="fix.next" /> Left after midnight</label>
                    <p class="fine">Office time ({{ zone }}). Later machine punches will not change this day.</p>
                    <div class="peek-actions">
                        <Button label="Cancel" severity="secondary" @click="fix.open = false" />
                        <Button type="submit" label="Save times" :loading="fix.busy" />
                    </div>
                </form>
                <div v-else-if="fixable" class="peek-part peek-actions"><Button label="Correct times" severity="secondary" @click="startFix" /></div>
            </template>
        </template>

        <template v-else-if="!loading">
            <section v-if="off" class="peek-part"><UiFacts :items="[{ label: 'Leave', value: off.type }, { label: 'How much', value: off.half ? `The ${off.half}` : 'The whole day' }, { label: 'Pay', value: off.pay }]" /></section>
            <section v-else-if="officeDay && !officeDay.working" class="peek-part"><UiFacts :items="[{ label: officeDay.holiday ? 'Holiday' : 'Day', value: officeDay.holiday || 'Day off' }]" /></section>
            <UiEmpty v-else icon="pi pi-clock">{{ kind === 'absent' ? 'A working day without hours or leave.' : 'No hours on this day.' }}</UiEmpty>
        </template>
    </UiPeek>
</template>

<style scoped>
.head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.head strong { font-weight: 500; }

.worked { padding: 0 20px 14px; }
.worked small { display: block; color: var(--muted); font-size: var(--type-base); }

.worked strong {
    display: block;
    margin-bottom: 10px;
    color: var(--ink);
    font-size: var(--type-3xl);
    letter-spacing: -0.02em;
    line-height: 1.25;
}

.ask { padding: 0 20px 14px; }

ol {
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 6px 0;
}

form h3 { font-size: var(--type-base); }

.next {
    display: flex;
    align-items: center;
    gap: 10px;
}
</style>
