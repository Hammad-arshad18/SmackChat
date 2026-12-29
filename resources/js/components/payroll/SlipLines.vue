<script setup>
import { computed } from 'vue';
import SlipRow from '@/components/payroll/SlipRow.vue';
import { payMoney, slipParts } from '@/lib/payroll';

/** A payslip line by line: what it is, what it was worked out from, for which days, and the amount. */
const props = defineProps({ slip: { type: Object, required: true }, editable: { type: Boolean, default: false } });
defineEmits(['agree']);
const parts = computed(() => slipParts(props.slip));
/** Only one change of a deduction waits at a time. */
const waits = (line) => (props.slip.agreed || []).find((row) => row.line === line.key && row.status === 'waiting');
</script>

<template>
    <div class="slip-lines">
        <section v-for="part in parts" :key="part.title" :class="{ aside: part.aside }">
            <h3>{{ part.title }}</h3>
            <dl>
                <SlipRow v-for="line in part.lines" :key="line.key" :line="line" :currency="slip.currency" :editable="editable" :waits="waits(line)" @agree="$emit('agree', $event)" />
                <div v-if="part.sum && part.lines.length > 1" class="sum"><dt>{{ part.sum.label }}</dt><dd>{{ payMoney(part.sum.amount, slip.currency) }}</dd></div>
            </dl>
        </section>
        <div class="slip-net"><span>Net pay</span><strong>{{ payMoney(slip.totals.net, slip.currency) }}</strong></div>
    </div>
</template>
