<script setup>
import { ref, watch } from 'vue';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import { currencies, fromUnits, toUnits } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The cashier's step: what was given for an approved request, or a wrong amount put right. */
const request = defineModel('request', { type: Object, default: null });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const toast = useToast();
const money = currencies();
const amount = ref(null);
const currency = ref('USD');
/** As it was when the dialog opened: someone else's amount that arrives meanwhile is not to be overwritten. */
const correcting = ref(false);
const busy = ref(false);

watch(request, (row) => {
    if (!row) return;
    correcting.value = Boolean(row.money);
    amount.value = row.money?.amount ?? null;
    currency.value = row.money?.currency ?? row.currency;
});

/** The figure stays as it was typed: 125.50 is 125.50 in the other currency too. */
function chooseCurrency(next) {
    amount.value = toUnits(fromUnits(amount.value, currency.value), next);
    currency.value = next;
}
async function save() {
    const row = request.value;
    // The field says what was typed when it is left, so the button cannot wait for it.
    if (!amount.value) {
        toast.add({ severity: 'warn', summary: row.number, detail: 'Enter the amount.', life: 3000 });

        return;
    }
    busy.value = true;
    let answer = null;
    try {
        answer = (await api.post(`/workspaces/${office.slug}/supplies/${row.ref}/release`, { amount: amount.value, currency: currency.value, correct: correcting.value })).data.request;
        toast.add({ severity: 'success', summary: row.number, detail: 'The amount is saved.', life: 2800 });
        request.value = null;
    } catch (error) {
        toast.add({ severity: 'error', summary: row.number, detail: errorText(error), life: 5000 });
        if (error.response?.status === 409) request.value = null;
    } finally {
        busy.value = false;
        emit('saved', answer);
    }
}
</script>

<template>
    <Dialog :visible="!!request" modal :style="{ width: '28rem' }" class="smack-dialog" :header="correcting ? 'Correct the amount' : 'Release money'" @update:visible="request = null">
        <form class="form-stack" @submit.prevent="save">
            <div class="field">
                <label for="supply-amount">Amount</label>
                <div class="asset-price">
                    <MoneyField :key="currency" v-model="amount" input-id="supply-amount" :currency="currency" />
                    <Select :model-value="currency" :options="money" option-label="label" option-value="value" filter aria-label="Currency" @update:model-value="chooseCurrency"><template #value="{ value }">{{ value }}</template></Select>
                </div>
                <p class="fine">Printed on the form in numbers and in words, with your name as the cashier.</p>
            </div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" text severity="secondary" @click="request = null" />
                <Button label="Save" type="submit" :loading="busy" />
            </div>
        </form>
    </Dialog>
</template>
