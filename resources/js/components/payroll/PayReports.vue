<script setup>
import { computed, onMounted, ref } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { downloadFile } from '@/download';
import { payMoney } from '@/lib/payroll';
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
function turnYear(by) {
    year.value += by;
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
const most = computed(() => Math.max(1, ...data.value.months.map((row) => row.cost)));
const monthName = (month) => new Intl.DateTimeFormat(undefined, { month: 'short' }).format(new Date(2026, month - 1, 1));
const kinds = { earning: 'Earning', reduction: 'Time not worked', deduction: 'Deduction', employer: 'Paid by the company', expense: 'Expense', advance: 'Loan handed over', repayment: 'Loan taken back', rounding: 'Rounding' };
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load()" /></section>
    <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />
    <template v-else>
        <section class="panel">
            <header class="card-head">
                <div><p class="card-kicker">By payday</p><h2>Company cost in {{ year }}</h2></div>
                <div class="page-tools">
                    <div class="month-switcher">
                        <Button icon="pi pi-chevron-left" text rounded aria-label="Previous year" @click="turnYear(-1)" />
                        <span class="month-label">{{ year }}</span>
                        <Button icon="pi pi-chevron-right" text rounded aria-label="Next year" :disabled="year > thisYear" @click="turnYear(1)" />
                    </div>
                    <Button v-if="office.can('payroll.export') && data.currency" label="Export Excel" icon="pi pi-download" size="small" severity="secondary" outlined :loading="exporting" @click="exportYear" />
                </div>
            </header>
            <div v-if="!data.currency" class="empty-mini"><i class="pi pi-chart-bar" /><p>No approved payroll with a payday in {{ year }}.</p></div>
            <template v-else>
                <div class="stat-strip">
                    <div class="stat-card"><div><strong>{{ show(data.totals.cost) }}</strong><small>Company cost</small></div></div>
                    <div class="stat-card"><div><strong>{{ show(data.totals.gross) }}</strong><small>Gross pay</small></div></div>
                    <div class="stat-card"><div><strong>{{ show(data.totals.deductions) }}</strong><small>Deductions</small></div></div>
                    <div class="stat-card"><div><strong>{{ show(data.totals.net) }}</strong><small>Net pay</small></div></div>
                </div>
                <ol class="pay-months">
                    <li v-for="row in data.months" :key="row.month" v-tooltip.top="row.cost ? show(row.cost) : ''">
                        <span class="pay-bar"><i :style="{ height: `${(row.cost / most) * 100}%` }" /></span>
                        <small>{{ monthName(row.month) }}</small>
                        <span class="sr-only">{{ show(row.cost) }}</span>
                    </li>
                </ol>
            </template>
        </section>

        <section v-if="data.currency" class="panel">
            <header class="card-head">
                <div><p class="card-kicker">{{ data.currency }}</p><h2>In detail</h2></div>
                <SelectButton v-model="view" :options="views" option-label="label" option-value="value" :allow-empty="false" aria-label="Group by" />
            </header>
            <DataTable v-if="view !== 'lines'" :key="view" :value="data[view]" data-key="name" paginator :rows="20" :always-show-paginator="false" removable-sort scrollable class="attendance-table pay-table">
                <Column field="name" :header="view === 'people' ? 'Person' : 'Department'" sortable />
                <Column field="gross" header="Gross pay" sortable class="num"><template #body="{ data: row }">{{ show(row.gross) }}</template></Column>
                <Column field="deductions" header="Deductions" sortable class="num"><template #body="{ data: row }">{{ show(row.deductions) }}</template></Column>
                <Column field="net" header="Net pay" sortable class="num"><template #body="{ data: row }">{{ show(row.net) }}</template></Column>
                <Column field="cost" header="Company cost" sortable class="num"><template #body="{ data: row }">{{ show(row.cost) }}</template></Column>
            </DataTable>
            <DataTable v-else :value="data.lines" paginator :rows="20" :always-show-paginator="false" scrollable class="attendance-table pay-table">
                <Column field="label" header="Pay item" />
                <Column header="Kind"><template #body="{ data: row }">{{ kinds[row.kind] }}</template></Column>
                <Column header="Amount" class="num"><template #body="{ data: row }">{{ show(row.amount) }}</template></Column>
            </DataTable>
        </section>
    </template>
</template>
