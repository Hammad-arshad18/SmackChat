<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import { shortDay } from '@/lib/employees';
import { labelOf, LOAN_KINDS, payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** Deciding on an advance, a loan or an expense. The request is a row of the server with `type`: loan or expense. */
const request = defineModel('request', { type: Object, default: null });
const emit = defineEmits(['decided']);
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const busy = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);
const form = reactive({ amount: null, installments: 1, with_payroll: true, starts_on: '', note: '' });
const handover = [{ value: true, label: 'With the next payslip' }, { value: false, label: 'Handed over already' }];
const title = computed(() => (request.value?.type === 'loan' ? labelOf(LOAN_KINDS, request.value.kind) : request.value?.category));

watch(request, (row) => {
    if (row) Object.assign(form, { amount: row.amount, installments: row.installments || 1, with_payroll: true, starts_on: '', note: '' });
});

async function decide(approve) {
    const row = request.value;
    busy.value = approve ? 'yes' : 'no';
    const body = { approve, note: form.note.trim() || null };
    if (approve && row.type === 'loan') Object.assign(body, { amount: form.amount, installments: form.installments, with_payroll: form.with_payroll, starts_on: form.starts_on || null });
    try {
        await api.post(`${base.value}/${row.type === 'loan' ? 'loans' : 'expenses'}/${row.id}/decide`, body);
        toast.add({ severity: 'success', summary: row.user.name, detail: approve ? 'Approved.' : 'Declined.', life: 2400 });
        request.value = null;
    } catch (error) {
        toast.add({ severity: 'error', summary: row.user.name, detail: errorText(error), life: 5000 });
        // Settled by someone else meanwhile.
        if (error.response?.status === 409) request.value = null;
    } finally {
        busy.value = '';
        emit('decided');
    }
}
function openReceipt() {
    const { id, receipt } = request.value;
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/expenses/${id}/receipt`, name: `Receipt.${receipt.extension}`, extension: receipt.extension, kind: receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
</script>

<template>
    <Dialog :visible="!!request" modal :style="{ width: '30rem' }" class="smack-dialog" :header="request ? `${title} for ${request.user.name}` : ''" @update:visible="request = null">
        <div v-if="request" class="form-stack">
            <p v-if="request.reason || request.description" class="leave-reason">{{ request.reason || request.description }}</p>
            <template v-if="request.type === 'loan'">
                <div class="form-grid two">
                    <div class="field"><label for="decide-amount">Amount</label><MoneyField v-model="form.amount" input-id="decide-amount" :currency="request.currency" /></div>
                    <div class="field"><label for="decide-parts">Installments</label><InputNumber v-model="form.installments" input-id="decide-parts" :min="1" :max="120" show-buttons fluid /></div>
                </div>
                <div class="field"><span id="decide-handover" class="form-label">The money is given</span><SelectButton v-model="form.with_payroll" :options="handover" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="decide-handover" /></div>
                <div class="field"><label for="decide-start">Take it back from (optional)</label><DateField v-model="form.starts_on" input-id="decide-start" /><p class="fine">Empty: from the payslip after it was given.</p></div>
            </template>
            <template v-else>
                <div class="detail-rows">
                    <div><span>Amount</span><strong>{{ payMoney(request.amount, request.currency) }}</strong></div>
                    <div><span>Date</span><strong>{{ shortDay(request.spent_on) }}</strong></div>
                </div>
                <Button v-if="request.receipt" label="Open the receipt" icon="pi pi-paperclip" severity="secondary" outlined size="small" @click="openReceipt" />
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
