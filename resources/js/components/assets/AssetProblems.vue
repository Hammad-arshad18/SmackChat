<script setup>
/** Every problem that was reported with an asset: what, by whom, the repairs it was sent to, and how it ended. */
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiState from '@/components/ui/UiState.vue';
import { problemEnd } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';

defineProps({
    // From `problemsOf`.
    problems: { type: Array, required: true },
});
const office = useOfficeStore();
</script>

<template>
    <ul v-if="problems.length" class="track">
        <li v-for="item in problems" :key="item.id">
            <div class="track-head"><strong>{{ item.problem }}</strong><UiState :tone="problemEnd(item).tone">{{ problemEnd(item).label }}</UiState></div>
            <p class="track-sub">Reported on {{ shortDay(item.on) }} by {{ item.by }}</p>
            <p v-for="pass in item.repairs" :key="pass.ref" class="track-sub">Sent for repair on {{ shortDay(pass.on) }} to {{ pass.place }}, <RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${pass.ref}`">{{ pass.number }}</RouterLink>{{ pass.back ? `. Back on ${shortDay(pass.back)}, ${pass.fixed ? 'fixed' : 'not fixed'}` : '' }}</p>
            <p v-if="item.solved && !item.solved.repair" class="track-sub">Solved on {{ shortDay(item.solved.on) }} by {{ item.solved.by }}</p>
            <p v-if="item.solved?.note" class="track-note">{{ item.solved.note }}</p>
        </li>
    </ul>
    <UiEmpty v-else icon="pi pi-check-circle">No problem was ever reported.</UiEmpty>
</template>
