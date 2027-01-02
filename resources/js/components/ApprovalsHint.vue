<script setup>
import UiNotice from '@/components/ui/UiNotice.vue';
import { useOfficeStore } from '@/stores/office';

/** Decisions are made on one page. Where the requests come from, this says that some wait there. */
defineProps({ count: { type: Number, required: true } });
const office = useOfficeStore();
</script>

<template>
    <UiNotice v-if="count" icon="pi pi-verified">
        {{ count === 1 ? '1 request waits' : `${count} requests wait` }} for your decision.
        <template #end><RouterLink :to="`/w/${office.slug}/approvals`" class="text-link">Open Approvals</RouterLink></template>
    </UiNotice>
</template>
