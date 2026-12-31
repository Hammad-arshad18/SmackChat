<script setup>
import { computed, onMounted, ref } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { downloadFile } from '@/download';
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import UiStepper from '@/components/ui/UiStepper.vue';
import { isWhole, payFigure, payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

/** What was approved in a year: by month, department, person and pay item. */
const office = useOfficeStore();
const toast = useToast();
const thisYear = Number(isoDateInZone(office.workspace.timezone).slice(0, 4));
const year = ref(thisYear);
const data = ref(null);
const failed = ref('');
const exporting = ref(false);
const view = ref('people');
const views = [{ value: 'people', label: 'People' }, { value: 'departments', label: 'Departments' }, { value: 'lines', label: 'Pay items' }];
const base = computed(() => `/workspaces/${office.slug}/payroll`);

onMounted(load);
async function load() {
    const wanted = year.value;
    data.value = null;
    failed.value = '';
    try {
        const answer = (await api.get(`${base.value}/reports`, { params: { year: wanted } })).data;
        if (wanted === year.value) data.value = answer;
    } catch (error) {
        if (wanted === year.value) failed.value = errorText(error);
    }
}
function showYear(wanted) {
    if (wanted === year.value || wanted > thisYear + 1) return;
    year.value = wanted;
    load();
}
async function exportYear() {
    exporting.value = true;
    try {
        await downloadFile(`${base.value}/reports/export`, `payroll-${year.value}.xlsx`, { year: year.value });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Export', detail: error.message, life: 5000 });
    } finally {
        exporting.value = false;
    }
}

const show = (amount) => payMoney(amount, data.value.currency);
/** The currency stands once under the figures. */
const whole = computed(() => isWhole([...Object.values(data.value.totals), ...data.value.people.flatMap((row) => [row.gross, row.deductions, row.net, row.cost]), ...data.value.lines.map((row) => row.amount)], data.value.currency));
const figure = (amount) => payFigure(amount, data.value.currency, whole.value);
const most = computed(() => Math.max(1, ...data.value.months.map((row) => row.cost)));
const monthName = (month) => new Intl.DateTimeFormat(undefined, { month: 'short' }).format(new Date(2026, month - 1, 1));
const kinds = { earning: 'Earning', reduction: 'Time not worked', deduction: 'Deduction', employer: 'Paid by the company', expense: 'Expense', advance: 'Loan handed over', repayment: 'Loan taken back', rounding: 'Rounding' };
</script>

<template>
    <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load()" /></template></UiNotice>
    <template v-else>
        <Teleport v-if="office.can('payroll.export') && data?.currency" to="#pay-do" defer><Button label="Export Excel" icon="pi pi-download" severity="secondary" :loading="exporting" @click="exportYear" /></Teleport>
        <UiBar>
            <UiStepper :label="String(year)" what="year" @step="(way) => showYear(year + way)" @now="showYear(thisYear)" />
            <template #end><UiSegment v-if="data?.currency" v-model="view" :options="views" aria-label="Group by" /></template>
        </UiBar>
        <Skeleton v-if="!data" height="16rem" />
        <UiEmpty v-else-if="!data.currency" kind="state" icon="pi pi-chart-bar" :title="`No approved payroll with a payday in ${year}`" />
        <template v-else>
            <UiStats>
                <UiStat label="Company cost" :value="figure(data.totals.cost)" :note="`${data.currency}, paydays in ${year}`" />
                <UiStat label="Gross pay" :value="figure(data.totals.gross)" />
                <UiStat label="Deductions" :value="figure(data.totals.deductions)" />
                <UiStat label="Net pay" :value="figure(data.totals.net)" />
            </UiStats>
            <UiPanel title="Company cost by payday" class="chart">
                <ol class="months">
                    <li v-for="row in data.months" :key="row.month" v-tooltip.top="row.cost ? show(row.cost) : ''">
                        <span class="bar-of"><i :style="{ height: `${(row.cost / most) * 100}%` }" /></span>
                        <small>{{ monthName(row.month) }}</small>
                        <span class="sr-only">{{ show(row.cost) }}</span>
                    </li>
                </ol>
            </UiPanel>
            <div class="table-wrap">
                <DataTable v-if="view !== 'lines'" :key="view" :value="data[view]" data-key="name" paginator :rows="25" :always-show-paginator="false" removable-sort size="small" :table-style="{ minWidth: '640px' }">
                    <Column field="name" :header="view === 'people' ? 'Name' : 'Department'" sortable />
                    <Column field="gross" header="Gross pay" sortable class="num" header-class="num"><template #body="{ data: row }">{{ figure(row.gross) }}</template></Column>
                    <Column field="deductions" header="Deductions" sortable class="num" header-class="num"><template #body="{ data: row }">{{ figure(row.deductions) }}</template></Column>
                    <Column field="net" header="Net pay" sortable class="num" header-class="num"><template #body="{ data: row }">{{ figure(row.net) }}</template></Column>
                    <Column field="cost" header="Company cost" sortable class="num" header-class="num"><template #body="{ data: row }">{{ figure(row.cost) }}</template></Column>
                </DataTable>
                <DataTable v-else :value="data.lines" paginator :rows="25" :always-show-paginator="false" size="small" :table-style="{ minWidth: '520px' }">
                    <Column field="label" header="Pay item" />
                    <Column header="Kind"><template #body="{ data: row }">{{ kinds[row.kind] }}</template></Column>
                    <Column header="Amount" class="num" header-class="num"><template #body="{ data: row }">{{ figure(row.amount) }}</template></Column>
                </DataTable>
            </div>
        </template>
    </template>
</template>

<style scoped>
.chart { margin: 16px var(--edge); }

.months {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.months li {
    display: grid;
    gap: 6px;
    justify-items: center;
    color: var(--muted);
}

.bar-of {
    display: flex;
    align-items: flex-end;
    width: min(44px, 100%);
    height: 110px;
    border-bottom: 1px solid var(--line-strong);
}

.bar-of i {
    width: 100%;
    border-radius: 3px 3px 0 0;
    background: var(--bar);
}

@media (max-width: 640px) {
    .months { gap: 3px; }
}
</style>
