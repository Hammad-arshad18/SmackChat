<script setup>
/** What there is to know about an asset right now: that it is out and where, and what is wrong with it. */
import { computed } from 'vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({ asset: { type: Object, required: true } });
defineEmits(['solve']);
const office = useOfficeStore();
const out = computed(() => props.asset.out);
const problem = computed(() => (['stock', 'in_use'].includes(props.asset.status) ? props.asset.problem : ''));
</script>

<template>
    <UiNotice v-if="out" icon="pi pi-sign-out">
        At {{ out.destination }}{{ out.expected_on ? `, expected back on ${shortDay(out.expected_on)}` : '' }}. <RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${out.ref}`">Open {{ out.number }}</RouterLink>
    </UiNotice>
    <UiNotice v-if="problem" tone="warn">
        {{ problem }}
        <template v-if="office.can('assets.manage')" #end><Button label="Solved" size="small" severity="secondary" @click="$emit('solve')" /></template>
    </UiNotice>
</template>
