<script setup>
import { computed, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import DeductionDays from '@/components/payroll/DeductionDays.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Deciding whether less is taken off someone's pay than the rules make, or a deduction is removed. */
const request = defineModel('request', { type: Object, default: null });
const emit = defineEmits(['decided']);
const office = useOfficeStore();
const toast = useToast();
const busy = ref('');
const note = ref('');
watch(request, (row) => { if (row) note.value = ''; });
const facts = computed(() => {
    const row = request.value;
    const money = (amount) => payMoney(amount, row.currency);

    return [
        { label: 'Reason', value: row.reason },
        { label: 'Asked by', value: row.asked_by },
        { label: 'Payroll', value: row.payroll },
        { label: 'Deduction', value: row.label },
        { label: 'Worked out from', value: row.days.length ? '' : row.how },
        { label: 'By the rules', value: row.was === null ? 'Not there any more' : money(row.was) },
        { label: 'Taken now', value: row.taken === null || row.taken === row.was ? '' : money(row.taken) },
        { label: 'If you approve', value: row.removes ? 'Removed' : money(row.amount) },
    ];
});

async function decide(approve) {
    const row = request.value;
    busy.value = approve ? 'yes' : 'no';
    try {
        await api.post(`/workspaces/${office.slug}/payroll/deductions/${row.id}/decide`, { approve, was: row.was, note: note.value.trim() || null });
        toast.add({ severity: 'success', summary: row.user.name, detail: approve ? 'Approved.' : 'Declined. All of it is taken.', life: 2600 });
        request.value = null;
    } catch (error) {
        toast.add({ severity: 'error', summary: row.user.name, detail: errorText(error), life: 5000 });
        // Settled by someone else, or the deduction moved: the list has it as it is now.
        if (error.response?.status === 409) request.value = null;
    } finally {
        busy.value = '';
        emit('decided');
    }
}
</script>

<template>
    <Dialog :visible="!!request" modal :style="{ width: '30rem' }" class="smack-dialog" :header="request ? `${request.removes ? 'Remove a deduction' : 'Smaller deduction'} for ${request.user.name}` : ''" @update:visible="request = null">
        <div v-if="request" class="form-stack">
            <UiFacts :items="facts" />
            <DeductionDays v-if="request.days.length" :key="request.id" :line="request" opened />
            <p v-if="request.loan" class="fine">What is not taken stays on the loan.</p>
            <div class="field"><label for="deduction-note">Note for whoever asked (optional)</label><InputText id="deduction-note" v-model="note" maxlength="500" fluid /></div>
        </div>
        <template #footer>
            <Button label="Decline" severity="secondary" class="no" :loading="busy === 'no'" @click="decide(false)" />
            <Button label="Approve" :disabled="request?.was === null" :loading="busy === 'yes'" @click="decide(true)" />
        </template>
    </Dialog>
</template>

<style scoped>
.no.p-button.p-component { color: var(--danger); }
</style>
