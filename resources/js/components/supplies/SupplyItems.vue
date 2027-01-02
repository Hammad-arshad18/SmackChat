<script setup>
/** The lines of a supplies request, as a table. */
import { computed } from 'vue';
import UiState from '@/components/ui/UiState.vue';
import { urgencyLabel } from '@/lib/supplies';

const props = defineProps({ items: { type: Array, required: true } });
const urgent = computed(() => props.items.some((item) => item.urgency));
</script>

<template>
    <table class="plain-table supply-items">
        <thead><tr><th>Item</th><th v-if="urgent">Urgency</th><th class="num">Quantity</th></tr></thead>
        <tbody>
            <tr v-for="item in items" :key="item.id">
                <td>{{ item.name }}<small v-if="item.remarks">{{ item.remarks }}</small></td>
                <td v-if="urgent"><UiState v-if="item.urgency" :tone="item.urgency === 'high' ? 'danger' : 'off'">{{ urgencyLabel(item.urgency) }}</UiState></td>
                <td class="num">{{ item.quantity }}</td>
            </tr>
        </tbody>
    </table>
</template>

<style scoped>
td:first-child { overflow-wrap: anywhere; }
td small { display: block; color: var(--muted); }
.supply-items tbody tr:last-child > td { border-bottom: 0; }
</style>
