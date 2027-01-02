<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import DayLine from '@/components/attendance/DayLine.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPick from '@/components/ui/UiPick.vue';
import UiState from '@/components/ui/UiState.vue';
import { dayState } from '@/lib/attendance';
import { periodDates, periodOf, PERIODS, yearAfter } from '@/lib/periods';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay, isoDateInZone, minutesLabel } from '@/time';

/** Attendance days, a page at a time, or added up for each person. The filters live in the address. */
const props = defineProps({
    /** Everyone who can be chosen, former teammates too. */
    people: { type: Array, default: () => [] },
    /** False until the former teammates are in `people` as well. */
    peopleReady: { type: Boolean, default: false },
    /** Without it someone sees only their own days, and there is no one to choose. */
    seesEveryone: { type: Boolean, default: false },
    /** The day that is open beside it. */
    chosen: { type: Number, default: null },
});
const emit = defineEmits(['inspect']);
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const toast = useToast();

const statuses = [
    { label: 'Any', value: null },
    { label: 'Open', value: 'open' },
    { label: 'On break', value: 'on_break' },
    { label: 'Complete', value: 'completed' },
    { label: 'No check-out', value: 'missing_checkout' },
    { label: 'Needs review', value: 'needs_review' },
];
const views = [{ label: 'Daily', value: 'days' }, { label: 'Per person', value: 'people' }];

const today = () => isoDateInZone(office.workspace?.timezone);
const isDay = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value || '');
const start = periodDates('month', today());
const filter = reactive({
    from: isDay(route.query.from) ? route.query.from : start.from,
    to: isDay(route.query.to) ? route.query.to : start.to,
    /** Refs, as they stand in the address. */
    people: props.seesEveryone ? String(route.query.people || '').split(',').filter(Boolean) : [],
    status: statuses.some((option) => option.value === route.query.status) ? route.query.status : null,
    view: props.seesEveryone && route.query.view === 'people' ? 'people' : 'days',
});
const period = ref(periodOf(filter, today()));
const page = reactive({ number: 1, size: 25, sort: 'date', order: -1 });
const rows = ref([]);
const total = ref(0);
const summary = ref([]);
const loading = ref(false);
const failed = ref(false);
const filtered = computed(() => Boolean(filter.people.length || filter.status || period.value !== 'month'));
/** Someone in the address who is not among the people: without them the answer would be about everyone. */
const unknown = computed(() => filter.people.some((ref) => !props.people.some((person) => person.ref === ref)));
const problem = computed(() => {
    if (!filter.from || !filter.to) return 'Choose both dates.';
    if (filter.from > filter.to) return 'The first date is after the last.';
    if (yearAfter(filter.from) <= filter.to) return 'Choose a period of one year or less.';

    return unknown.value && props.peopleReady ? 'Someone in this filter could not be found. Choose people again.' : '';
});
const ready = () => !problem.value && !unknown.value;

/** What the server is asked for, by the table and by the export. */
function params() {
    const chosen = props.people.filter((person) => filter.people.includes(person.ref)).map((person) => person.id);

    return {
        from: filter.from,
        to: filter.to,
        ...(chosen.length ? { people: chosen } : {}),
        ...(filter.status ? { status: filter.status } : {}),
    };
}

let asked = 0;

function empty() {
    rows.value = [];
    summary.value = [];
    total.value = 0;
}

async function load({ quiet = false } = {}) {
    if (!ready()) {
        // Nothing stands under filters it does not belong to.
        asked += 1;
        empty();
        loading.value = !problem.value;
        return;
    }

    const mine = ++asked;
    // News from the office does not turn a load someone waits for into a silent one.
    const silent = quiet && !loading.value;
    loading.value = !silent;

    try {
        const daily = filter.view === 'days';
        const { data } = await api.get(`/workspaces/${office.slug}/attendance/${daily ? 'ledger' : 'summary'}`, {
            params: daily
                ? { ...params(), page: page.number, per_page: page.size, sort: page.sort, direction: page.order === 1 ? 'asc' : 'desc' }
                : params(),
        });
        // Another filter was chosen while this one was on its way.
        if (mine !== asked) return;
        failed.value = false;
        if (daily) {
            rows.value = data.rows;
            total.value = data.total;
            page.number = data.page;
        } else {
            summary.value = data.people;
        }
    } catch (error) {
        if (mine !== asked) return;
        if (silent) return;
        failed.value = true;
        empty();
        toast.add({ severity: 'error', summary: 'Ledger', detail: errorText(error), life: 3500 });
    } finally {
        if (mine === asked) loading.value = false;
    }
}

function choosePeriod(value) {
    period.value = value;
    if (value !== 'custom') Object.assign(filter, periodDates(value, today()));
}

function clearFilters() {
    choosePeriod('month');
    Object.assign(filter, { people: [], status: null });
}

function onPage(event) {
    page.number = event.page + 1;
    page.size = event.rows;
    load();
}

function onSort(event) {
    page.sort = event.sortField || 'date';
    page.order = event.sortField ? event.sortOrder : -1;
    page.number = 1;
    load();
}

/** From one line for a person to their days. */
function openPerson(person) {
    const known = props.people.find((entry) => entry.id === person.user_id);
    if (known) Object.assign(filter, { view: 'days', people: [known.ref] });
}

const memberOf = (id) => office.members.find((person) => person.id === id);

watch(filter, () => {
    page.number = 1;
    router.replace({
        query: {
            ...route.query,
            from: filter.from || undefined,
            to: filter.to || undefined,
            people: filter.people.join(',') || undefined,
            status: filter.status || undefined,
            view: filter.view === 'people' ? 'people' : undefined,
        },
    });
    load();
});
// Former teammates come a moment later, and the address may name one.
watch([() => props.peopleReady, unknown], () => {
    if (filter.people.length) load();
});
watch(() => props.seesEveryone, (allowed) => {
    if (!allowed) Object.assign(filter, { view: 'days', people: [] });
});

onMounted(load);
defineExpose({ reload: () => load({ quiet: true }), params, ready });
</script>

<template>
    <div class="ledger">
        <UiBar class="filters">
            <UiSegment v-if="seesEveryone" v-model="filter.view" :options="views" aria-label="How the ledger is shown" />
            <MultiSelect
                v-if="seesEveryone"
                v-model="filter.people"
                :options="people"
                option-label="name"
                option-value="ref"
                filter
                show-clear
                :max-selected-labels="2"
                selected-items-label="{0} people"
                placeholder="Everyone"
                aria-label="People"
                class="people"
            >
                <template #option="{ option }">
                    <div class="select-person"><PersonAvatar :person="option" /><span>{{ option.name }}<small v-if="option.former">Former teammate</small></span></div>
                </template>
            </MultiSelect>
            <UiPick :model-value="period" label="Dates" :options="PERIODS" none="month" @update:model-value="choosePeriod" />
            <template v-if="period === 'custom'">
                <DateField v-model="filter.from" input-id="ledger-from" required aria-label="From" class="date" />
                <DateField v-model="filter.to" input-id="ledger-to" required aria-label="To" class="date" />
            </template>
            <UiPick v-model="filter.status" label="Status" :options="statuses" />
            <Button v-if="filtered" label="Clear" severity="secondary" @click="clearFilters" />
            <span v-if="!problem" class="count-note">{{ formatDay(filter.from) }} to {{ formatDay(filter.to) }}</span>
        </UiBar>
        <div v-if="problem" class="problem"><UiNotice tone="danger" role="alert">{{ problem }}</UiNotice></div>

        <div class="table-wrap">
            <DataTable
                v-if="filter.view === 'days'"
                :value="rows"
                :loading="loading"
                lazy
                paginator
                :always-show-paginator="total > 10"
                :rows="page.size"
                :first="(page.number - 1) * page.size"
                :total-records="total"
                :rows-per-page-options="[10, 25, 50, 100]"
                paginator-template="RowsPerPageDropdown CurrentPageReport FirstPageLink PrevPageLink NextPageLink LastPageLink"
                current-page-report-template="{first} to {last} of {totalRecords}"
                data-key="id"
                removable-sort
                :sort-field="page.sort"
                :sort-order="page.order"
                :default-sort-order="-1"
                :row-class="(row) => ({ 'is-open': row.id === chosen })"
                class="opens"
                @page="onPage"
                @sort="onSort"
                @row-click="emit('inspect', $event.data)"
            >
                <Column field="person" header="Name" :sortable="seesEveryone">
                    <template #body="{ data }">
                        <button type="button" class="who" :aria-label="`${data.user_name}, ${formatDay(data.work_date)}`" @click.stop="emit('inspect', data)">
                            <PersonAvatar :person="memberOf(data.user_id)" :name="data.user_name" /><span class="two-lines"><strong>{{ data.user_name }}</strong><small>{{ data.user_email }}</small></span>
                        </button>
                    </template>
                </Column>
                <Column field="date" header="Date" sortable><template #body="{ data }">{{ formatDay(data.work_date) }}</template></Column>
                <Column header="In" class="num ends" header-class="num ends"><template #body="{ data }">{{ formatClock(data.check_in_at) }}</template></Column>
                <Column header="" class="day-column"><template #body="{ data }"><DayLine v-if="data.check_in_at" :row="data" :start="office.workspace.work_start" :end="office.workspace.work_end" :zone="office.workspace.timezone" /></template></Column>
                <Column header="Out" class="ends" header-class="ends"><template #body="{ data }">{{ data.check_out_at ? formatClock(data.check_out_at) : ['open', 'on_break'].includes(data.status) ? 'Still in' : '' }}</template></Column>
                <Column field="worked" header="Worked" sortable class="num" header-class="num"><template #body="{ data }"><strong :class="{ 'warn-text': data.short_minutes }" :title="data.short_minutes ? `${minutesLabel(data.short_minutes)} less than a full day` : undefined">{{ data.counted_label }}</strong></template></Column>
                <Column field="overtime" header="Overtime" sortable class="num" header-class="num"><template #body="{ data }"><span :class="{ muted: !data.overtime_minutes }">{{ data.overtime_minutes > 0 ? data.overtime_label : '0' }}</span></template></Column>
                <Column header="Breaks" class="num" header-class="num"><template #body="{ data }">{{ data.break_label }}</template></Column>
                <Column header="Status"><template #body="{ data }"><UiState :tone="dayState(data).tone">{{ dayState(data).label }}</UiState></template></Column>
                <template #empty>
                    <UiEmpty v-if="!loading" kind="state" icon="pi pi-calendar" :title="failed ? 'The ledger did not load' : 'No days match these filters'">
                        <template #action><Button v-if="failed" label="Try again" icon="pi pi-refresh" severity="secondary" @click="load()" /></template>
                    </UiEmpty>
                </template>
            </DataTable>

            <DataTable
                v-else
                :value="summary"
                :loading="loading"
                :paginator="summary.length > 25"
                :rows="25"
                :rows-per-page-options="[25, 50, 100]"
                data-key="user_id"
                removable-sort
                class="opens"
                @row-click="openPerson($event.data)"
            >
                <Column field="user_name" header="Name" sortable>
                    <template #body="{ data }">
                        <button type="button" class="who" :aria-label="`Days of ${data.user_name}`" @click.stop="openPerson(data)">
                            <PersonAvatar :person="memberOf(data.user_id)" :name="data.user_name" /><span class="two-lines"><strong>{{ data.user_name }}</strong><small>{{ data.user_email }}</small></span>
                        </button>
                    </template>
                </Column>
                <Column field="days" header="Days" sortable class="num" header-class="num" />
                <Column field="worked" header="Worked" sortable class="num" header-class="num"><template #body="{ data }"><strong>{{ minutesLabel(data.worked) }}</strong></template></Column>
                <Column field="overtime" header="Overtime" sortable class="num" header-class="num"><template #body="{ data }"><span :class="{ muted: !data.overtime }">{{ data.overtime > 0 ? minutesLabel(data.overtime) : '0' }}</span></template></Column>
                <Column field="breaks" header="Breaks" sortable class="num" header-class="num"><template #body="{ data }">{{ minutesLabel(data.breaks) }}</template></Column>
                <Column field="leave" header="Leave days" sortable class="num" header-class="num" />
                <template #empty>
                    <UiEmpty v-if="!loading" kind="state" icon="pi pi-users" :title="failed ? 'The ledger did not load' : 'No one matches these filters'">
                        <template #action><Button v-if="failed" label="Try again" icon="pi pi-refresh" severity="secondary" @click="load()" /></template>
                    </UiEmpty>
                </template>
            </DataTable>
        </div>
    </div>
</template>

<style scoped>
.filters { padding-top: 0; }
.people { width: 200px; }
.date { width: 150px; }
.problem { padding: 0 var(--edge) 14px; }
.ledger :deep(td) { white-space: nowrap; }
.ledger :deep(.day-column) { width: 16%; }
.ledger .table-wrap { container-type: inline-size; }
.who { min-width: 150px; }
strong { font-weight: 600; }

/* With a day open beside it there is room for the names or for the lines. */
@container (max-width: 940px) {
    .ledger :deep(.day-column) { display: none; }
}

@container (max-width: 640px) {
    .ledger :deep(.ends) { display: none; }
}

@media (max-width: 700px) {
    .people,
    .date { flex: 1 1 140px; width: auto; }
}
</style>
