<script setup>
import { useOfficeStore } from '@/stores/office';

/** Decisions are made on one page. Where the requests come from, this says that some wait there. */
defineProps({ count: { type: Number, required: true } });
const office = useOfficeStore();
</script>

<template>
    <RouterLink v-if="count" :to="`/w/${office.slug}/approvals`" class="approvals-hint">
        <i class="pi pi-verified" aria-hidden="true" />
        <span>{{ count === 1 ? '1 request waits' : `${count} requests wait` }} for you</span>
        <strong>Open Approvals</strong>
    </RouterLink>
</template>
