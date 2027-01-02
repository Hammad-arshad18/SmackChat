<script setup>
import { computed } from 'vue';
import SlipRow from '@/components/payroll/SlipRow.vue';
import { isWhole, payFigure, payMoney, slipParts } from '@/lib/payroll';

/**
 * A payslip line by line, in the parts of a side panel: the net pay, what was earned and what came off,
 * each with what it was worked out from and for which days. What stands in the slot comes under the net pay.
 */
const props = defineProps({ slip: { type: Object, required: true }, editable: { type: Boolean, default: false } });
defineEmits(['agree']);
const parts = computed(() => slipParts(props.slip));
const whole = computed(() => isWhole(props.slip.lines.map((line) => line.amount), props.slip.currency));
/** Only one change of a deduction waits at a time. */
const waits = (line) => (props.slip.agreed || []).find((row) => row.line === line.key && row.status === 'waiting');
</script>

<template>
    <div class="peek-part first">
        <p class="muted">Net pay</p>
        <p class="net">{{ payMoney(slip.totals.net, slip.currency) }}</p>
        <p class="muted">Gross pay {{ payMoney(slip.totals.gross, slip.currency) }}</p>
        <slot />
    </div>
    <section v-for="part in parts" :key="part.key" class="peek-part">
        <h3>{{ part.title }}</h3>
        <dl class="lines">
            <SlipRow v-for="line in part.lines" :key="line.key" :line="line" :currency="slip.currency" plain :whole="whole" :editable="editable" :waits="waits(line)" @agree="$emit('agree', $event)" />
            <div v-if="part.total !== undefined" class="total"><dt>Total</dt><dd>{{ payFigure(part.total, slip.currency, whole) }}</dd></div>
        </dl>
    </section>
</template>

<style scoped>
.net {
    margin: 1px 0 2px;
    color: var(--ink);
    font-size: var(--type-3xl);
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.02em;
    overflow-wrap: anywhere;
}

.lines { margin: 0; }

.total {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    margin-top: 4px;
    padding-top: 9px;
    border-top: 1px solid var(--line);
    font-weight: 600;
}

.total dd { margin: 0; }
</style>
