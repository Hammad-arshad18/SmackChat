<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import PayslipDesign from '@/components/PayslipDesign.vue';
import ModuleSection from '@/components/settings/ModuleSection.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import { shortDay } from '@/lib/employees';
import { currencies, FREQUENCIES, ITEM_KINDS, itemSummary, labelOf } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The rules of a company's payroll. No country is built in: taxes and rates are the company's to enter. */
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

const data = ref(null);
const failed = ref('');
const busy = ref('');
const startCurrency = ref('USD');
const allCurrencies = currencies();
const currency = computed(() => data.value.currency);
const rules = computed(() => data.value.rules);

const url = (path) => `/workspaces/${office.slug}/payroll/${path}`;

async function load() {
    try {
        data.value = (await api.get(url('settings'))).data;
        startCurrency.value = data.value.currency;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}

const quiet = () => { if (!busy.value) load(); };
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function change(key, action, done) {
    busy.value = key;
    try {
        data.value = (await action()).data;
        if (done) toast.add({ severity: 'success', summary: 'Payroll', detail: done, life: 2400 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Payroll', detail: errorText(error), life: 5000 });
        // A field shows what is saved, not what was refused.
        await load();

        return false;
    } finally {
        busy.value = '';
    }
}

async function turn(enabled) {
    const body = enabled && !data.value.currency_fixed ? { enabled, currency: startCurrency.value } : { enabled };
    if (await change('enabled', () => api.put(url('settings'), body), enabled ? 'Payroll is on.' : 'Payroll is off. Nothing was deleted.')) {
        await office.refreshMembers();
    }
}

function turnOff() {
    confirm.require({
        header: 'Turn payroll off?',
        message: 'Nobody can open payroll or their payslips until it is on again. Nothing is deleted.',
        rejectProps: { label: 'Keep it on', severity: 'secondary' },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => turn(false),
    });
}

function setRule(key, value) {
    if (JSON.stringify(rules.value[key]) === JSON.stringify(value)) return;
    change(key, () => api.put(url('settings'), { rules: { [key]: value } }), 'Saved.');
}

/* ---- rules ---- */

const overtime = (row) => ({ type: 'number', max: 10, step: 0.25, fraction: 2, suffix: ' × pay', shown: (rule) => rule.overtime, ...row });
const groups = computed(() => [
    {
        title: 'Approval and payslips',
        rows: [
            { key: 'one_person', type: 'switch', label: 'One person may prepare and approve', help: 'Off, whoever submits a payroll needs someone else to approve it. The owner always can.' },
            { key: 'show_payslips', type: 'select', label: 'Show payslips to people', help: 'They get a notification then, without an amount in it.', options: [{ value: 'paid', label: 'Once they are paid' }, { value: 'payday', label: 'On payday' }, { value: 'approved', label: 'Once approved' }] },
            { key: 'change_percent', type: 'number', label: 'Point out large changes', help: 'The approver is shown when someone\'s net pay moved by more than this since last time.', min: 1, max: 100, suffix: '%' },
            { key: 'round_net', type: 'switch', label: 'Round net pay to whole units', help: 'For example to whole dollars. The difference is a line on the payslip.' },
        ],
    },
    {
        title: 'Time',
        intro: 'How attendance and leave change someone\'s pay.',
        rows: [
            { key: 'day_basis', type: 'select', label: 'What one day of a monthly salary is', help: 'Used for unpaid days, and for people who start or leave during a month.', options: [{ value: 'working', label: 'Salary ÷ working days' }, { value: 'calendar', label: 'Salary ÷ calendar days' }, { value: 'fixed', label: 'Salary ÷ a fixed number' }] },
            { key: 'fixed_days', type: 'number', label: 'Days in a month', help: 'For schedules by the month. Others use calendar days.', min: 1, max: 31, shown: (rule) => rule.day_basis === 'fixed' },
            { key: 'month_hours', type: 'number', label: 'Hours in a month', help: 'What a monthly salary is divided by for one hour. Empty: a day\'s pay by the hours of a standard day.', min: 1, max: 744, fraction: 2, empty: true },
            { key: 'deduct_unpaid_leave', type: 'switch', label: 'Take off unpaid leave', help: 'Leave that was approved without pay.' },
            { key: 'deduct_absence', type: 'switch', label: 'Take off absence', help: 'Working days without a check-in and without leave.' },
            { key: 'deduct_late', type: 'switch', label: 'Take off late arrivals', help: 'By the minute.' },
            { key: 'late_grace', type: 'number', label: 'Late by up to this is fine', help: 'Later than this, all of it counts.', max: 480, suffix: ' min', shown: (rule) => rule.deduct_late },
            { key: 'deduct_early', type: 'switch', label: 'Take off leaving early', help: 'By the minute.' },
            { key: 'early_grace', type: 'number', label: 'Early by up to this is fine', help: 'Earlier than this, all of it counts.', max: 480, suffix: ' min', shown: (rule) => rule.deduct_early },
            { key: 'machine_break', type: 'switch', label: 'Unrecorded breaks are not paid by the hour', help: 'When the attendance machine did not record a break, the break allowance of the schedule is taken off hourly pay. A monthly salary stays the same.' },
            { key: 'holidays_paid', type: 'switch', label: 'Pay holidays by the day and hour', help: 'People paid by the day or hour get a standard day for a holiday.' },
        ],
    },
    {
        title: 'Overtime',
        rows: [
            { key: 'overtime', type: 'switch', label: 'Pay overtime', help: 'Time past a standard day, and all time on days off and holidays. You can leave single people out.' },
            overtime({ key: 'overtime_work', label: 'On working days', help: '1.25 is an hour and a quarter of pay for one hour.' }),
            overtime({ key: 'overtime_off', label: 'On days off' }),
            overtime({ key: 'overtime_holiday', label: 'On holidays' }),
            overtime({ key: 'overtime_minimum', label: 'Less than this a day does not count', max: 480, step: 5, fraction: 0, suffix: ' min' }),
            overtime({ key: 'overtime_step', label: 'Count it in steps of', help: 'Rounded down, for each day.', min: 1, max: 60, step: 5, fraction: 0, suffix: ' min' }),
            overtime({ key: 'overtime_max_hours', label: 'Most hours for one payroll', help: 'Empty: no limit.', max: 400, step: 1, suffix: ' h', empty: true }),
        ],
    },
    {
        title: 'Advances and expenses',
        rows: [
            { key: 'loans', type: 'switch', label: 'People can ask for an advance or a loan', help: 'Someone with that permission decides. It is taken back from later payslips.' },
            { key: 'loan_max', type: 'money', label: 'Most they can ask for', help: 'Empty: no limit. Whoever decides can agree to more.', shown: (rule) => rule.loans },
            { key: 'loan_installments', type: 'number', label: 'Most installments', min: 1, max: 120, shown: (rule) => rule.loans },
            { key: 'expenses', type: 'switch', label: 'People can send in expenses', help: 'Approved ones are paid back with the next payslip.' },
            { key: 'receipt_required', type: 'switch', label: 'A receipt is required', help: 'A photo or a PDF.', shown: (rule) => rule.expenses },
        ],
    },
    {
        title: 'When someone leaves',
        intro: 'For the final settlement. Check what the law and your contracts ask for.',
        rows: [
            { key: 'leaving_days', type: 'number', label: 'Divide a month\'s pay by', help: 'To get one day of unused leave or end-of-service pay.', min: 1, max: 31, suffix: ' days' },
            { key: 'leaving_counted', type: 'switch', label: 'Include allowances', help: 'Those that count in the daily rate, not only basic pay.' },
            { key: 'leave_payout_types', type: 'multi', label: 'Pay out unused days of', help: 'Leave types to pay out when someone leaves.', options: data.value.leave_types.map((row) => ({ value: row.id, label: row.name })), placeholder: 'None' },
            { key: 'leave_payout_earned', type: 'switch', label: 'Only the days earned so far', help: 'Someone who leaves in June has earned half of the year\'s days.', shown: (rule) => rule.leave_payout_types.length > 0 },
            { key: 'service_pay', type: 'switch', label: 'End-of-service pay', help: 'Days of pay for each year someone worked here.' },
            { key: 'service_min_years', type: 'number', label: 'After at least', max: 40, fraction: 2, suffix: ' years', shown: (rule) => rule.service_pay },
            { key: 'service_max_months', type: 'number', label: 'At most', help: 'Empty: no limit.', max: 120, fraction: 1, suffix: ' months of pay', empty: true, shown: (rule) => rule.service_pay },
            { key: 'leaving_taxable', type: 'switch', label: 'These payments are taxed', help: 'With the taxes you set up as pay items.' },
        ],
    },
    {
        title: 'Payment list',
        rows: [
            { key: 'payment_columns', type: 'multi', label: 'Columns', help: 'In this order, for your bank or whoever pays.', options: Object.entries(data.value.payment_columns).map(([value, label]) => ({ value, label })), placeholder: 'Choose columns' },
        ],
    },
]);
const shownRows = (group) => group.rows.filter((row) => !row.shown || row.shown(rules.value));

const categories = ref('');
const categoriesOpen = ref(false);
function openCategories() {
    categories.value = rules.value.expense_categories.join('\n');
    categoriesOpen.value = true;
}
async function saveCategories() {
    const list = [...new Set(categories.value.split('\n').map((line) => line.trim()).filter(Boolean))];
    if (await change('expense_categories', () => api.put(url('settings'), { rules: { expense_categories: list } }), 'Categories saved.')) categoriesOpen.value = false;
}

/* ---- steps, for a tax and for end-of-service pay ---- */

const bandsOpen = ref(false);
const serviceBands = ref([]);
function openBands() {
    serviceBands.value = rules.value.service_bands.length ? rules.value.service_bands.map((band) => ({ ...band })) : [{ up_to: null, days: 21 }];
    bandsOpen.value = true;
}
async function saveBands() {
    if (await change('service_bands', () => api.put(url('settings'), { rules: { service_bands: serviceBands.value } }), 'Saved.')) bandsOpen.value = false;
}
/** The last step has no end, so a new one goes before it. */
function addStep(list, blank) {
    list.splice(Math.max(0, list.length - 1), 0, blank);
}
/* ---- schedules ---- */

const scheduleOpen = ref(false);
const schedule = reactive({ id: null, name: '', frequency: 'monthly', start_day: 1, anchor: '', pay_after_days: 0, active: true });
const weekly = computed(() => ['two_weeks', 'weekly'].includes(schedule.frequency));

function openSchedule(row = null) {
    Object.assign(schedule, { id: null, name: '', frequency: 'monthly', start_day: 1, pay_after_days: 0, active: true, ...(row || {}), anchor: row?.anchor || '' });
    scheduleOpen.value = true;
}
function payday(row) {
    const days = Math.abs(row.pay_after_days);

    return days ? `${days} ${days === 1 ? 'day' : 'days'} ${row.pay_after_days > 0 ? 'after' : 'before'} the last day` : 'The last day';
}
async function saveSchedule() {
    const body = { ...schedule, name: schedule.name.trim(), anchor: weekly.value ? schedule.anchor : null };
    if (await change('schedule', () => (schedule.id ? api.put(url(`schedules/${schedule.id}`), body) : api.post(url('schedules'), body)), 'Schedule saved.')) scheduleOpen.value = false;
}
async function removeSchedule() {
    if (await change('schedule-delete', () => api.delete(url(`schedules/${schedule.id}`)), 'Schedule deleted.')) scheduleOpen.value = false;
}

/* ---- pay items ---- */

const itemOpen = ref(false);
const blankItem = {
    id: null, name: '', kind: 'earning', method: 'fixed', everyone: true, active: true, code: '', starts_on: '', ends_on: '',
    amount: null, percent: null, of: 'basic', items: [], per: 'unit', spread: 'month', bands: [], min: null, max: null, taxable: true, before_tax: false, prorated: true, in_rates: false,
};
const item = reactive({ ...blankItem });
const starters = [
    { name: 'Housing allowance', kind: 'earning', method: 'fixed', everyone: false },
    { name: 'Transport allowance', kind: 'earning', method: 'fixed', everyone: false },
    { name: 'Income tax', kind: 'deduction', method: 'bands', of: 'taxable' },
    { name: 'Pension', kind: 'deduction', method: 'percent', of: 'basic', before_tax: true },
    { name: 'Pension, company part', kind: 'employer', method: 'percent', of: 'basic' },
];
const unused = computed(() => starters.filter((row) => !data.value.items.some((other) => other.name.toLowerCase() === row.name.toLowerCase())));
const methods = computed(() => [
    { value: 'fixed', label: 'Amount' },
    { value: 'percent', label: 'Percentage' },
    { value: 'rate', label: 'Rate' },
    ...(item.kind === 'earning' ? [] : [{ value: 'bands', label: 'In steps' }]),
]);
const bases = computed(() => [
    { value: 'basic', label: 'Basic pay' },
    { value: 'items', label: 'Chosen items' },
    ...(item.kind === 'earning' ? [] : [{ value: 'gross', label: 'Gross pay' }]),
    ...(item.kind === 'employer' || (item.kind === 'deduction' && !item.before_tax) ? [{ value: 'taxable', label: 'Taxable pay' }] : []),
]);
const perOptions = [{ value: 'hour', label: 'Each hour worked' }, { value: 'day', label: 'Each day worked' }, { value: 'unit', label: 'Each unit, entered in the payroll' }];
const otherItems = computed(() => [{ value: 'basic', label: 'Basic pay' }, ...data.value.items.filter((row) => row.id !== item.id).map((row) => ({ value: row.id, label: row.name }))]);

/** What was chosen may not exist for another kind of item. */
function fixChoices() {
    if (!methods.value.some((row) => row.value === item.method)) item.method = 'fixed';
    if (!bases.value.some((row) => row.value === item.of)) item.of = 'basic';
    if (item.method === 'bands' && !item.bands.length) item.bands = [{ up_to: null, percent: null }];
}
function openItem(row = null, starter = null) {
    Object.assign(item, structuredClone(blankItem), starter || {}, row ? { ...row, ...JSON.parse(JSON.stringify(row.config)), code: row.code || '', starts_on: row.starts_on || '', ends_on: row.ends_on || '' } : {});
    fixChoices();
    itemOpen.value = true;
}
async function saveItem() {
    const keys = ['amount', 'percent', 'of', 'items', 'per', 'spread', 'bands', 'min', 'max', 'taxable', 'before_tax', 'prorated', 'in_rates'];
    const body = {
        name: item.name.trim(), kind: item.kind, method: item.method, everyone: item.everyone, active: item.active,
        code: item.code || null, starts_on: item.starts_on || null, ends_on: item.ends_on || null,
        config: Object.fromEntries(keys.filter((key) => !((key === 'bands' && item.method !== 'bands') || (key === 'items' && item.of !== 'items'))).map((key) => [key, item[key]])),
    };
    if (!['percent', 'bands'].includes(item.method)) delete body.config.of;
    if (await change('item', () => (item.id ? api.put(url(`items/${item.id}`), body) : api.post(url('items'), body)), 'Pay item saved.')) itemOpen.value = false;
}
async function removeItem() {
    if (await change('item-delete', () => api.delete(url(`items/${item.id}`)), 'Pay item deleted.')) itemOpen.value = false;
}
function move(index, by) {
    const ids = data.value.items.map((row) => row.id);
    [ids[index], ids[index + by]] = [ids[index + by], ids[index]];
    change('order', () => api.put(url('items/order'), { items: ids }));
}
const itemNotes = (row) => [
    row.active ? '' : 'Off',
    row.kind === 'earning' && row.config.taxable === false ? 'Not taxed' : '',
    row.kind === 'deduction' && row.config.before_tax ? 'Before tax' : '',
    row.starts_on ? `From ${shortDay(row.starts_on)}` : '',
].filter(Boolean).join(', ');
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load()" />
    <div v-else class="parts">
        <ModuleSection
            title="Payroll"
            :about="data.enabled ? `Counted in ${data.currency}. Salaries are set on the Payroll page, under People.` : 'Turn attendance and leave into payslips: salaries, taxes you set up yourself, advances, expenses, and an approval before anyone is paid.'"
            :on="data.enabled"
            turn-on="Turn on payroll"
            :busy="busy === 'enabled'"
            @on="turn(true)"
            @off="turnOff"
        >
            <template v-if="!data.enabled">
                <SettingRow label="Who sees it" help="Only the owner at first. Admins do not. The owner gives it to others, such as an accountant, under Access." />
                <SettingRow label="SmackChat does not send money" help="It makes the payment list, and you pay from your bank." />
                <SettingRow label="No country's rules are built in" help="Enter the taxes and contributions that apply to you." />
                <SettingRow label="Main currency" :help="data.currency_fixed ? 'There are payrolls in it already, so it stays.' : 'Reports add up in it. People can still be paid in others. It stays once there is a payroll.'" for="payroll-currency" wide>
                    <Select v-model="startCurrency" input-id="payroll-currency" :options="allCurrencies" option-label="label" option-value="value" filter :disabled="data.currency_fixed" />
                </SettingRow>
            </template>
            <SettingRow v-else-if="!data.currency_fixed" label="Main currency" help="It stays once there is a payroll." for="payroll-main" wide>
                <Select :model-value="data.currency" input-id="payroll-main" :options="allCurrencies" option-label="label" option-value="value" filter @update:model-value="change('currency', () => api.put(url('settings'), { currency: $event }), 'Currency saved.')" />
            </SettingRow>
        </ModuleSection>

        <template v-if="data.enabled">
            <SettingsSection title="Pay schedules" about="How often people are paid. Each person is on one.">
                <template #end><Button label="Add schedule" icon="pi pi-plus" size="small" severity="secondary" @click="openSchedule()" /></template>
                <div class="table-wrap">
                    <table class="plain-table">
                        <thead><tr><th scope="col">Schedule</th><th scope="col">How often</th><th scope="col" class="wide-only">Payday</th><th scope="col" class="num">People</th><th scope="col"><span class="sr-only">Edit</span></th></tr></thead>
                        <tbody>
                            <tr v-for="row in data.schedules" :key="row.id" class="opens" @click="openSchedule(row)">
                                <th scope="row">{{ row.name }}<small v-if="!row.active">Off</small></th>
                                <td>{{ labelOf(FREQUENCIES, row.frequency) }}<small v-if="row.frequency === 'monthly' && row.start_day > 1">From day {{ row.start_day }}</small></td>
                                <td class="wide-only">{{ payday(row) }}</td>
                                <td class="num">{{ row.people }}</td>
                                <td class="does"><Button icon="pi pi-pencil" size="small" severity="secondary" text :aria-label="`Edit ${row.name}`" @click.stop="openSchedule(row)" /></td>
                            </tr>
                        </tbody>
                    </table>
                    <UiEmpty v-if="!data.schedules.length" icon="pi pi-calendar">No schedules yet.</UiEmpty>
                </div>
            </SettingsSection>

            <SettingsSection title="Pay items" about="Allowances, taxes and contributions. They are worked out in this order.">
                <template #end><Button label="Add pay item" icon="pi pi-plus" size="small" severity="secondary" @click="openItem()" /></template>
                <div v-if="data.items.length" class="table-wrap">
                    <table class="plain-table stack">
                        <thead><tr><th scope="col">Item</th><th scope="col" class="wide-only">What it does</th><th scope="col">Worked out as</th><th scope="col"><span class="sr-only">Order and edit</span></th></tr></thead>
                        <tbody>
                            <tr v-for="(row, index) in data.items" :key="row.id" class="opens" @click="openItem(row)">
                                <th scope="row">{{ row.name }}<small v-if="itemNotes(row)">{{ itemNotes(row) }}</small></th>
                                <td class="wide-only">{{ labelOf(ITEM_KINDS, row.kind) }}</td>
                                <td>{{ itemSummary(row, currency, data.items) }}<small>{{ row.everyone ? 'For everyone' : 'Only people who have it' }}</small></td>
                                <td class="does">
                                    <Button icon="pi pi-arrow-up" size="small" severity="secondary" text :disabled="index === 0 || !!busy" :aria-label="`Move ${row.name} up`" @click.stop="move(index, -1)" />
                                    <Button icon="pi pi-arrow-down" size="small" severity="secondary" text :disabled="index === data.items.length - 1 || !!busy" :aria-label="`Move ${row.name} down`" @click.stop="move(index, 1)" />
                                    <Button icon="pi pi-pencil" size="small" severity="secondary" text :aria-label="`Edit ${row.name}`" @click.stop="openItem(row)" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="unused.length && data.items.length < 5" class="starters">
                    <span class="muted">Start with</span>
                    <Button v-for="row in unused" :key="row.name" :label="row.name" size="small" severity="secondary" @click="openItem(null, row)" />
                </div>
            </SettingsSection>

            <PayslipDesign v-if="office.can('payroll.setup')" />

            <SettingsSection v-for="group in groups" :key="group.title" :title="group.title" :about="group.intro">
                <SettingRow v-for="row in shownRows(group)" :key="row.key" :label="row.label" :help="row.help" :for="`rule-${row.key}`" :label-id="`rule-label-${row.key}`" :wide="row.type !== 'switch'">
                    <ToggleSwitch v-if="row.type === 'switch'" :model-value="rules[row.key]" :input-id="`rule-${row.key}`" :disabled="busy === row.key" @update:model-value="setRule(row.key, $event)" />
                    <Select v-else-if="row.type === 'select'" :model-value="rules[row.key]" :input-id="`rule-${row.key}`" :options="row.options" option-label="label" option-value="value" fluid @update:model-value="setRule(row.key, $event)" />
                    <MultiSelect v-else-if="row.type === 'multi'" :model-value="rules[row.key]" :input-id="`rule-${row.key}`" :options="row.options" option-label="label" option-value="value" :placeholder="row.placeholder" :max-selected-labels="2" fluid @update:model-value="setRule(row.key, $event)" />
                    <MoneyField v-else-if="row.type === 'money'" :model-value="rules[row.key]" :input-id="`rule-${row.key}`" :currency="data.currency" placeholder="No limit" @update:model-value="setRule(row.key, $event)" />
                    <InputNumber
                        v-else
                        :model-value="Number(rules[row.key]) || (row.empty && rules[row.key] === null ? null : 0)"
                        :input-id="`rule-${row.key}`"
                        :min="row.min || 0"
                        :max="row.max"
                        :max-fraction-digits="row.fraction || 0"
                        :suffix="row.suffix"
                        fluid
                        @update:model-value="row.empty || $event !== null ? setRule(row.key, $event) : null"
                    />
                </SettingRow>
                <SettingRow v-if="group.title === 'Advances and expenses' && rules.expenses" label="Categories" :help="rules.expense_categories.join(', ')">
                    <Button label="Edit" size="small" severity="secondary" aria-label="Edit expense categories" @click="openCategories" />
                </SettingRow>
                <template v-if="group.title === 'When someone leaves' && rules.service_pay">
                    <SettingRow label="Days of pay for each year" :help="rules.service_bands.length ? 'Used for end-of-service pay. Later years can have more.' : 'Not set yet, so nothing is paid.'">
                        <Button label="Edit" size="small" severity="secondary" aria-label="Edit the days for each year" @click="openBands" />
                    </SettingRow>
                    <div v-if="rules.service_bands.length" class="table-wrap">
                        <table class="plain-table">
                            <thead><tr><th scope="col">Years worked here</th><th scope="col" class="num">Days of pay for each</th></tr></thead>
                            <tbody>
                                <tr v-for="(band, index) in rules.service_bands" :key="index"><th scope="row">{{ band.up_to ? `Up to year ${band.up_to}` : index ? 'Every year after' : 'Every year' }}</th><td class="num">{{ band.days }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </SettingsSection>
        </template>

        <Dialog v-model:visible="scheduleOpen" modal :style="{ width: '30rem' }" class="smack-dialog" :header="schedule.id ? `Edit ${schedule.name}` : 'Add a pay schedule'">
            <form class="form-stack" @submit.prevent="saveSchedule">
                <div class="field"><label for="schedule-name">Name</label><InputText id="schedule-name" v-model="schedule.name" maxlength="80" placeholder="Monthly" fluid /></div>
                <div class="field"><label for="schedule-frequency">How often</label><Select v-model="schedule.frequency" input-id="schedule-frequency" :options="FREQUENCIES" option-label="label" option-value="value" fluid /></div>
                <div v-if="schedule.frequency === 'monthly'" class="field">
                    <label for="schedule-start">A period starts on day</label>
                    <InputNumber v-model="schedule.start_day" input-id="schedule-start" :min="1" :max="28" show-buttons fluid />
                    <p class="fine">{{ schedule.start_day > 1 ? `From the ${schedule.start_day}th of one month to the ${schedule.start_day - 1}th of the next. Attendance and leave are counted over the same days.` : 'The calendar month. Choose 26 to count attendance from the 26th to the 25th.' }}</p>
                </div>
                <div v-if="weekly" class="field">
                    <label for="schedule-anchor">First day of one period</label>
                    <DateField v-model="schedule.anchor" input-id="schedule-anchor" required />
                    <p class="fine">Any period you know. The others follow from it.</p>
                </div>
                <div class="field">
                    <label for="schedule-pay">Payday, in days after the last day</label>
                    <InputNumber v-model="schedule.pay_after_days" input-id="schedule-pay" :min="-15" :max="31" show-buttons fluid />
                    <p class="fine">0 is the last day itself, −3 three days before it. You can change it for each payroll.</p>
                </div>
                <div v-if="schedule.id" class="switch-row">
                    <div><strong id="schedule-active">In use</strong><small>Turned off, it is not offered for new payrolls.</small></div>
                    <ToggleSwitch v-model="schedule.active" aria-labelledby="schedule-active" />
                </div>
                <div class="dialog-actions">
                    <Button v-if="schedule.id" label="Delete" text severity="danger" type="button" class="first" :loading="busy === 'schedule-delete'" @click="removeSchedule" />
                    <Button label="Cancel" severity="secondary" type="button" @click="scheduleOpen = false" />
                    <Button type="submit" label="Save" :disabled="!schedule.name.trim()" :loading="busy === 'schedule'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="itemOpen" modal :style="{ width: '36rem' }" class="smack-dialog" :header="item.id ? `Edit ${item.name}` : 'Add a pay item'">
            <form class="form-stack" @submit.prevent="saveItem">
                <div class="field"><label for="item-name">Name</label><InputText id="item-name" v-model="item.name" maxlength="80" placeholder="Housing allowance" fluid /></div>
                <div class="field">
                    <span id="item-kind" class="form-label">What it does</span>
                    <UiSegment v-model="item.kind" :options="ITEM_KINDS" aria-labelledby="item-kind" @update:model-value="fixChoices" />
                    <p class="fine">{{ ITEM_KINDS.find((row) => row.value === item.kind).help }}</p>
                </div>
                <div class="field">
                    <span id="item-method" class="form-label">Worked out as</span>
                    <UiSegment v-model="item.method" :options="methods" aria-labelledby="item-method" @update:model-value="fixChoices" />
                </div>

                <div v-if="item.method === 'fixed' || item.method === 'rate'" class="form-grid" :class="{ two: item.method === 'rate' }">
                    <div class="field">
                        <label for="item-amount">{{ item.method === 'fixed' ? 'Amount a month' : 'Amount' }}</label>
                        <MoneyField v-model="item.amount" input-id="item-amount" :currency="data.currency" />
                    </div>
                    <div v-if="item.method === 'rate'" class="field"><label for="item-per">For</label><Select v-model="item.per" input-id="item-per" :options="perOptions" option-label="label" option-value="value" fluid /></div>
                </div>
                <p v-if="item.method === 'fixed'" class="fine under">Someone can have another amount, set with their salary. Paid twice a month, each payslip has half.</p>

                <div v-if="item.method === 'percent' || item.method === 'bands'" class="form-grid" :class="{ two: item.method === 'percent' }">
                    <div v-if="item.method === 'percent'" class="field"><label for="item-percent">Percentage</label><InputNumber v-model="item.percent" input-id="item-percent" :min="0" :max="1000" :max-fraction-digits="3" suffix=" %" fluid /></div>
                    <div class="field"><label for="item-of">Of</label><Select v-model="item.of" input-id="item-of" :options="bases" option-label="label" option-value="value" fluid /></div>
                </div>
                <div v-if="(item.method === 'percent' || item.method === 'bands') && item.of === 'items'" class="field">
                    <label for="item-items">Which</label>
                    <MultiSelect v-model="item.items" input-id="item-items" :options="otherItems" option-label="label" option-value="value" placeholder="Choose items" fluid />
                    <p class="fine">Only items that come before this one in the list are counted.</p>
                </div>

                <div v-if="item.method === 'bands'" class="field" role="group" aria-labelledby="item-steps">
                    <span id="item-steps" class="form-label">Steps</span>
                    <UiSegment v-model="item.spread" :options="[{ value: 'month', label: 'Limits for a month' }, { value: 'year', label: 'Limits for a year' }]" aria-label="What the limits are for" />
                    <div v-for="(band, index) in item.bands" :key="index" class="step">
                        <MoneyField v-if="band.up_to !== null || index < item.bands.length - 1" v-model="band.up_to" :currency="data.currency" :aria-label="`Step ${index + 1} up to`" prefix="Up to " placeholder="Up to" />
                        <span v-else class="rest">{{ item.bands.length > 1 ? 'Everything above' : 'All of it' }}</span>
                        <InputNumber v-model="band.percent" :min="0" :max="100" :max-fraction-digits="3" suffix=" %" :aria-label="`Step ${index + 1} percentage`" fluid />
                        <Button icon="pi pi-times" text severity="secondary" type="button" :disabled="index === item.bands.length - 1" :aria-label="`Remove step ${index + 1}`" @click="item.bands.splice(index, 1)" />
                    </div>
                    <Button label="Add a step" icon="pi pi-plus" severity="secondary" size="small" type="button" class="add" @click="addStep(item.bands, { up_to: null, percent: 0 })" />
                    <p class="fine">Each part of the pay is charged its own percentage, like most income taxes.</p>
                </div>

                <div class="switch-row">
                    <div><strong id="item-everyone">For everyone</strong><small>{{ item.everyone ? 'You can leave single people out, with their salary.' : 'Only people who are given it with their salary.' }}</small></div>
                    <ToggleSwitch v-model="item.everyone" aria-labelledby="item-everyone" />
                </div>
                <div v-if="item.kind === 'earning'" class="switch-row">
                    <div><strong id="item-taxable">Taxed</strong><small>Counts as taxable pay.</small></div>
                    <ToggleSwitch v-model="item.taxable" aria-labelledby="item-taxable" />
                </div>
                <div v-if="item.kind === 'deduction'" class="switch-row">
                    <div><strong id="item-before">Taken off before tax</strong><small>Makes taxable pay smaller, as many pensions do.</small></div>
                    <ToggleSwitch v-model="item.before_tax" aria-labelledby="item-before" @update:model-value="fixChoices" />
                </div>

                <details class="more">
                    <summary>More</summary>
                    <div class="form-stack">
                        <div v-if="item.method === 'fixed'" class="switch-row">
                            <div><strong id="item-prorated">Less for part of a month</strong><small>For someone who starts or leaves during it.</small></div>
                            <ToggleSwitch v-model="item.prorated" aria-labelledby="item-prorated" />
                        </div>
                        <div v-if="item.kind === 'earning' && item.method === 'fixed'" class="switch-row">
                            <div><strong id="item-rates">Counts in the daily and hourly rate</strong><small>For overtime, and for days that are taken off.</small></div>
                            <ToggleSwitch v-model="item.in_rates" aria-labelledby="item-rates" />
                        </div>
                        <div v-if="item.method !== 'fixed'" class="form-grid two">
                            <div class="field"><label for="item-min">At least, a month</label><MoneyField v-model="item.min" input-id="item-min" :currency="data.currency" placeholder="No limit" /></div>
                            <div class="field"><label for="item-max">At most, a month</label><MoneyField v-model="item.max" input-id="item-max" :currency="data.currency" placeholder="No limit" /></div>
                        </div>
                        <div class="form-grid two">
                            <div class="field"><label for="item-starts">From</label><DateField v-model="item.starts_on" input-id="item-starts" /></div>
                            <div class="field"><label for="item-ends">Until</label><DateField v-model="item.ends_on" input-id="item-ends" /></div>
                        </div>
                        <div class="field"><label for="item-code">Account code</label><InputText id="item-code" v-model="item.code" maxlength="40" placeholder="For your bookkeeping" fluid /></div>
                        <div v-if="item.id" class="switch-row">
                            <div><strong id="item-active">In use</strong><small>Turned off, finished payrolls keep it.</small></div>
                            <ToggleSwitch v-model="item.active" aria-labelledby="item-active" />
                        </div>
                    </div>
                </details>

                <div class="dialog-actions">
                    <Button v-if="item.id" label="Delete" text severity="danger" type="button" class="first" :loading="busy === 'item-delete'" @click="removeItem" />
                    <Button label="Cancel" severity="secondary" type="button" @click="itemOpen = false" />
                    <Button type="submit" label="Save" :disabled="!item.name.trim()" :loading="busy === 'item'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="categoriesOpen" modal :style="{ width: '26rem' }" class="smack-dialog" header="Expense categories">
            <form class="form-stack" @submit.prevent="saveCategories">
                <div class="field"><label for="expense-categories">One on each line</label><Textarea id="expense-categories" v-model="categories" rows="7" fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" severity="secondary" type="button" @click="categoriesOpen = false" />
                    <Button type="submit" label="Save" :loading="busy === 'expense_categories'" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="bandsOpen" modal :style="{ width: '30rem' }" class="smack-dialog" header="End-of-service pay">
            <form class="form-stack" @submit.prevent="saveBands">
                <p class="muted">How many days of pay someone gets for each year. Later years can have more.</p>
                <div v-for="(band, index) in serviceBands" :key="index" class="step">
                    <InputNumber v-if="index < serviceBands.length - 1" v-model="band.up_to" :min="0.5" :max="60" :max-fraction-digits="1" prefix="Up to year " :aria-label="`Step ${index + 1} up to year`" fluid />
                    <span v-else class="rest">{{ serviceBands.length > 1 ? 'Every year after' : 'Every year' }}</span>
                    <InputNumber v-model="band.days" :min="0" :max="366" :max-fraction-digits="2" suffix=" days" :aria-label="`Step ${index + 1} days`" fluid />
                    <Button icon="pi pi-times" text severity="secondary" type="button" :disabled="index === serviceBands.length - 1" :aria-label="`Remove step ${index + 1}`" @click="serviceBands.splice(index, 1)" />
                </div>
                <Button label="Add a step" icon="pi pi-plus" severity="secondary" size="small" type="button" class="add" @click="addStep(serviceBands, { up_to: 5, days: 21 })" />
                <div class="dialog-actions">
                    <Button label="Cancel" severity="secondary" type="button" @click="bandsOpen = false" />
                    <Button type="submit" label="Save" :loading="busy === 'service_bands'" />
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

.under { margin-top: -10px; }
.first { margin-right: auto; }
.add { justify-self: start; }

.step {
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) auto;
    align-items: center;
    gap: 8px;
}

.rest { color: var(--muted-strong); }

.more summary {
    width: fit-content;
    color: var(--ink);
    font-weight: 500;
    cursor: pointer;
}

.more[open] summary { margin-bottom: 12px; }

@container settings (max-width: 520px) {
    .wide-only { display: none; }
}
</style>
