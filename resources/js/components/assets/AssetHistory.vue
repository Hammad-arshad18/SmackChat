<script setup>
/** Everything that happened to an asset, the latest first. */
import UiTimeline from '@/components/ui/UiTimeline.vue';
import { eventText } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';

defineProps({ events: { type: Array, required: true } });
const office = useOfficeStore();
</script>

<template>
    <UiTimeline :items="events.map((event) => ({ ...event, title: eventText(event), text: event.note }))">
        <template #sub="{ item }">{{ shortDay(item.on) }}, by {{ item.by }}<template v-if="item.pass">, <RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${item.pass.ref}`">{{ item.pass.number }}</RouterLink></template></template>
    </UiTimeline>
</template>
