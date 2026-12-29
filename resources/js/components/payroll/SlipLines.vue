<script setup>
import { computed } from 'vue';
import { agreedText, dayList, isMinus, payMoney, slipParts } from '@/lib/payroll';

/** A payslip line by line: what it is, what it was worked out from, for which days, and the amount. */
const props = defineProps({ slip: { type: Object, required: true }, editable: { type: Boolean, default: false } });
defineEmits(['agree']);
const parts = computed(() => slipParts(props.slip));
const amount = (line) => payMoney(isMinus(line) ? -line.amount : line.amount, props.slip.currency);
</script>

<template>
    <div class="slip-lines">
        <section v-for="part in parts" :key="part.title" :class="{ aside: part.aside }">
            <h3>{{ part.title }}</h3>
            <dl>
                <div v-for="line in part.lines" :key="line.key">
                    <dt>
                        {{ line.label }}
                        <small v-if="line.how">{{ line.how }}</small>
                        <small v-if="line.days?.length">{{ dayList(line) }}</small>
                        <small v-if="line.agreed" class="agreed">{{ agreedText(line, slip.currency) }}</small>
                    </dt>
                    <dd>
                        {{ amount(line) }}
                        <Button v-if="editable && line.can_agree" label="Change" text size="small" severity="secondary" :aria-label="`Change the deduction ${line.label}`" @click="$emit('agree', line)" />
                    </dd>
                </div>
                <div v-if="part.sum && part.lines.length > 1" class="sum"><dt>{{ part.sum.label }}</dt><dd>{{ payMoney(part.sum.amount, slip.currency) }}</dd></div>
            </dl>
        </section>
        <div class="slip-net"><span>Net pay</span><strong>{{ payMoney(slip.totals.net, slip.currency) }}</strong></div>
    </div>
</template>
