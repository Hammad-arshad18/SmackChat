<script setup>
import { computed, ref } from 'vue';
import DayGrid from '@/components/payroll/DayGrid.vue';
import DaySummary from '@/components/payroll/DaySummary.vue';
import { agreedText, isMinus, payFigure, payMoney } from '@/lib/payroll';

/** One line of a payslip, in a `dl`: what it is, for which days, and the amount. Its dates open under both. */
const props = defineProps({
    line: { type: Object, required: true },
    currency: { type: String, required: true },
    // The currency is said once above, so only the figure. `whole` as in payFigure.
    plain: { type: Boolean, default: false },
    whole: { type: Boolean, default: false },
    editable: { type: Boolean, default: false },
    /** The change of it that waits for approval, if there is one. */
    waits: { type: Object, default: null },
});
defineEmits(['agree']);
const open = ref(false);
const amount = computed(() => {
    const value = isMinus(props.line) ? -props.line.amount : props.line.amount;

    return props.plain ? payFigure(value, props.currency, props.whole) : payMoney(value, props.currency);
});
</script>

<template>
    <div class="line">
        <dt>
            {{ line.label }}
            <DaySummary v-if="line.how || line.days?.length" v-model:open="open" :line="line" />
            <small v-if="line.agreed">{{ agreedText(line, currency) }}</small>
            <small v-if="waits" class="waits">{{ waits.removes ? 'Removing it' : 'A smaller amount' }} waits for approval.</small>
        </dt>
        <dd>
            {{ amount }}
            <button v-if="editable && line.can_agree && !waits" type="button" class="text-link" :aria-label="`Change the deduction ${line.label}`" @click="$emit('agree', line)">Change</button>
        </dd>
        <dd v-if="open" class="days"><DayGrid :line="line" /></dd>
    </div>
</template>

<style scoped>
.line {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    column-gap: 16px;
    padding: 6px 0;
}

dt {
    min-width: 0;
    overflow-wrap: anywhere;
}

dt small {
    display: block;
    color: var(--muted);
    line-height: 1.45;
}

dt .waits { color: var(--warn-ink); }

dd {
    margin: 0;
    text-align: right;
    white-space: nowrap;
}

dd .text-link {
    display: block;
    margin-left: auto;
    font-size: var(--type-sm);
}

.days {
    grid-column: 1 / -1;
    text-align: left;
    white-space: normal;
}

@media (pointer: coarse) {
    dd .text-link { min-height: 32px; }
}
</style>
