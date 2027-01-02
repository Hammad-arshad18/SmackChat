<script setup>
/**
 * The dialogs in which a request is decided on, one for each kind. `review(item)` opens the right one
 * for an item of `GET /approvals`; a payroll opens its own page, because its figures fill one.
 */
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import DocumentDecisionDialog from '@/components/employees/DocumentDecisionDialog.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import LeaveDecisionDialog from '@/components/LeaveDecisionDialog.vue';
import DeductionDialog from '@/components/payroll/DeductionDialog.vue';
import PayRequestDialog from '@/components/payroll/PayRequestDialog.vue';
import SupplyDecisionDialog from '@/components/supplies/SupplyDecisionDialog.vue';
import SupplyMoneyDialog from '@/components/supplies/SupplyMoneyDialog.vue';
import { useOfficeStore } from '@/stores/office';

defineEmits(['decided']);
const office = useOfficeStore();
const router = useRouter();
const leave = ref(null);
const pay = ref(null);
const deduction = ref(null);
const supply = ref(null);
const money = ref(null);
const letter = ref(null);
const paper = ref(null);

function review({ kind, data }) {
    if (kind === 'leave') leave.value = data;
    else if (kind === 'supplies') supply.value = data;
    else if (kind === 'deduction') deduction.value = data;
    else if (kind === 'letter') letter.value = data;
    else if (kind === 'document') paper.value = data;
    else if (kind === 'payroll') router.push(`/w/${office.slug}/payroll/${data.ref}`);
    else pay.value = { ...data, type: kind };
}
/** The money of a supplies request that was approved. */
function release(data) {
    money.value = data;
}
defineExpose({ review, release });
</script>

<template>
    <LeaveDecisionDialog v-model:request="leave" @decided="$emit('decided')" />
    <PayRequestDialog v-model:request="pay" @decided="$emit('decided')" />
    <DeductionDialog v-model:request="deduction" @decided="$emit('decided')" />
    <SupplyDecisionDialog v-model:request="supply" @decided="$emit('decided')" />
    <LetterWrite v-model:request="letter" @done="$emit('decided')" />
    <DocumentDecisionDialog v-model:request="paper" @decided="$emit('decided')" />
    <SupplyMoneyDialog v-model:request="money" @saved="$emit('decided')" />
</template>
