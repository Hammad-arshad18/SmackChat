<script setup>
/** What is known of an asset. What it cost is only in it for someone who sees prices: the server leaves it out otherwise. */
import { computed } from 'vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { expiryOf, shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';

const props = defineProps({ asset: { type: Object, required: true } });
const holder = computed(() => {
    const { holder: person, held_since: since } = props.asset;
    if (!person) return 'Nobody, it is in stock';

    return person.here ? `${person.name}${since ? `, since ${shortDay(since)}` : ''}` : `${person.name}, who left the company and still has to return it`;
});
const facts = computed(() => [
    { label: 'Who has it', value: props.asset.status === 'retired' ? '' : holder.value },
    { label: 'Tag number', value: props.asset.tag },
    { label: 'Type', value: props.asset.category },
    { label: 'Serial number', value: props.asset.serial },
    { label: 'Office', value: props.asset.office },
    { label: 'Supplier', value: props.asset.supplier },
    { label: 'Bought on', value: shortDay(props.asset.bought_on) },
    { label: 'Price', value: props.asset.price === null ? '' : payMoney(props.asset.price, props.asset.currency) },
    { label: 'Spent on repairs', value: props.asset.spent.map((row) => payMoney(row.amount, row.currency)).join(' + ') },
]);
const warranty = computed(() => expiryOf(props.asset.warranty_until));
</script>

<template>
    <UiFacts :items="facts">
        <div v-if="asset.warranty_until"><dt>Warranty until</dt><dd>{{ shortDay(asset.warranty_until) }} <Tag v-if="warranty" :value="warranty.label" :severity="warranty.severity === 'danger' ? 'secondary' : 'warn'" /></dd></div>
    </UiFacts>
    <p v-if="asset.note" class="record-note">{{ asset.note }}</p>
</template>
