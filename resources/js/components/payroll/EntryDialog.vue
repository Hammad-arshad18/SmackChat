<script setup>
import { computed, reactive, watch } from 'vue';
import MoneyField from '@/components/MoneyField.vue';

/** Something added to a draft by hand, for one person or several: more pay, a deduction, or units of a pay item. */
const props = defineProps({
    payroll: { type: Object, required: true },
    // Who it is for when it was opened from one payslip.
    person: { type: Number, default: null },
    busy: { type: Boolean, default: false },
});
const visible = defineModel('visible', { type: Boolean, default: false });
const emit = defineEmits(['save']);

const entry = reactive({});
watch(visible, (open) => {
    if (open) Object.assign(entry, { people: props.person ? [props.person] : [], what: 'earning', label: '', amount: null, quantity: null, taxable: true, note: '', happened_on: '' });
}, { immediate: true });

const whats = computed(() => [
    { value: 'earning', label: 'Add to pay' },
    { value: 'deduction', label: 'Take off pay' },
    ...props.payroll.items.map((item) => ({ value: item.id, label: `${item.name}, by the unit` })),
]);
const people = computed(() => props.payroll.slips.filter((row) => row.user.id).map((row) => ({ value: row.user.id, label: row.user.name })));
const theirs = computed(() => props.payroll.slips.filter((row) => entry.people.includes(row.user.id)).map((row) => row.currency));
const currency = computed(() => theirs.value[0] || props.payroll.currency);
/** One amount for people in several currencies would mean something else for each. */
const mixed = computed(() => new Set(theirs.value).size > 1);
const byUnit = computed(() => typeof entry.what === 'number');
const ready = computed(() => entry.people.length && (byUnit.value || (entry.label.trim() && !mixed.value)));

const save = () => emit('save', {
    people: entry.people,
    note: entry.note.trim() || null,
    happened_on: entry.what === 'deduction' ? entry.happened_on || null : null,
    ...(byUnit.value ? { item_id: entry.what, quantity: entry.quantity } : { kind: entry.what, label: entry.label.trim(), amount: entry.amount, taxable: entry.taxable }),
});
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '30rem' }" class="smack-dialog" header="Add a line">
        <form class="form-stack" @submit.prevent="save">
            <div class="field"><label for="entry-people">For</label><MultiSelect v-model="entry.people" input-id="entry-people" :options="people" option-label="label" option-value="value" filter placeholder="Choose people" :max-selected-labels="3" fluid /></div>
            <div class="field"><label for="entry-what">What</label><Select v-model="entry.what" input-id="entry-what" :options="whats" option-label="label" option-value="value" fluid /></div>
            <div v-if="byUnit" class="field"><label for="entry-quantity">Units</label><InputNumber v-model="entry.quantity" input-id="entry-quantity" :min="0" :max="99999" :max-fraction-digits="2" fluid /></div>
            <template v-else>
                <div class="form-grid two">
                    <div class="field"><label for="entry-label">Name</label><InputText id="entry-label" v-model="entry.label" maxlength="80" :placeholder="entry.what === 'earning' ? 'Bonus' : 'Damage'" fluid /></div>
                    <div class="field"><label for="entry-amount">Amount{{ entry.people.length > 1 ? ' each' : '' }}</label><MoneyField v-model="entry.amount" input-id="entry-amount" :currency="currency" /></div>
                </div>
                <p v-if="mixed" class="danger-text">These people are paid in different currencies. Add it for each currency on its own.</p>
                <div class="switch-row">
                    <div><strong id="entry-taxable">{{ entry.what === 'earning' ? 'Taxed' : 'Taken off before tax' }}</strong><small>With the taxes set up as pay items.</small></div>
                    <ToggleSwitch v-model="entry.taxable" aria-labelledby="entry-taxable" />
                </div>
            </template>
            <div v-if="entry.what === 'deduction'" class="field"><label for="entry-day">Day it is for (optional)</label><DateField v-model="entry.happened_on" input-id="entry-day" /></div>
            <div class="field"><label for="entry-note">{{ entry.what === 'deduction' ? 'Why (optional)' : 'Note (optional)' }}</label><InputText id="entry-note" v-model="entry.note" maxlength="300" placeholder="Shown on the payslip" fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="visible = false" />
                <Button type="submit" label="Add" :disabled="!ready" :loading="busy" />
            </div>
        </form>
    </Dialog>
</template>
