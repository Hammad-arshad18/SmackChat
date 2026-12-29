<script setup>
import { ref, watch } from 'vue';
import api, { errorText } from '@/api';
import DeductionDays from '@/components/payroll/DeductionDays.vue';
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
            <p class="leave-reason">{{ request.reason }}</p>
            <div class="detail-rows">
                <div><span>Deduction</span><strong>{{ request.label }}</strong></div>
                <div><span>Payroll</span><strong>{{ request.payroll }}</strong></div>
                <div v-if="request.how && !request.days.length"><span>Worked out from</span><strong>{{ request.how }}</strong></div>
                <div><span>By the rules</span><strong>{{ request.was === null ? 'Not there any more' : payMoney(request.was, request.currency) }}</strong></div>
                <div v-if="request.taken !== null && request.taken !== request.was"><span>Taken now</span><strong>{{ payMoney(request.taken, request.currency) }}</strong></div>
                <div><span>If you approve</span><strong>{{ request.removes ? 'Removed' : payMoney(request.amount, request.currency) }}</strong></div>
                <div v-if="request.asked_by"><span>Asked by</span><strong>{{ request.asked_by }}</strong></div>
            </div>
            <DeductionDays v-if="request.days.length" :key="request.id" :line="request" opened />
            <p v-if="request.loan" class="fine">What is not taken stays on the loan.</p>
            <div class="field"><label for="deduction-note">Note for whoever asked (optional)</label><InputText id="deduction-note" v-model="note" maxlength="500" fluid /></div>
        </div>
        <template #footer>
            <Button label="Decline" severity="danger" text :loading="busy === 'no'" @click="decide(false)" />
            <Button label="Approve" icon="pi pi-check" :disabled="request?.was === null" :loading="busy === 'yes'" @click="decide(true)" />
        </template>
    </Dialog>
</template>
