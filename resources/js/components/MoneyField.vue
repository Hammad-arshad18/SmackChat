<script setup>
import { computed } from 'vue';
import { decimalsOf, fromUnits, MOST_UNITS, toUnits } from '@/lib/payroll';

/** An amount of money. The model is a whole number of the currency's smallest unit, or null when empty. */
const props = defineProps({
    inputId: { type: String, default: undefined },
    currency: { type: String, required: true },
    min: { type: Number, default: 0 },
    prefix: { type: String, default: undefined },
    placeholder: { type: String, default: undefined },
    ariaLabel: { type: String, default: undefined },
});
const model = defineModel({ type: Number, default: null });
const shown = computed({
    get: () => fromUnits(model.value, props.currency),
    set: (value) => { model.value = toUnits(value, props.currency); },
});
</script>

<template>
    <InputNumber
        v-model="shown"
        :input-id="inputId"
        :min="min"
        :max="fromUnits(MOST_UNITS, currency)"
        :min-fraction-digits="decimalsOf(currency)"
        :max-fraction-digits="decimalsOf(currency)"
        :prefix="prefix"
        :suffix="` ${currency}`"
        :placeholder="placeholder"
        :aria-label="ariaLabel"
        class="money-field"
        fluid
    />
</template>
