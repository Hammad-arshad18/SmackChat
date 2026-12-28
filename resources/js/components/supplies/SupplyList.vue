<script setup>
import { shortDay } from '@/lib/employees';
import { itemsLine, supplyStatus } from '@/lib/supplies';
import { useOfficeStore } from '@/stores/office';

/** `mine`: their own, where what is issued still has to be confirmed by them. */
const props = defineProps({ rows: { type: Array, required: true }, mine: { type: Boolean, default: false } });
const office = useOfficeStore();
const detail = (row) => [row.number, row.requested_by, row.department, shortDay(row.requested_on)].filter(Boolean).join(' · ');
const state = (row) => (props.mine && row.status === 'issued' ? { label: 'Confirm that you have it', severity: 'warn' } : supplyStatus(row.status));
</script>

<template>
    <ul class="asset-list">
        <li v-for="row in rows" :key="row.ref">
            <RouterLink :to="`/w/${office.slug}/supplies/${row.ref}`" class="asset-line">
                <span class="stat-icon"><i class="pi pi-shopping-bag" aria-hidden="true" /></span>
                <div class="setting-copy"><strong>{{ itemsLine(row.items) }}</strong><small>{{ detail(row) }}</small></div>
                <span class="asset-state"><Tag :value="state(row).label" :severity="state(row).severity" /></span>
            </RouterLink>
        </li>
    </ul>
</template>
