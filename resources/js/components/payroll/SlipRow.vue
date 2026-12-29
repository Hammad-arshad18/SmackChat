<script setup>
import { computed, ref } from 'vue';
import DayGrid from '@/components/payroll/DayGrid.vue';
import DaySummary from '@/components/payroll/DaySummary.vue';
import { agreedText, isMinus, payMoney } from '@/lib/payroll';

/** One line of a payslip, in a `dl`: what it is, for which days, and the amount. Its dates open under both. */
const props = defineProps({
    line: { type: Object, required: true },
    currency: { type: String, required: true },
    editable: { type: Boolean, default: false },
    /** The change of it that waits for approval, if there is one. */
    waits: { type: Object, default: null },
});
defineEmits(['agree']);
const open = ref(false);
const amount = computed(() => payMoney(isMinus(props.line) ? -props.line.amount : props.line.amount, props.currency));
</script>

<template>
    <div>
        <dt>
            {{ line.label }}
            <DaySummary v-if="line.how || line.days?.length" v-model:open="open" :line="line" />
            <small v-if="line.agreed" class="agreed">{{ agreedText(line, currency) }}</small>
            <small v-if="waits" class="agreed">{{ waits.removes ? 'Removing it' : 'A smaller amount' }} waits for approval.</small>
        </dt>
        <dd>
            {{ amount }}
            <Button v-if="editable && line.can_agree && !waits" label="Change" text size="small" severity="secondary" :aria-label="`Change the deduction ${line.label}`" @click="$emit('agree', line)" />
        </dd>
        <dd v-if="open" class="slip-days"><DayGrid :line="line" /></dd>
    </div>
</template>
