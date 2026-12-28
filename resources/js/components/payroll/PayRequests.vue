<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import { labelOf, LOAN_KINDS, payMoney, REQUEST_STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { shortDay } from '@/lib/employees';

/** Advances, loans and expenses of everyone: what waits for an answer, and what was decided. */
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);

const quiet = () => load();
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load() {
    try {
        data.value = (await api.get(`${base.value}/requests`)).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}

const all = computed(() => [
    ...data.value.loans.map((row) => ({ ...row, type: 'loan', key: `loan-${row.id}`, title: labelOf(LOAN_KINDS, row.kind), detail: [row.installments > 1 ? `${row.installments} installments` : 'Back in one go', row.reason].filter(Boolean).join(' · ') })),
    ...data.value.expenses.map((row) => ({ ...row, type: 'expense', key: `expense-${row.id}`, title: row.category, detail: [shortDay(row.spent_on), row.description].filter(Boolean).join(' · ') })),
].sort((a, b) => b.asked_at.localeCompare(a.asked_at)));
const waiting = computed(() => all.value.filter((row) => row.status === 'pending'));
const decided = computed(() => all.value.filter((row) => row.status !== 'pending'));

const open = ref(null);
const form = reactive({ amount: null, installments: 1, with_payroll: true, starts_on: '', note: '' });
const handover = [{ value: true, label: 'With the next payslip' }, { value: false, label: 'Handed over already' }];
function review(row) {
    Object.assign(form, { amount: row.amount, installments: row.installments || 1, with_payroll: true, starts_on: '', note: '' });
    open.value = row;
}
async function decide(approve) {
    const row = open.value;
    busy.value = approve ? 'yes' : 'no';
    const body = { approve, note: form.note.trim() || null };
    if (approve && row.type === 'loan') Object.assign(body, { amount: form.amount, installments: form.installments, with_payroll: form.with_payroll, starts_on: form.starts_on || null });
    try {
        await api.post(`${base.value}/${row.type === 'loan' ? 'loans' : 'expenses'}/${row.id}/decide`, body);
        toast.add({ severity: 'success', summary: row.user.name, detail: approve ? 'Approved.' : 'Declined.', life: 2400 });
        open.value = null;
        await office.refreshMembers();
    } catch (error) {
        toast.add({ severity: 'error', summary: row.user.name, detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
        await load();
    }
}
function openReceipt(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/expenses/${row.id}/receipt`, name: `Receipt.${row.receipt.extension}`, extension: row.receipt.extension, kind: row.receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load()" /></section>
    <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />
    <template v-else>
        <section v-for="group in [{ title: 'Waiting for an answer', rows: waiting, empty: 'Nothing is waiting.' }, { title: 'Decided', rows: decided, empty: 'Nothing yet.' }]" :key="group.title" class="panel">
            <header class="card-head"><div><p class="card-kicker">Requests</p><h2>{{ group.title }}</h2></div></header>
            <ul v-if="group.rows.length" class="leave-list">
                <li v-for="row in group.rows" :key="row.key">
                    <PersonAvatar :person="row.user" />
                    <div class="setting-copy"><strong>{{ row.user.name }}</strong><small>{{ row.title }} · {{ row.detail }}</small></div>
                    <strong class="pay-amount">{{ payMoney(row.amount, row.currency) }}</strong>
                    <Button v-if="row.receipt" icon="pi pi-paperclip" size="small" severity="secondary" text rounded :aria-label="`Open the receipt of ${row.user.name}`" @click="openReceipt(row)" />
                    <Button v-if="row.can_decide" label="Review" size="small" :aria-label="`Review the request of ${row.user.name}`" @click="review(row)" />
                    <Tag v-else :value="REQUEST_STATUS[row.status].label" :severity="REQUEST_STATUS[row.status].severity" />
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-inbox" /><p>{{ group.empty }}</p></div>
        </section>
    </template>

    <Dialog :visible="!!open" modal :style="{ width: '30rem' }" class="smack-dialog" :header="open ? `${open.title} for ${open.user.name}` : ''" @update:visible="open = null">
        <div v-if="open" class="form-stack">
            <p v-if="open.reason || open.description" class="leave-reason">{{ open.reason || open.description }}</p>
            <template v-if="open.type === 'loan'">
                <div class="form-grid two">
                    <div class="field"><label for="decide-amount">Amount</label><MoneyField v-model="form.amount" input-id="decide-amount" :currency="open.currency" /></div>
                    <div class="field"><label for="decide-parts">Installments</label><InputNumber v-model="form.installments" input-id="decide-parts" :min="1" :max="120" show-buttons fluid /></div>
                </div>
                <div class="field"><span id="decide-handover" class="form-label">The money is given</span><SelectButton v-model="form.with_payroll" :options="handover" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="decide-handover" /></div>
                <div class="field"><label for="decide-start">Take it back from (optional)</label><DateField v-model="form.starts_on" input-id="decide-start" /><p class="fine">Empty: from the payslip after it was given.</p></div>
            </template>
            <template v-else>
                <div class="detail-rows">
                    <div><span>Amount</span><strong>{{ payMoney(open.amount, open.currency) }}</strong></div>
                    <div><span>Date</span><strong>{{ shortDay(open.spent_on) }}</strong></div>
                </div>
                <Button v-if="open.receipt" label="Open the receipt" icon="pi pi-paperclip" severity="secondary" outlined size="small" @click="openReceipt(open)" />
                <p v-else class="fine">There is no receipt.</p>
            </template>
            <div class="field"><label for="decide-note">Note for them (optional)</label><InputText id="decide-note" v-model="form.note" maxlength="500" fluid /></div>
        </div>
        <template #footer>
            <Button label="Decline" severity="danger" text :loading="busy === 'no'" @click="decide(false)" />
            <Button label="Approve" icon="pi pi-check" :loading="busy === 'yes'" @click="decide(true)" />
        </template>
    </Dialog>
</template>
