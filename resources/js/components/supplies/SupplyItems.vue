<script setup>
import { urgencyLabel } from '@/lib/supplies';

defineProps({ items: { type: Array, required: true } });
</script>

<template>
    <ul class="asset-list">
        <li v-for="item in items" :key="item.id">
            <div class="setting-copy"><strong>{{ item.name }}</strong><small v-if="item.remarks">{{ item.remarks }}</small></div>
            <Tag v-if="item.urgency" :severity="item.urgency === 'high' ? 'danger' : 'secondary'"><span class="sr-only">Urgency:</span> {{ urgencyLabel(item.urgency) }}</Tag>
            <strong v-if="item.quantity" class="supply-quantity">× {{ item.quantity }}</strong>
        </li>
    </ul>
</template>
