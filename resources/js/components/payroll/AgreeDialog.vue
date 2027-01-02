<script setup>
import { computed, reactive, watch } from 'vue';
import MoneyField from '@/components/MoneyField.vue';
import DeductionDays from '@/components/payroll/DeductionDays.vue';
import { payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';

/**
 * Taking less than the rules make, or removing a deduction that was added by hand. Someone else has to
 * approve it, unless the owner asks. `target` is `{ line, remove }`, or null while it is closed.
 */
const props = defineProps({
    currency: { type: String, required: true },
    // `agree` or `agree-whole` while it is being sent.
    busy: { type: String, default: '' },
});
const target = defineModel('target', { type: Object, default: null });
const emit = defineEmits(['save']);
const office = useOfficeStore();

const form = reactive({ amount: null, reason: '' });
const line = computed(() => target.value?.line);
const remove = computed(() => Boolean(target.value?.remove));
const was = computed(() => line.value?.agreed?.was ?? line.value?.amount);
watch(target, (next) => {
    if (next) Object.assign(form, { amount: next.remove ? 0 : next.line.agreed ? next.line.amount : null, reason: next.remove ? '' : next.line.agreed?.reason || '' });
});

/** Only the owner needs nobody. Taking more than is taken now needs nobody either; the same again does. */
const needsApproval = computed(() => !office.isOwner && (remove.value || form.amount === null || form.amount <= (line.value?.amount ?? 0)));
const newReason = computed(() => form.reason.trim() !== (line.value?.agreed?.reason || ''));
const ready = computed(() => (remove.value ? form.reason.trim() : form.amount !== null && form.amount < was.value && form.reason.trim() && (newReason.value || form.amount !== line.value.amount)));

function save(whole = false) {
    emit('save', {
        key: whole ? 'agree-whole' : 'agree',
        body: {
            line: line.value.key,
            amount: whole ? null : form.amount,
            // The old reason was why less was taken, not why all of it is taken again.
            reason: whole && !newReason.value ? null : form.reason.trim() || null,
            ...(remove.value ? { remove: true } : {}),
        },
        done: !whole && needsApproval.value ? 'Sent for approval. All of it is taken until then.' : remove.value ? 'Deduction removed.' : 'Deduction changed.',
    });
}
</script>

<template>
    <Dialog :visible="Boolean(target)" modal :style="{ width: '30rem' }" class="smack-dialog" :header="remove ? 'Remove a deduction' : 'Change a deduction'" @update:visible="target = null">
        <form v-if="line" class="form-stack" @submit.prevent="save()">
            <div>
                <p><strong>{{ line.label }}, {{ payMoney(was, currency) }}</strong></p>
                <DeductionDays v-if="line.kind !== 'repayment' && (line.how || line.days?.length)" :key="line.key" :line="line" />
            </div>
            <div v-if="!remove" class="field">
                <label for="agree-amount">Take this instead</label><MoneyField v-model="form.amount" input-id="agree-amount" :currency="currency" />
                <small v-if="form.amount >= was" class="field-error">Enter less than {{ payMoney(was, currency) }}. To take more, add a line.</small>
            </div>
            <div class="field"><label for="agree-reason">Why</label><Textarea id="agree-reason" v-model="form.reason" rows="2" maxlength="300" auto-resize :placeholder="remove ? 'Kept with this payroll' : 'Shown on the payslip'" fluid /></div>
            <p v-if="needsApproval" class="fine">The owner, an admin or someone the owner chose has to approve this. Until then all of it is taken, and the payroll cannot be submitted.</p>
            <p class="fine">{{ line.kind === 'repayment' ? 'What is not taken stays on the loan.' : 'The amount it was, the reason and your name are kept with this payroll.' }}</p>
            <div class="dialog-actions">
                <Button v-if="line.agreed && !remove" label="Take all of it" severity="secondary" type="button" class="whole" :loading="busy === 'agree-whole'" @click="save(true)" />
                <Button label="Cancel" severity="secondary" type="button" @click="target = null" />
                <Button type="submit" :label="needsApproval ? 'Ask for approval' : remove ? 'Remove' : 'Save'" :disabled="!ready" :loading="busy === 'agree'" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.whole { margin-right: auto; }
</style>
